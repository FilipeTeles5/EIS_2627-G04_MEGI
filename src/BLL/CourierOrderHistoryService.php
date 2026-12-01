<?php
declare(strict_types=1);

namespace Movio\BLL;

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
}
