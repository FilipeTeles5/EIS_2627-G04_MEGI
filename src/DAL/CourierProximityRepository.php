<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

final class CourierProximityRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getAvailableOrder(int $orderId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT order_id, origin_lat, origin_long
             FROM courier_available_orders
             WHERE order_id = :order_id'
        );
        $statement->execute(['order_id' => $orderId]);
        return $statement->fetch();
    }

    public function getProposalStates(int $orderId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT courier_id, status
             FROM delivery_proposals
             WHERE order_id = :order_id'
        );
        $statement->execute(['order_id' => $orderId]);
        return $statement->fetchAll();
    }

    public function getOrderLoad(int $orderId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(
                        order_row.actual_weight_kg,
                        COALESCE(SUM(product.weight_kg), 0)
                    ) AS weight_kg,
                    COALESCE(SUM(product.volume_m3), 0) AS volume_m3
             FROM orders AS order_row
             LEFT JOIN products AS product ON product.order_id = order_row.order_id
             WHERE order_row.order_id = :order_id
             GROUP BY order_row.order_id, order_row.actual_weight_kg'
        );
        $statement->execute(['order_id' => $orderId]);
        return $statement->fetch();
    }

    public function getOpenRoutes(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT route.route_id, route.status,
                    COALESCE(
                        SUM(COALESCE(order_load.actual_weight_kg, order_load.declared_weight_kg)),
                        0
                    ) AS weight_kg,
                    COALESCE(SUM(order_load.volume_m3), 0) AS volume_m3
             FROM routes AS route
             LEFT JOIN (
                 SELECT assigned_order.route_id, assigned_order.order_id,
                        assigned_order.actual_weight_kg,
                        COALESCE(SUM(product.weight_kg), 0) AS declared_weight_kg,
                        COALESCE(SUM(product.volume_m3), 0) AS volume_m3
                 FROM orders AS assigned_order
                 LEFT JOIN products AS product ON product.order_id = assigned_order.order_id
                 GROUP BY assigned_order.route_id, assigned_order.order_id,
                          assigned_order.actual_weight_kg
             ) AS order_load ON order_load.route_id = route.route_id
             WHERE route.courier_id = :courier_id
               AND route.status IN (:planning_status, :active_status)
             GROUP BY route.route_id, route.status
             ORDER BY route.route_id'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'planning_status' => 'planning',
            'active_status' => 'active',
        ]);
        return $statement->fetchAll();
    }
}
