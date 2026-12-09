<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Data access for CSV export (SELECT) and import (lookups and INSERT). All queries are prepared.
final class CsvRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // ---- Export ------------------------------------------------------------

    // Accounts by role. password_hash and nif are never exported.
    public function exportUsers(array $roles): array
    {
        $placeholders = [];
        $parameters = [];
        foreach (array_values($roles) as $index => $role) {
            $placeholders[] = ':role_' . $index;
            $parameters['role_' . $index] = $role;
        }
        $statement = $this->pdo->prepare(
            'SELECT user_id, username, email, name, phone, role, approved_status, created_at
             FROM users
             WHERE role IN (' . implode(', ', $placeholders) . ')
             ORDER BY user_id'
        );
        $statement->execute($parameters);
        return $statement->fetchAll();
    }

    // Vehicles with the courier's email and the type name instead of internal IDs.
    public function exportVehicles(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicle.vehicle_id, courier.email AS courier_email, vehicle_type.type_name,
                    vehicle.license_plate, vehicle.model, vehicle_type.max_weight_kg, vehicle_type.max_vol_m3,
                    vehicle.insurance_expiry_date, vehicle.inspection_expiry_date,
                    vehicle.approval_status, vehicle.created_at
             FROM vehicles AS vehicle
             INNER JOIN users AS courier ON courier.user_id = vehicle.courier_id
             INNER JOIN vehicle_types AS vehicle_type ON vehicle_type.type_id = vehicle.type_id
             ORDER BY vehicle.vehicle_id'
        );
        $statement->execute();
        return $statement->fetchAll();
    }

    // Orders with product totals (one row per order).
    public function exportOrders(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT o.order_id, client.email AS client_email, o.route_id,
                    o.origin_lat, o.origin_long, o.dest_lat, o.dest_long,
                    o.status, o.attempt, o.total_price,
                    COUNT(product.product_id) AS product_count,
                    COALESCE(SUM(product.weight_kg), 0) AS declared_weight_kg,
                    COALESCE(SUM(product.volume_m3), 0) AS volume_m3,
                    o.actual_weight_kg, o.created_at, o.completed_at
             FROM orders AS o
             INNER JOIN users AS client ON client.user_id = o.client_id
             LEFT JOIN products AS product ON product.order_id = o.order_id
             GROUP BY o.order_id, client.email, o.route_id, o.origin_lat, o.origin_long,
                      o.dest_lat, o.dest_long, o.status, o.attempt, o.total_price,
                      o.actual_weight_kg, o.created_at, o.completed_at
             ORDER BY o.order_id'
        );
        $statement->execute();
        return $statement->fetchAll();
    }

    // ---- Import lookups ----------------------------------------------------

    public function usernameExists(string $username): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM users WHERE username = :username');
        $statement->execute(['username' => $username]);
        return $statement->fetchColumn() !== false;
    }

    public function emailExists(string $email): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM users WHERE email = :email');
        $statement->execute(['email' => $email]);
        return $statement->fetchColumn() !== false;
    }

    public function findUserIdByEmailAndRole(string $email, string $role): int|false
    {
        $statement = $this->pdo->prepare(
            'SELECT user_id FROM users WHERE email = :email AND role = :role'
        );
        $statement->execute(['email' => $email, 'role' => $role]);
        $userId = $statement->fetchColumn();
        return $userId === false ? false : (int) $userId;
    }

    public function findVehicleType(string $typeName): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT type_id, type_name, max_weight_kg, max_vol_m3 FROM vehicle_types WHERE type_name = :type_name'
        );
        $statement->execute(['type_name' => $typeName]);
        return $statement->fetch();
    }

    public function licensePlateExists(string $licensePlate): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM vehicles WHERE license_plate = :license_plate');
        $statement->execute(['license_plate' => $licensePlate]);
        return $statement->fetchColumn() !== false;
    }

    // ---- Import inserts ----------------------------------------------------

    public function insertUser(array $user): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users (username, password_hash, email, name, phone, role, approved_status, review_comment)
             VALUES (:username, :password_hash, :email, :name, :phone, :role, :approved_status, :review_comment)'
        );
        $statement->execute([
            'username' => $user['username'],
            'password_hash' => $user['password_hash'],
            'email' => $user['email'],
            'name' => $user['name'],
            'phone' => $user['phone'],
            'role' => $user['role'],
            'approved_status' => $user['approved_status'],
            'review_comment' => 'Imported from CSV by an administrator.',
        ]);
    }

    public function insertVehicle(array $vehicle): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO vehicles
                (courier_id, type_id, license_plate, model, max_weight_kg, max_vol_m3,
                 insurance_expiry_date, inspection_expiry_date, approval_status)
             VALUES
                (:courier_id, :type_id, :license_plate, :model, :max_weight_kg, :max_vol_m3,
                 :insurance_expiry_date, :inspection_expiry_date, :approval_status)'
        );
        $statement->execute([
            'courier_id' => $vehicle['courier_id'],
            'type_id' => $vehicle['type_id'],
            'license_plate' => $vehicle['license_plate'],
            'model' => $vehicle['model'],
            'max_weight_kg' => $vehicle['max_weight_kg'],
            'max_vol_m3' => $vehicle['max_vol_m3'],
            'insurance_expiry_date' => $vehicle['insurance_expiry_date'],
            'inspection_expiry_date' => $vehicle['inspection_expiry_date'],
            'approval_status' => 'pending',
        ]);
    }

    // An imported order is pending and unpaid; its single product is inserted with it.
    public function insertOrderWithProduct(array $order): void
    {
        $orderStatement = $this->pdo->prepare(
            'INSERT INTO orders
                (client_id, route_id, origin_lat, origin_long, dest_lat, dest_long, status, attempt, total_price)
             VALUES
                (:client_id, NULL, :origin_lat, :origin_long, :dest_lat, :dest_long, :status, 0, :total_price)'
        );
        $orderStatement->execute([
            'client_id' => $order['client_id'],
            'origin_lat' => $order['origin_lat'],
            'origin_long' => $order['origin_long'],
            'dest_lat' => $order['dest_lat'],
            'dest_long' => $order['dest_long'],
            'status' => 'pending',
            'total_price' => $order['total_price'],
        ]);
        $orderId = (int) $this->pdo->lastInsertId();

        $productStatement = $this->pdo->prepare(
            'INSERT INTO products (order_id, description, category, weight_kg, volume_m3)
             VALUES (:order_id, :description, :category, :weight_kg, :volume_m3)'
        );
        $productStatement->execute([
            'order_id' => $orderId,
            'description' => $order['description'],
            'category' => $order['category'],
            'weight_kg' => $order['weight_kg'],
            'volume_m3' => $order['volume_m3'],
        ]);
    }
}
