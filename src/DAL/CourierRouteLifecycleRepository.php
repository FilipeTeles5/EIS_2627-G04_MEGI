<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Provides locked route and order data and persists lifecycle transitions.
final class CourierRouteLifecycleRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Lock the approved courier row before changing route state.
    public function lockApprovedCourier(int $courierId): bool
    {
        $sql = 'SELECT user_id
             FROM users
             WHERE user_id = :courier_id
               AND role = :role
               AND approved_status = :approved_status';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'courier_id' => $courierId,
            'role' => 'courier',
            'approved_status' => 'approved',
        ]);
        return $statement->fetchColumn() !== false;
    }

    // Lock an owned route and load its vehicle approval, licence type, capacity, and document fields.
    public function getOwnedRouteForUpdate(int $routeId, int $courierId): array|false
    {
        $sql = 'SELECT route.route_id, route.status, route.vehicle_id,
                    vehicle.approval_status AS vehicle_approval_status,
                    vehicle.insurance_expiry_date, vehicle.inspection_expiry_date,
                    vehicle.insurance_expiry_doc, vehicle.inspection_expiry_doc,
                    vehicle.type_id, vehicle_type.type_name,
                    vehicle_type.max_weight_kg, vehicle_type.max_vol_m3
             FROM routes AS route
             INNER JOIN vehicles AS vehicle ON vehicle.vehicle_id = route.vehicle_id
             INNER JOIN vehicle_types AS vehicle_type ON vehicle_type.type_id = vehicle.type_id
             WHERE route.route_id = :route_id
               AND route.courier_id = :courier_id';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'route_id' => $routeId,
            'courier_id' => $courierId,
        ]);
        return $statement->fetch();
    }

    // Resolve and lock the route that owns this order for the specified courier.
    public function getOwnedRouteIdForOrderForUpdate(int $orderId, int $courierId): int|false
    {
        $statement = $this->pdo->prepare(
            'SELECT route.route_id
             FROM routes AS route
             INNER JOIN orders AS assigned ON assigned.route_id = route.route_id
             WHERE assigned.order_id = :order_id
               AND route.courier_id = :courier_id
             ORDER BY route.route_id
             LIMIT 1
             FOR UPDATE'
        );
        $statement->execute([
            'order_id' => $orderId,
            'courier_id' => $courierId,
        ]);
        $routeId = $statement->fetchColumn();
        return $routeId === false ? false : (int) $routeId;
    }

    // Lock any other active routes that would block starting this route.
    public function getOtherActiveRoutesForUpdate(int $courierId, int $exceptRouteId): array
    {
        $sql = 'SELECT route_id
             FROM routes
             WHERE courier_id = :courier_id
               AND status = :status
               AND route_id <> :route_id
             ORDER BY route_id';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'courier_id' => $courierId,
            'status' => 'active',
            'route_id' => $exceptRouteId,
        ]);
        return $statement->fetchAll();
    }

    // Lock all route orders and load the fields needed for stop and status checks.
    public function getRouteOrdersForUpdate(int $routeId): array
    {
        $sql = 'SELECT order_id, route_id, status, completed_at, reassignment_required,
                    assignment_generation,
                    origin_lat, origin_long, dest_lat, dest_long
             FROM orders
             WHERE route_id = :route_id
             ORDER BY order_id';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['route_id' => $routeId]);
        return $statement->fetchAll();
    }

    // Lock one order only when it is assigned to the specified route.
    public function getRouteOrderForUpdate(int $routeId, int $orderId): array|false
    {
        $sql = 'SELECT order_id, route_id, status, completed_at, reassignment_required,
                    assignment_generation,
                    origin_lat, origin_long, dest_lat, dest_long
             FROM orders
             WHERE route_id = :route_id
               AND order_id = :order_id';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'route_id' => $routeId,
            'order_id' => $orderId,
        ]);
        return $statement->fetch();
    }

    // Aggregate remaining product volume and measured-or-declared weight across locked route orders.
    public function getRouteCapacityForUpdate(int $routeId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT assigned.order_id, assigned.actual_weight_kg,
                    product.weight_kg, product.volume_m3
             FROM orders AS assigned
             INNER JOIN products AS product ON product.order_id = assigned.order_id
             WHERE assigned.route_id = :route_id
               AND assigned.status NOT IN (:completed_status, :returned_status)
             ORDER BY assigned.order_id, product.product_id
             FOR UPDATE'
        );
        $statement->execute([
            'route_id' => $routeId,
            'completed_status' => 'completed',
            'returned_status' => 'returned',
        ]);
        $orders = [];
        foreach ($statement->fetchAll() as $row) {
            $orderId = (int) $row['order_id'];
            if (!isset($orders[$orderId])) {
                $orders[$orderId] = [
                    'actual_weight_kg' => $row['actual_weight_kg'],
                    'declared_weight_kg' => 0.0,
                    'volume_m3' => 0.0,
                ];
            }
            $orders[$orderId]['declared_weight_kg'] += (float) $row['weight_kg'];
            $orders[$orderId]['volume_m3'] += (float) $row['volume_m3'];
        }

        $weight = 0.0;
        $volume = 0.0;
        foreach ($orders as $order) {
            $weight += $order['actual_weight_kg'] === null
                ? $order['declared_weight_kg']
                : (float) $order['actual_weight_kg'];
            $volume += $order['volume_m3'];
        }
        return ['weight_kg' => $weight, 'volume_m3' => $volume];
    }

    // Lock payment rows and summarize confirmed and pending states for each order.
    public function getPaymentStatesForUpdate(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        [$placeholders, $parameters] = $this->orderPlaceholders($orderIds);
        $sql = 'SELECT order_id, status
             FROM payments
             WHERE order_id IN (' . implode(', ', $placeholders) . ')
             ORDER BY order_id, payment_id';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        $states = [];
        foreach ($orderIds as $orderId) {
            $states[$orderId] = ['confirmed' => false, 'pending' => false];
        }
        foreach ($statement->fetchAll() as $payment) {
            $orderId = (int) $payment['order_id'];
            if ($payment['status'] === 'confirmed') {
                $states[$orderId]['confirmed'] = true;
            } elseif ($payment['status'] === 'pending') {
                $states[$orderId]['pending'] = true;
            }
        }
        return $states;
    }

    // Check the latest locked RTO incident and its extra-payment confirmation.
    public function hasUnpaidReassignmentIncidentForUpdate(int $orderId): bool
    {
        $sql = 'SELECT incident.status,
                    EXISTS (
                        SELECT 1
                        FROM payments AS extra_payment
                        WHERE extra_payment.rto_incident_id = incident.incident_id
                          AND extra_payment.status = :confirmed_status
                    ) AS payment_confirmed
             FROM rto_incidents AS incident
             WHERE incident.order_id = :order_id
             ORDER BY incident.incident_id DESC
             LIMIT 1';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'order_id' => $orderId,
            'confirmed_status' => 'confirmed',
        ]);
        $incident = $statement->fetch();
        return $incident !== false &&
            ($incident['status'] !== 'resolved' || (int) $incident['payment_confirmed'] !== 1);
    }

    // Conditionally clear route ownership, advance assignment generation, and reset dispatch state.
    public function releaseOrderForReassignment(int $routeId, int $orderId, int $courierId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE orders
             SET route_id = NULL,
                 status = :pending_status,
                 assignment_generation = assignment_generation + 1,
                 reassignment_excluded_courier_id = :courier_id,
                 dispatch_cycle = 1,
                 dispatch_cycle_exhausted_at = NULL,
                 dispatch_available_to_all = 0
             WHERE order_id = :order_id
               AND route_id = :route_id
               AND reassignment_required = 1
               AND status IN (:initiated_status, :in_progress_status, :hold_status)'
        );
        $statement->execute([
            'pending_status' => 'pending',
            'order_id' => $orderId,
            'route_id' => $routeId,
            'courier_id' => $courierId,
            'initiated_status' => 'initiated',
            'in_progress_status' => 'in_progress',
            'hold_status' => 'rto_hold',
        ]);
        return $statement->rowCount() === 1;
    }

    // Expire outstanding proposals when an order is released for reassignment.
    public function expirePendingProposalsForReassignment(int $orderId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE delivery_proposals
             SET status = :expired_status
             WHERE order_id = :order_id
               AND status = :pending_status'
        );
        $statement->execute([
            'expired_status' => 'expired',
            'order_id' => $orderId,
            'pending_status' => 'pending',
        ]);
    }

    // Complete an active route only when no orders remain assigned to it.
    public function closeRouteIfEmpty(int $routeId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE routes
             SET status = :completed_status
             WHERE route_id = :route_id
               AND status = :active_status
               AND NOT EXISTS (
                   SELECT 1 FROM orders WHERE route_id = :route_id_check
               )'
        );
        $statement->execute([
            'completed_status' => 'completed',
            'route_id' => $routeId,
            'active_status' => 'active',
            'route_id_check' => $routeId,
        ]);
        return $statement->rowCount() === 1;
    }

    // Lock and load the delivery-proof record for the order.
    public function getEpodForUpdate(int $orderId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT epod_id, proof_type, file_path, submitted_at
             FROM epods
             WHERE order_id = :order_id
             LIMIT 1
             FOR UPDATE'
        );
        $statement->execute(['order_id' => $orderId]);
        return $statement->fetch();
    }

    // Persist the proof type and private stored-file reference for an order.
    public function insertEpod(int $orderId, string $proofType, string $filePath): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO epods (order_id, proof_type, file_path)
             VALUES (:order_id, :proof_type, :file_path)'
        );
        $statement->execute([
            'order_id' => $orderId,
            'proof_type' => $proofType,
            'file_path' => $filePath,
        ]);
    }

    // Perform a conditional route-state transition and report whether it succeeded.
    public function setRouteStatus(int $routeId, string $from, string $to): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE routes
             SET status = :new_status
             WHERE route_id = :route_id
               AND status = :old_status'
        );
        $statement->execute([
            'new_status' => $to,
            'route_id' => $routeId,
            'old_status' => $from,
        ]);
        return $statement->rowCount() === 1;
    }

    // Perform a conditional order-state transition, optionally stamping completion time.
    public function setOrderStatus(int $orderId, string $from, string $to, bool $complete): bool
    {
        $sql = 'UPDATE orders SET status = :new_status';
        if ($complete) {
            $sql .= ', completed_at = CURRENT_TIMESTAMP';
        }
        $sql .= ' WHERE order_id = :order_id AND status = :old_status';
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'new_status' => $to,
            'order_id' => $orderId,
            'old_status' => $from,
        ]);
        return $statement->rowCount() === 1;
    }

    // Append the courier-attributed status change to the order history.
    public function logOrderStatus(int $orderId, int $courierId, string $status): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO order_status_log (order_id, changed_by_user_id, status_name)
             VALUES (:order_id, :courier_id, :status_name)'
        );
        $statement->execute([
            'order_id' => $orderId,
            'courier_id' => $courierId,
            'status_name' => $status,
        ]);
    }

    // Build unique bound parameter names for a variable order-ID list.
    private function orderPlaceholders(array $orderIds): array
    {
        $placeholders = [];
        $parameters = [];
        foreach (array_values($orderIds) as $index => $orderId) {
            $key = 'order_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $orderId;
        }
        return [$placeholders, $parameters];
    }
}
