<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Queries courier accounts and applies staff-controlled access changes.
final class StaffCourierAccessRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // List courier accounts with their current approval status for staff review.
    public function listCourierAccounts(): array
    {
        $statement = $this->pdo->query(
            'SELECT courier.user_id, courier.name, courier.email, courier.nif,
                    courier.approved_status, courier.review_comment, courier.created_at,
                    EXISTS(
                        SELECT 1
                        FROM routes AS active_route
                        WHERE active_route.courier_id = courier.user_id
                          AND active_route.status = \'active\'
                    ) AS has_active_route
             FROM users AS courier
             WHERE courier.role = \'courier\'
             ORDER BY CASE courier.approved_status
                          WHEN \'pending\' THEN 0
                          WHEN \'approved\' THEN 1
                          ELSE 2
                      END,
                      courier.created_at, courier.user_id'
        );
        return $statement->fetchAll();
    }

    // Load public account details only when the user has the courier role.
    public function findCourierDetails(int $userId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT user_id, name, username, email, phone, nif, approved_status, created_at
             FROM users
             WHERE user_id = :user_id AND role = :role'
        );
        $statement->execute([
            'user_id' => $userId,
            'role' => 'courier',
        ]);
        return $statement->fetch();
    }

    // Load a courier’s licence and joined category details for staff.
    public function findDrivingLicenceDetails(int $courierId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT licence_id, licence_number, expiry_date, approval_status
             FROM driving_licences
             WHERE courier_id = :courier_id'
        );
        $statement->execute(['courier_id' => $courierId]);
        $licence = $statement->fetch();
        if ($licence === false) {
            return false;
        }

        $categoryStatement = $this->pdo->prepare(
            'SELECT category
             FROM driving_licence_categories
             WHERE licence_id = :licence_id
             ORDER BY category'
        );
        $categoryStatement->execute(['licence_id' => $licence['licence_id']]);
        $licence['categories'] = array_column($categoryStatement->fetchAll(), 'category');
        unset($licence['licence_id']);

        return $licence;
    }

    // Load the courier’s vehicle type, plate, model, and approval status for staff review.
    public function listCourierVehicles(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicle.model, vehicle_type.type_name, vehicle.license_plate,
                    vehicle.approval_status
             FROM vehicles AS vehicle
             INNER JOIN vehicle_types AS vehicle_type ON vehicle_type.type_id = vehicle.type_id
             WHERE vehicle.courier_id = :courier_id
             ORDER BY vehicle.created_at, vehicle.vehicle_id'
        );
        $statement->execute(['courier_id' => $courierId]);
        return $statement->fetchAll();
    }

    // Lock the user row only when it identifies a courier account.
    public function lockCourier(int $userId): array|false
    {
        $sql = 'SELECT user_id, approved_status
                FROM users
                WHERE user_id = :user_id AND role = :role';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'user_id' => $userId,
            'role' => 'courier',
        ]);
        return $statement->fetch();
    }

    // Check whether the courier has a route that blocks access suspension.
    public function hasActiveRoute(int $courierId): bool
    {
        $sql = 'SELECT route_id
                FROM routes
                WHERE courier_id = :courier_id AND status = :status
                LIMIT 1';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'courier_id' => $courierId,
            'status' => 'active',
        ]);
        return $statement->fetchColumn() !== false;
    }

    // Apply an access change only if the courier still has the expected current status.
    public function setAccess(int $userId, string $from, string $to, string $comment): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE users
             SET approved_status = :new_status, review_comment = :review_comment
             WHERE user_id = :user_id
               AND role = :role
               AND approved_status = :old_status'
        );
        $statement->execute([
            'new_status' => $to,
            'review_comment' => $comment,
            'user_id' => $userId,
            'role' => 'courier',
            'old_status' => $from,
        ]);
        return $statement->rowCount() === 1;
    }
}
