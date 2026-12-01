<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

final class CourierOrderHistoryRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getCompletedDeliveryRows(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT completed.order_id, completed.completed_at,
                    CONCAT(completed.dest_lat, \', \', completed.dest_long) AS destination,
                    proof.proof_type,
                    product.product_id, product.description, product.category,
                    product.weight_kg, product.volume_m3
             FROM orders AS completed
             INNER JOIN routes AS assigned_route
                 ON assigned_route.route_id = completed.route_id
             LEFT JOIN epods AS proof ON proof.order_id = completed.order_id
             LEFT JOIN products AS product ON product.order_id = completed.order_id
             WHERE assigned_route.courier_id = :courier_id
               AND completed.status = :status
             ORDER BY completed.completed_at DESC, completed.order_id DESC,
                      product.product_id'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'status' => 'completed',
        ]);
        return $statement->fetchAll();
    }

    public function getLastCompletedDelivery(int $courierId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT completed.order_id, completed.route_id, completed.completed_at,
                    completed.dest_lat AS latitude, completed.dest_long AS longitude
             FROM orders AS completed
             INNER JOIN routes AS assigned_route
                 ON assigned_route.route_id = completed.route_id
             WHERE assigned_route.courier_id = :courier_id
               AND completed.status = :status
               AND completed.completed_at IS NOT NULL
             ORDER BY completed.completed_at DESC, completed.order_id DESC
             LIMIT 1'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'status' => 'completed',
        ]);
        return $statement->fetch();
    }
}
