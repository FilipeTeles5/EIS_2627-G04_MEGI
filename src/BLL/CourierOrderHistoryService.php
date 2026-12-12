<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;
use Movio\DAL\CourierOrderHistoryRepository;

// Builds courier delivery history and resolves its latest known location and proof.
final class CourierOrderHistoryService
{
    private CourierOrderHistoryRepository $repository;

    public function __construct(CourierOrderHistoryRepository $repository)
    {
        $this->repository = $repository;
    }

    // Group joined rows by delivery, attach product details, and total each order’s weight and volume.
    public function getCompletedDeliveries(int $courierId): array
    {
        $deliveries = [];
        foreach ($this->repository->getCompletedDeliveryRows($courierId) as $row) {
            $orderId = (int) $row['order_id'];
            $orderKey = (string) $orderId;
            // The joined query repeats order fields for each product, so initialize each delivery only once.
            if (!isset($deliveries[$orderKey])) {
                $proofType = (int) $row['proof_available'] === 1 &&
                    in_array($row['proof_type'], ['photo', 'signature'], true)
                    ? $row['proof_type']
                    : null;
                $deliveries[$orderKey] = [
                    'id' => $orderId,
                    'status' => 'completed',
                    'origin' => (string) $row['origin'],
                    'destination' => (string) $row['destination'],
                    'origin_lat' => (float) $row['origin_lat'],
                    'origin_long' => (float) $row['origin_long'],
                    'destination_lat' => (float) $row['dest_lat'],
                    'destination_long' => (float) $row['dest_long'],
                    'completed_at' => $row['completed_at'],
                    'route' => [
                        'id' => (int) $row['route_id'],
                        'status' => (string) $row['route_status'],
                        'created_at' => (string) $row['route_created_at'],
                    ],
                    'vehicle' => $row['vehicle_id'] === null ? null : [
                        'id' => (int) $row['vehicle_id'],
                        'model' => (string) $row['vehicle_model'],
                        'license_plate' => $row['license_plate'] === null
                            ? null
                            : (string) $row['license_plate'],
                        'type_name' => $row['vehicle_type'] === null
                            ? null
                            : (string) $row['vehicle_type'],
                    ],
                    'proof_type' => $proofType,
                    'proof_submitted_at' => $proofType === null
                        ? null
                        : $row['proof_submitted_at'],
                    'product_count' => 0,
                    'products' => [],
                    'weight_kg' => 0.0,
                    'volume_m3' => 0.0,
                ];
            }

            if ($row['product_id'] !== null) {
                $deliveries[$orderKey]['products'][] = [
                    'description' => $row['description'],
                    'category' => $row['category'],
                    'weight_kg' => $row['weight_kg'],
                    'volume_m3' => $row['volume_m3'],
                ];
                $deliveries[$orderKey]['weight_kg'] += (float) $row['weight_kg'];
                $deliveries[$orderKey]['volume_m3'] += (float) $row['volume_m3'];
            }
        }

        foreach ($deliveries as &$delivery) {
            $delivery['product_count'] = count($delivery['products']);
        }
        unset($delivery);

        return array_values($deliveries);
    }

    // Return the latest completed destination in the courier-history response format.
    public function getLastCompletedDelivery(int $courierId): ?array
    {
        if ($courierId < 1) {
            throw new InvalidArgumentException('Courier identifiers must be positive integers.');
        }

        $delivery = $this->repository->getLastCompletedDelivery($courierId);
        if ($delivery === false) {
            return null;
        }

        return [
            'order_id' => (int) $delivery['order_id'],
            'route_id' => (int) $delivery['route_id'],
            'completed_at' => (string) $delivery['completed_at'],
            'latitude' => (float) $delivery['latitude'],
            'longitude' => (float) $delivery['longitude'],
        ];
    }

    // Normalize the last usable historical or initial location, ignoring invalid coordinates.
    public function getLastKnownLocation(int $courierId, int $excludeRouteId): ?array
    {
        if ($courierId < 1 || $excludeRouteId < 1) {
            throw new InvalidArgumentException('Courier and route identifiers must be positive integers.');
        }

        $location = $this->repository->getLastKnownLocationForCourier($courierId, $excludeRouteId);
        if ($location === false) {
            return null;
        }

        try {
            $coordinates = CourierInitialLocation::fromInput(
                $location['latitude'],
                $location['longitude']
            );
        } catch (InvalidArgumentException) {
            return null;
        }

        return $coordinates;
    }

    // Return a valid proof reference only for the courier’s completed order.
    public function getCompletedProofFile(int $courierId, int $orderId): array|false
    {
        if ($courierId < 1 || $orderId < 1) {
            throw new InvalidArgumentException('Courier and order identifiers must be positive integers.');
        }

        $proof = $this->repository->getCompletedProof($courierId, $orderId);
        if (
            $proof === false ||
            !in_array($proof['proof_type'], ['photo', 'signature'], true) ||
            !is_string($proof['file_path']) ||
            trim($proof['file_path']) === ''
        ) {
            return false;
        }

        return [
            'proof_type' => $proof['proof_type'],
            'file_path' => $proof['file_path'],
        ];
    }
}
