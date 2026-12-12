<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;
use Movio\DAL\OrderTrackingRepository;

// Returns a client's authorized order-tracking information.
final class OrderTrackingService
{
    private OrderTrackingRepository $repository;

    public function __construct(OrderTrackingRepository $repository)
    {
        $this->repository = $repository;
    }

    // Build owner-scoped order, product, status-history, and proof details for a client.
    public function getOrderForClient(int $clientId, int $orderId): array|false
    {
        if ($clientId < 1 || $orderId < 1) {
            throw new InvalidArgumentException('Client and order identifiers must be positive integers.');
        }

        $row = $this->repository->findOrderForClient($clientId, $orderId);
        if ($row === false) {
            return false;
        }

        $history = array_map(
            static fn(array $event): array => [
                'status' => (string) $event['status_name'],
                'changed_at' => (string) $event['changed_at'],
            ],
            $this->repository->getStatusHistoryForClientOrder($clientId, $orderId)
        );
        $products = array_map(
            static fn(array $product): array => [
                'description' => (string) $product['description'],
                'category' => (string) $product['category'],
                'weight_kg' => (float) $product['weight_kg'],
                'volume_m3' => (float) $product['volume_m3'],
            ],
            $this->repository->getProductsForClientOrder($clientId, $orderId)
        );
        $proofAvailable = (int) $row['proof_available'] === 1;

        return [
            'order' => [
                'id' => (int) $row['order_id'],
                'status' => $row['status'] === 'in_progress' ? 'in-progress' : (string) $row['status'],
                'route_id' => $row['route_id'] === null ? null : (int) $row['route_id'],
                'attempt' => (int) $row['attempt'],
                'pickup' => number_format((float) $row['origin_lat'], 6, '.', '') . ', ' .
                    number_format((float) $row['origin_long'], 6, '.', ''),
                'destination' => number_format((float) $row['dest_lat'], 6, '.', '') . ', ' .
                    number_format((float) $row['dest_long'], 6, '.', ''),
            ],
            'products' => $products,
            'status_history' => $history,
            'proof' => [
                'available' => $proofAvailable,
                'type' => $proofAvailable ? (string) $row['proof_type'] : null,
                'submitted_at' => $proofAvailable ? (string) $row['submitted_at'] : null,
            ],
        ];
    }
}
