<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

final class CourierRouteLifecycleRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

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

    public function getRouteOrdersForUpdate(int $routeId): array
    {
        $sql = 'SELECT order_id, route_id, status, completed_at,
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

    public function getRouteOrderForUpdate(int $routeId, int $orderId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT order_id, route_id, status, completed_at,
                    origin_lat, origin_long, dest_lat, dest_long
             FROM orders
             WHERE route_id = :route_id
               AND order_id = :order_id
             FOR UPDATE'
        );
        $statement->execute([
            'route_id' => $routeId,
            'order_id' => $orderId,
        ]);
        return $statement->fetch();
    }

    public function getRouteCapacityForUpdate(int $routeId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT assigned.order_id, assigned.actual_weight_kg,
                    product.weight_kg, product.volume_m3
             FROM orders AS assigned
             INNER JOIN products AS product ON product.order_id = assigned.order_id
             WHERE assigned.route_id = :route_id
             ORDER BY assigned.order_id, product.product_id
             FOR UPDATE'
        );
        $statement->execute(['route_id' => $routeId]);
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

    public function getPaymentStatesForUpdate(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        [$placeholders, $parameters] = $this->orderPlaceholders($orderIds);
        $statement = $this->pdo->prepare(
            'SELECT order_id, status
             FROM payments
             WHERE order_id IN (' . implode(', ', $placeholders) . ')
             ORDER BY order_id, payment_id
             FOR UPDATE'
        );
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
