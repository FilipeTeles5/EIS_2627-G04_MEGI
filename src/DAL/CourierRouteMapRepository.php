<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

final class CourierRouteMapRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getOwnedRoute(int $routeId, int $courierId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT route.route_id, route.status AS route_status,
                    vehicle.vehicle_id, vehicle.model, vehicle.license_plate,
                    vehicle.approval_status AS vehicle_approval_status,
                    vehicle_type.type_name,
                    vehicle_type.max_weight_kg, vehicle_type.max_vol_m3,
                    assigned.order_id, assigned.status AS order_status,
                    assigned.completed_at AS order_completed_at,
                    assigned.origin_lat, assigned.origin_long,
                    assigned.dest_lat, assigned.dest_long,
                    EXISTS (
                        SELECT 1 FROM payments AS confirmed_payment
                        WHERE confirmed_payment.order_id = assigned.order_id
                          AND confirmed_payment.status = \'confirmed\'
                    ) AS payment_confirmed,
                    EXISTS (
                        SELECT 1 FROM payments AS pending_payment
                        WHERE pending_payment.order_id = assigned.order_id
                          AND pending_payment.status = \'pending\'
                    ) AS payment_pending,
                    EXISTS (
                        SELECT 1 FROM epods AS proof
                        WHERE proof.order_id = assigned.order_id
                          AND proof.proof_type IN (\'photo\', \'signature\')
                          AND TRIM(proof.file_path) <> \'\'
                          AND proof.submitted_at IS NOT NULL
                    ) AS proof_valid
             FROM routes AS route
             INNER JOIN vehicles AS vehicle ON vehicle.vehicle_id = route.vehicle_id
             INNER JOIN vehicle_types AS vehicle_type ON vehicle_type.type_id = vehicle.type_id
             LEFT JOIN orders AS assigned ON assigned.route_id = route.route_id
             WHERE route.route_id = :route_id
               AND route.courier_id = :courier_id
             ORDER BY assigned.order_id'
        );
        $statement->execute([
            'route_id' => $routeId,
            'courier_id' => $courierId,
        ]);
        $rows = $statement->fetchAll();
        if ($rows === []) {
            return false;
        }

        $first = $rows[0];
        $route = [
            'route_id' => (int) $first['route_id'],
            'status' => $first['route_status'],
            'vehicle' => [
                'vehicle_id' => (int) $first['vehicle_id'],
                'model' => $first['model'],
                'license_plate' => $first['license_plate'],
                'approval_status' => $first['vehicle_approval_status'],
                'type_name' => $first['type_name'],
                'max_weight_kg' => $first['max_weight_kg'],
                'max_vol_m3' => $first['max_vol_m3'],
            ],
            'orders' => [],
        ];

        foreach ($rows as $row) {
            if ($row['order_id'] === null) {
                continue;
            }
            $route['orders'][] = [
                'order_id' => (int) $row['order_id'],
                'status' => $row['order_status'],
                'completed_at' => $row['order_completed_at'],
                'payment_confirmed' => (bool) $row['payment_confirmed'],
                'payment_pending' => (bool) $row['payment_pending'],
                'proof_valid' => (bool) $row['proof_valid'],
                'origin_lat' => $row['origin_lat'],
                'origin_long' => $row['origin_long'],
                'dest_lat' => $row['dest_lat'],
                'dest_long' => $row['dest_long'],
            ];
        }

        return $route;
    }
}
