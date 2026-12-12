<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Loads route-pooling data and persists planning-route assignments.
final class RoutePoolRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Lock and return a user only when the supplied ID identifies an approved courier.
    public function getCourier(array $courierIds): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT user_id
             FROM users
             WHERE user_id = :courier_id
               AND role = :role
               AND approved_status = :approved_status
             FOR UPDATE'
        );
        $statement->execute([
            'courier_id' => $courierIds['courier_id'],
            'role' => 'courier',
            'approved_status' => 'approved',
        ]);
        return $statement->fetch();
    }

    // Load an approved courier-owned vehicle and its capacity and document data.
    public function getApprovedVehicle(int $courierId, int $vehicleId): array|false
    {
        $sql = 'SELECT vehicles.vehicle_id, vehicles.model, vehicles.license_plate,
                    vehicles.type_id, vehicle_types.type_name,
                    vehicle_types.max_weight_kg, vehicle_types.max_vol_m3,
                    vehicles.insurance_expiry_date, vehicles.inspection_expiry_date,
                    vehicles.insurance_expiry_doc, vehicles.inspection_expiry_doc
             FROM vehicles
             INNER JOIN vehicle_types ON vehicle_types.type_id = vehicles.type_id
             WHERE vehicles.vehicle_id = :vehicle_id
               AND vehicles.courier_id = :courier_id
               AND vehicles.approval_status = :approval_status';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'vehicle_id' => $vehicleId,
            'courier_id' => $courierId,
            'approval_status' => 'approved',
        ]);
        return $statement->fetch();
    }

    // Lock the courier’s planning and active routes.
    public function getOpenRoutes(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT route_id, status, vehicle_id
             FROM routes
             WHERE courier_id = :courier_id
               AND status IN (:planning_status, :active_status)
             ORDER BY route_id DESC
             FOR UPDATE'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'planning_status' => 'planning',
            'active_status' => 'active',
        ]);
        return $statement->fetchAll();
    }

    // Lock selected orders in ID order to stabilize assignment checks.
    public function getOrdersForUpdate(array $orderIds): array
    {
        $placeholders = [];
        $parameters = [];
        foreach ($orderIds as $index => $orderId) {
            $key = 'order_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $orderId;
        }
        $statement = $this->pdo->prepare(
            'SELECT order_id, status, route_id
             FROM orders
             WHERE order_id IN (' . implode(', ', $placeholders) . ')
             ORDER BY order_id
             FOR UPDATE'
        );
        $statement->execute($parameters);
        return $statement->fetchAll();
    }

    // Return selected order IDs with at least one confirmed payment.
    public function getConfirmedPayments(array $orderIds): array
    {
        $placeholders = [];
        $parameters = [];
        foreach ($orderIds as $index => $orderId) {
            $key = 'order_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $orderId;
        }
        $statement = $this->pdo->prepare(
            'SELECT DISTINCT order_id
             FROM payments
             WHERE status = :confirmed_status
               AND order_id IN (' . implode(', ', $placeholders) . ')
             FOR UPDATE'
        );
        $parameters['confirmed_status'] = 'confirmed';
        $statement->execute($parameters);
        return array_map(
            static fn(array $row): int => (int) $row['order_id'],
            $statement->fetchAll()
        );
    }

    // Sum selected orders’ volume and measured weight, falling back to product totals.
    public function sumOrderProducts(array $orderIds): array
    {
        $placeholders = [];
        $parameters = [];
        foreach ($orderIds as $index => $orderId) {
            $key = 'order_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $orderId;
        }
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(
                        SUM(COALESCE(order_load.actual_weight_kg, order_load.declared_weight_kg)),
                        0
                    ) AS weight_kg,
                    COALESCE(SUM(order_load.volume_m3), 0) AS volume_m3
             FROM (
                 SELECT order_row.order_id, order_row.actual_weight_kg,
                        COALESCE(SUM(product.weight_kg), 0) AS declared_weight_kg,
                        COALESCE(SUM(product.volume_m3), 0) AS volume_m3
                 FROM orders AS order_row
                 LEFT JOIN products AS product ON product.order_id = order_row.order_id
                 WHERE order_row.order_id IN (' . implode(', ', $placeholders) . ')
                 GROUP BY order_row.order_id, order_row.actual_weight_kg
             ) AS order_load'
        );
        $statement->execute($parameters);
        return $statement->fetch();
    }

    // Sum unfinished route load, excluding completed/returned orders and preferring measured weight.
    public function sumRouteProducts(int $routeId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(
                        SUM(COALESCE(order_load.actual_weight_kg, order_load.declared_weight_kg)),
                        0
                    ) AS weight_kg,
                    COALESCE(SUM(order_load.volume_m3), 0) AS volume_m3
             FROM (
                 SELECT assigned.order_id, assigned.actual_weight_kg,
                        COALESCE(SUM(product.weight_kg), 0) AS declared_weight_kg,
                        COALESCE(SUM(product.volume_m3), 0) AS volume_m3
                 FROM orders AS assigned
                 LEFT JOIN products AS product ON product.order_id = assigned.order_id
                 WHERE assigned.route_id = :route_id
                   AND assigned.status NOT IN (:completed_status, :returned_status)
                 GROUP BY assigned.order_id, assigned.actual_weight_kg
             ) AS order_load'
        );
        $statement->execute([
            'route_id' => $routeId,
            'completed_status' => 'completed',
            'returned_status' => 'returned',
        ]);
        return $statement->fetch();
    }

    // Create a new planning route for the selected courier and vehicle.
    public function createPlanningRoute(int $courierId, int $vehicleId): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO routes (courier_id, vehicle_id, status)
             VALUES (:courier_id, :vehicle_id, :status)'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'vehicle_id' => $vehicleId,
            'status' => 'planning',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    // Change the vehicle only on the courier’s existing planning route.
    public function updatePlanningRouteVehicle(int $routeId, int $courierId, int $vehicleId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE routes
             SET vehicle_id = :vehicle_id
             WHERE route_id = :route_id
               AND courier_id = :courier_id
               AND status = :status'
        );
        $statement->execute([
            'vehicle_id' => $vehicleId,
            'route_id' => $routeId,
            'courier_id' => $courierId,
            'status' => 'planning',
        ]);
    }

    // Assign pending orders, reset dispatch/reassignment state, and append initiated status logs.
    public function assignOrders(array $orderIds, int $routeId, int $courierId): void
    {
        $placeholders = [];
        $parameters = [
            'route_id' => $routeId,
            'status' => 'initiated',
            'pending_status' => 'pending',
        ];
        foreach ($orderIds as $index => $orderId) {
            $key = 'order_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $orderId;
        }
        $statement = $this->pdo->prepare(
            'UPDATE orders
             SET route_id = :route_id,
                 status = :status,
                 reassignment_required = 0,
                 reassignment_excluded_courier_id = NULL,
                 dispatch_cycle = 1,
                 dispatch_cycle_exhausted_at = NULL,
                 dispatch_available_to_all = 0
             WHERE order_id IN (' . implode(', ', $placeholders) . ')
               AND route_id IS NULL
               AND status = :pending_status'
        );
        $statement->execute($parameters);
        if ($statement->rowCount() !== count($orderIds)) {
            throw new \RuntimeException('One or more orders are no longer eligible for assignment.');
        }

        $logStatement = $this->pdo->prepare(
            'INSERT INTO order_status_log (order_id, changed_by_user_id, status_name)
             VALUES (:order_id, :courier_id, :status_name)'
        );
        foreach ($orderIds as $orderId) {
            $logStatement->execute([
                'order_id' => $orderId,
                'courier_id' => $courierId,
                'status_name' => 'initiated',
            ]);
        }
    }

    // Lock a planning route only when it belongs to the courier.
    public function getPlanningRoute(int $routeId, int $courierId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT route_id, status, vehicle_id
             FROM routes
             WHERE route_id = :route_id
               AND courier_id = :courier_id
               AND status = :status
             FOR UPDATE'
        );
        $statement->execute([
            'route_id' => $routeId,
            'courier_id' => $courierId,
            'status' => 'planning',
        ]);
        return $statement->fetch();
    }

    // Unassign the initiated order, advance its generation, reset dispatch state, and log pending status.
    public function removeOrderFromPlanningRoute(int $routeId, int $courierId, int $orderId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE orders
            SET route_id = NULL,
                status = :pending_status,
                assignment_generation = assignment_generation + 1,
                dispatch_cycle = 1,
                dispatch_cycle_exhausted_at = NULL,
                dispatch_available_to_all = 0,
                reassignment_excluded_courier_id = NULL
            WHERE order_id = :order_id
                AND route_id = :route_id
                AND status = :initiated_status'
        );
        $statement->execute([
            'pending_status' => 'pending',
            'order_id' => $orderId,
            'route_id' => $routeId,
            'initiated_status' => 'initiated',
        ]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('The order is no longer assigned to this planning route.');
        }

        $logStatement = $this->pdo->prepare(
            'INSERT INTO order_status_log (order_id, changed_by_user_id, status_name)
             VALUES (:order_id, :courier_id, :status_name)'
        );
        $logStatement->execute([
            'order_id' => $orderId,
            'courier_id' => $courierId,
            'status_name' => 'pending',
        ]);
    }
}
