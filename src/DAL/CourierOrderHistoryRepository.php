<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Queries completed delivery history, known locations, and proof records.
final class CourierOrderHistoryRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Fetch completed orders with their route, vehicle, proof, and product details.
    public function getCompletedDeliveryRows(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT completed.order_id, completed.completed_at,
                    CONCAT(completed.origin_lat, \', \', completed.origin_long) AS origin,
                    CONCAT(completed.dest_lat, \', \', completed.dest_long) AS destination,
                    completed.origin_lat, completed.origin_long,
                    completed.dest_lat, completed.dest_long,
                    assigned_route.route_id, assigned_route.status AS route_status,
                    assigned_route.created_at AS route_created_at,
                    assigned_route.vehicle_id, vehicle.model AS vehicle_model,
                    vehicle.license_plate, vehicle_type.type_name AS vehicle_type,
                    proof.proof_type, proof.submitted_at AS proof_submitted_at,
                    CASE WHEN proof.file_path IS NOT NULL AND proof.file_path <> \'\'
                        THEN 1 ELSE 0 END AS proof_available,
                    product.product_id, product.description, product.category,
                    product.weight_kg, product.volume_m3
             FROM orders AS completed
             INNER JOIN routes AS assigned_route
                 ON assigned_route.route_id = completed.route_id
             LEFT JOIN vehicles AS vehicle
                 ON vehicle.vehicle_id = assigned_route.vehicle_id
             LEFT JOIN vehicle_types AS vehicle_type
                 ON vehicle_type.type_id = vehicle.type_id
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

    // Fetch the courier’s most recent completed destination with valid completion data.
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

    // Prefer the latest valid completed destination outside the current route, then fall back to profile coordinates.
    public function getLastKnownLocationForCourier(int $courierId, int $excludeRouteId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT completed.order_id, completed.completed_at,
                    completed.dest_lat AS latitude, completed.dest_long AS longitude,
                    \'completed_delivery\' AS location_source
             FROM orders AS completed
             INNER JOIN routes AS assigned_route
                 ON assigned_route.route_id = completed.route_id
             WHERE assigned_route.courier_id = :courier_id
               AND completed.route_id <> :exclude_route_id
               AND completed.status = :status
               AND completed.completed_at IS NOT NULL
               AND completed.dest_lat BETWEEN -90 AND 90
               AND completed.dest_long BETWEEN -180 AND 180
             UNION ALL
             SELECT NULL AS order_id, NULL AS completed_at,
                    courier.initial_latitude AS latitude,
                    courier.initial_longitude AS longitude,
                    \'initial\' AS location_source
             FROM users AS courier
             WHERE courier.user_id = :initial_courier_id
               AND courier.role = \'courier\'
               AND courier.initial_latitude IS NOT NULL
               AND courier.initial_longitude IS NOT NULL
               AND NOT EXISTS (
                   SELECT 1
                   FROM orders AS completed
                   INNER JOIN routes AS assigned_route
                       ON assigned_route.route_id = completed.route_id
                   WHERE assigned_route.courier_id = :history_courier_id
                     AND completed.route_id <> :initial_exclude_route_id
                     AND completed.status = \'completed\'
                     AND completed.completed_at IS NOT NULL
                     AND completed.dest_lat BETWEEN -90 AND 90
                     AND completed.dest_long BETWEEN -180 AND 180
               )
             ORDER BY completed_at DESC, order_id DESC
             LIMIT 1'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'exclude_route_id' => $excludeRouteId,
            'status' => 'completed',
            'initial_courier_id' => $courierId,
            'history_courier_id' => $courierId,
            'initial_exclude_route_id' => $excludeRouteId,
        ]);
        return $statement->fetch();
    }

    // Keep only approved-courier locations sourced from completed deliveries.
    public function getLastCompletedDeliveriesForApprovedCouriers(): array
    {
        return array_values(array_filter(
            $this->getLastKnownLocationsForApprovedCouriers(),
            static fn(array $location): bool => $location['location_source'] === 'completed_delivery'
        ));
    }

    // Return each approved courier’s latest completion, or initial coordinates when no history exists.
    public function getLastKnownLocationsForApprovedCouriers(): array
    {
        $statement = $this->pdo->query(
            'SELECT courier.user_id AS courier_id, completed.order_id,
                    completed.completed_at, completed.dest_lat AS latitude,
                    completed.dest_long AS longitude,
                    \'completed_delivery\' AS location_source
             FROM users AS courier
             INNER JOIN routes AS assigned_route
                 ON assigned_route.courier_id = courier.user_id
             INNER JOIN orders AS completed
                 ON completed.route_id = assigned_route.route_id
             WHERE courier.role = \'courier\'
               AND courier.approved_status = \'approved\'
               AND completed.status = \'completed\'
               AND completed.completed_at IS NOT NULL
               AND NOT EXISTS (
                   SELECT 1
                   FROM orders AS newer
                   INNER JOIN routes AS newer_route
                       ON newer_route.route_id = newer.route_id
                   WHERE newer_route.courier_id = courier.user_id
                     AND newer.status = \'completed\'
                     AND newer.completed_at IS NOT NULL
                     AND (
                         newer.completed_at > completed.completed_at
                         OR (
                             newer.completed_at = completed.completed_at
                             AND newer.order_id > completed.order_id
                         )
                     )
               )
             UNION ALL
             SELECT courier.user_id AS courier_id, NULL AS order_id,
                    NULL AS completed_at, courier.initial_latitude AS latitude,
                    courier.initial_longitude AS longitude,
                    \'initial\' AS location_source
             FROM users AS courier
             WHERE courier.role = \'courier\'
               AND courier.approved_status = \'approved\'
               AND courier.initial_latitude IS NOT NULL
               AND courier.initial_longitude IS NOT NULL
               AND NOT EXISTS (
                   SELECT 1
                   FROM orders AS completed
                   INNER JOIN routes AS assigned_route
                       ON assigned_route.route_id = completed.route_id
                   WHERE assigned_route.courier_id = courier.user_id
                     AND completed.status = \'completed\'
                     AND completed.completed_at IS NOT NULL
               )
             ORDER BY courier_id'
        );
        return $statement->fetchAll();
    }

    // Fetch proof only when it belongs to this approved courier’s completed delivery.
    public function getCompletedProof(int $courierId, int $orderId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT proof.proof_type, proof.file_path
             FROM epods AS proof
             INNER JOIN orders AS completed ON completed.order_id = proof.order_id
             INNER JOIN routes AS assigned_route
                 ON assigned_route.route_id = completed.route_id
             INNER JOIN users AS courier
                 ON courier.user_id = assigned_route.courier_id
                AND courier.role = :role
                AND courier.approved_status = :approved_status
             WHERE assigned_route.courier_id = :courier_id
               AND completed.order_id = :order_id
               AND completed.status = :status
               AND completed.completed_at IS NOT NULL'
        );
        $statement->execute([
            'role' => 'courier',
            'approved_status' => 'approved',
            'courier_id' => $courierId,
            'order_id' => $orderId,
            'status' => 'completed',
        ]);
        return $statement->fetch();
    }
}
