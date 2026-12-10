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
        if ($order['actual_weight_kg'] !== null || $order['weighed_at'] !== null) {
            throw new DomainException('This order has already been weighed. A second weighing is not allowed.');
        }

        $declared = $this->repository->getDeclaredLoad($orderId);
        $this->repository->saveActualWeight($orderId, $actualWeightKg);
        $routeCapacity = $this->repository->getRouteCapacityForUpdate((int) $order['route_id']);
        $reassignmentRequired = $actualWeightKg > (float) $order['max_weight_kg']
            || (float) $routeCapacity['weight_kg'] > (float) $order['max_weight_kg'];
        if ($reassignmentRequired && !$this->repository->markReassignmentRequired($orderId)) {
            throw new DomainException('The order changed while its capacity was being checked. Please try again.');
        }

        $result = [
            'order_id' => $orderId,
            'declared_weight_kg' => round($declared['weight_kg'], 3),
            'actual_weight_kg' => $actualWeightKg,
            'rto' => false,
            'reassignment_required' => $reassignmentRequired,
            'reassignment_ready' => false,
            'status' => $order['status'],
        ];

        // Rule 1: real weight not above the declared weight -> record it and carry on.
        if ($actualWeightKg <= $declared['weight_kg'] + self::WEIGHT_TOLERANCE_KG) {
            $result['reassignment_ready'] = $reassignmentRequired;
            $result['message'] = $reassignmentRequired
                ? 'Vehicle capacity exceeded. Keep the parcel at its original pickup location for reassignment.'
                : 'Weight confirmed. Continue the delivery.';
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
            $result['reassignment_ready'] = $reassignmentRequired;
            $result['message'] = $reassignmentRequired
                ? 'No extra fee applies, but vehicle capacity was exceeded. Keep the parcel at its original pickup location for reassignment.'
                : 'Weight recorded. No extra fee applies.';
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
            'message' => $reassignmentRequired
                ? 'Vehicle capacity exceeded. Stop collection and delivery; after payment, another Courier must take this order.'
                : 'Weight exceeds the declared weight. Stop the delivery: the order is on RTO hold until the client pays the extra fee.',
        ]);
    }

    // Client view: why each order is on hold and how much is still to pay.
    public function getClientHolds(int $clientId): array
    {
        $holds = [];
        foreach ($this->repository->getOpenIncidentsForClient($clientId) as $row) {
            $holds[] = [
                'incident_id' => (int) $row['incident_id'],
                'order_id' => (int) $row['order_id'],
                'declared_weight_kg' => (float) $row['declared_weight_kg'],
                'actual_weight_kg' => (float) $row['actual_weight_kg'],
                'paid_price' => (float) $row['paid_price'],
                'recalculated_price' => (float) $row['recalculated_price'],
                'distance_km' => (float) $row['distance_km'],
                'distance_fee' => (float) $row['distance_fee'],
                'extra_amount' => (float) $row['extra_amount'],
                'reassignment_required' => (bool) $row['reassignment_required'],
                'resolution' => $row['resolution'],
                'created_at' => $row['created_at'],
                'payment_id' => $row['payment_id'] === null ? null : (int) $row['payment_id'],
                'payment_status' => $row['payment_status'],
            ];
        }
        return ['holds' => $holds];
    }

    // Step 1 of the extra payment (inside a transaction): validate the hold and either reuse an
    // open checkout or create a new pending payment row.
    public function prepareExtraPayment(int $incidentId, int $clientId): array
    {
        $incident = $this->repository->lockClientIncident($incidentId, $clientId);
        if ($incident === false) {
            throw new OutOfBoundsException('Hold not found.');
        }
        if ($incident['status'] !== 'awaiting_payment' || $incident['order_status'] !== 'rto_hold') {
            throw new DomainException('This order is no longer on hold.');
        }
        if ($this->repository->hasConfirmedIncidentPayment($incidentId)) {
            throw new DomainException('The extra fee for this order has already been paid.');
        }

        $this->repository->setIncidentResolution($incidentId, 'resume');

        $pending = $this->repository->getPendingIncidentPaymentForUpdate($incidentId);
        if ($pending !== false) {
            if (is_string($pending['checkout_url']) && $pending['checkout_url'] !== '') {
                return [
                    'payment_id' => (int) $pending['payment_id'],
                    'checkout_url' => $pending['checkout_url'],
                ];
            }
            if (!$this->repository->expireStalePayment((int) $pending['payment_id'])) {
                throw new DomainException('A payment attempt is still being initialized. Try again shortly.');
            }
        }

        $amount = round((float) $incident['extra_amount'], 2);
        return [
            'payment_id' => $this->repository->insertIncidentPayment(
                (int) $incident['order_id'],
                $incidentId,
                $amount
            ),
            'checkout_url' => null,
            'amount' => $amount,
            'order_id' => (int) $incident['order_id'],
        ];
    }

    public function saveCheckout(int $paymentId, string $reference, string $checkoutUrl): void
    {
        if (!$this->repository->savePaymentCheckout($paymentId, $reference, $checkoutUrl)) {
            throw new DomainException('The payment attempt could not be updated.');
        }
    }

    public function failPayment(int $paymentId): void
    {
        $this->repository->failPayment($paymentId);
    }

    // Called (inside a transaction) when MockGateway confirms an extra payment.
    public function resolvePaidIncident(int $incidentId, int $userId): void
    {
        $incident = $this->repository->lockIncident($incidentId);
        if ($incident === false || $incident['status'] !== 'awaiting_payment') {
            return;
        }
        $newStatus = $incident['previous_order_status'];
        $orderId = (int) $incident['order_id'];

        if ((int) ($incident['reassignment_required'] ?? 0) === 1) {
            if (!$this->repository->markIncidentResolved($incidentId, 'reassign')) {
                throw new DomainException('The extra payment incident could not be resolved.');
            }
            return;
        }

        if (!$this->repository->setOrderStatus($orderId, 'rto_hold', $newStatus)) {
            throw new DomainException('The order is no longer on RTO hold.');
        }
        $this->repository->markIncidentResolved($incidentId, 'resume');
        $this->repository->logStatus($orderId, $userId, $newStatus);
    }

    // Courier view: orders that can be weighed now, and orders waiting for the Client's payment.
    public function getCourierWeighList(int $courierId): array
    {
        $orders = [];
        foreach ($this->repository->getWeighableOrders($courierId) as $row) {
            $orders[] = [
                'order_id' => (int) $row['order_id'],
                'status' => $row['status'],
                'declared_weight_kg' => round((float) $row['declared_weight_kg'], 3),
                'actual_weight_kg' => $row['actual_weight_kg'] === null ? null : (float) $row['actual_weight_kg'],
                'weighed_at' => $row['weighed_at'],
                'extra_amount' => $row['extra_amount'] === null ? null : (float) $row['extra_amount'],
                'reassignment_required' => (bool) $row['reassignment_required'],
                'reassignment_ready' => (bool) $row['reassignment_ready'],
                'origin_lat' => (float) $row['origin_lat'],
                'origin_long' => (float) $row['origin_long'],
            ];
        }
        return ['orders' => $orders];
    }
}
