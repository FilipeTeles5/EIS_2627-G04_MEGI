<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\RtoRepository;
use Movio\Services\PricingService;
use OutOfBoundsException;

// WP4 business rules: re-weighting at pickup and the Return to Origin (RTO) hold.
final class RtoService
{
    private const WEIGHABLE_STATUSES = ['initiated', 'in_progress'];
    private const MAX_WEIGHT_KG = 5000.0;
    // Differences below 1 gram are treated as equal to avoid rounding false alarms.
    private const WEIGHT_TOLERANCE_KG = 0.001;

    private RtoRepository $repository;
    private PricingService $pricing;

    public function __construct(RtoRepository $repository, PricingService $pricing)
    {
        $this->repository = $repository;
        $this->pricing = $pricing;
    }

    // Must run inside a transaction started by the caller (the API endpoint).
    public function reweigh(int $orderId, int $courierId, float $actualWeightKg): array
    {
        if (!is_finite($actualWeightKg) || $actualWeightKg <= 0 || $actualWeightKg > self::MAX_WEIGHT_KG) {
            throw new InvalidArgumentException('The real weight must be greater than 0 and at most 5000 kg.');
        }
        $actualWeightKg = round($actualWeightKg, 3);

        $order = $this->repository->lockCourierOrder($orderId, $courierId);
        if ($order === false) {
            throw new OutOfBoundsException('Order not found on your routes.');
        }
        if ($order['route_status'] !== 'active') {
            throw new DomainException('Start the route before weighing its orders.');
        }
        if (!in_array($order['status'], self::WEIGHABLE_STATUSES, true)) {
            throw new DomainException('The weight can only be submitted while the order is Initiated or In Progress.');
        }

        $declared = $this->repository->getDeclaredLoad($orderId);
        $this->repository->saveActualWeight($orderId, $actualWeightKg);

        $result = [
            'order_id' => $orderId,
            'declared_weight_kg' => round($declared['weight_kg'], 3),
            'actual_weight_kg' => $actualWeightKg,
            'rto' => false,
            'status' => $order['status'],
        ];

        // Rule 1: real weight not above the declared weight -> record it and carry on.
        if ($actualWeightKg <= $declared['weight_kg'] + self::WEIGHT_TOLERANCE_KG) {
            $result['message'] = 'Weight confirmed. Continue the delivery.';
            return $result;
        }

        // Rule 2: real weight above the declared weight -> recalculate with Pessoa 1's pricing service.
        // The declared volume is kept; MAX(real weight, volume x 200) is applied inside PriceCalculator.
        $quote = $this->pricing->quote(
            (float) $order['origin_lat'],
            (float) $order['origin_long'],
            (float) $order['dest_lat'],
            (float) $order['dest_long'],
            $actualWeightKg,
            $declared['volume_m3']
        );

        $paidPrice = round((float) $order['total_price'], 2);
        $recalculatedPrice = round((float) $quote['total_price'], 2);
        $distanceFee = round((float) $quote['distance_charge'], 2);
        // Extra = remaining fee (never negative) + distance between origin and destination x Rate_km.
        $extraAmount = round(max(0.0, $recalculatedPrice - $paidPrice) + $distanceFee, 2);

        if ($extraAmount <= 0) {
            $result['message'] = 'Weight recorded. No extra fee applies.';
            return $result;
        }

        $incidentId = $this->repository->createIncident([
            'order_id' => $orderId,
            'courier_id' => $courierId,
            'declared_weight_kg' => round($declared['weight_kg'], 3),
            'actual_weight_kg' => $actualWeightKg,
            'paid_price' => $paidPrice,
            'recalculated_price' => $recalculatedPrice,
            'distance_km' => round((float) $quote['distance_km'], 3),
            'distance_fee' => $distanceFee,
            'extra_amount' => $extraAmount,
            'previous_order_status' => $order['status'],
        ]);

        if (!$this->repository->setOrderStatus($orderId, $order['status'], 'rto_hold')) {
            throw new DomainException('The order changed while it was being weighed. Please try again.');
        }
        $this->repository->logStatus($orderId, $courierId, 'rto_hold');

        return array_merge($result, [
            'rto' => true,
            'status' => 'rto_hold',
            'incident_id' => $incidentId,
            'paid_price' => $paidPrice,
            'recalculated_price' => $recalculatedPrice,
            'distance_km' => round((float) $quote['distance_km'], 3),
            'distance_fee' => $distanceFee,
            'extra_amount' => $extraAmount,
            'message' => 'Weight exceeds the declared weight. Stop the delivery: the order is on RTO hold until the client pays the extra fee.',
        ]);
    }
}
