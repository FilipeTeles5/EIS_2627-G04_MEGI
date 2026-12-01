<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;
use Movio\DAL\CourierOrderHistoryRepository;

final class CourierOrderHistoryService
{
    private CourierOrderHistoryRepository $repository;

    public function __construct(CourierOrderHistoryRepository $repository)
    {
        $this->repository = $repository;
    }

    public function getCompletedDeliveries(int $courierId): array
    {
        $deliveries = [];
        foreach ($this->repository->getCompletedDeliveryRows($courierId) as $row) {
            $orderId = (int) $row['order_id'];
            $orderKey = (string) $orderId;
            if (!isset($deliveries[$orderKey])) {
                $proofType = in_array($row['proof_type'], ['photo', 'signature'], true)
                    ? $row['proof_type']
                    : null;
                $deliveries[$orderKey] = [
                    'id' => $orderId,
                    'status' => 'completed',
                    'destination' => (string) $row['destination'],
                    'completed_at' => $row['completed_at'],
                    'proof_type' => $proofType,
                    'product_count' => 0,
                    'products' => [],
                ];
            }

            if ($row['product_id'] !== null) {
                $deliveries[$orderKey]['products'][] = [
                    'description' => $row['description'],
                    'category' => $row['category'],
                    'weight_kg' => $row['weight_kg'],
                    'volume_m3' => $row['volume_m3'],
                ];
            }
        }

        foreach ($deliveries as &$delivery) {
            $delivery['product_count'] = count($delivery['products']);
        }
        unset($delivery);

        return array_values($deliveries);
    }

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
}
