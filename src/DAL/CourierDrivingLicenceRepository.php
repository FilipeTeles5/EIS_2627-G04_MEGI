<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Persists courier licences and categories while enforcing update locks.
final class CourierDrivingLicenceRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Lock the row only when the account is an approved courier.
    public function lockApprovedCourier(int $courierId): bool
    {
        $sql = 'SELECT user_id
                FROM users
                WHERE user_id = :courier_id
                  AND role = :role
                  AND approved_status = :approved_status';
        if ($this->isMySql()) {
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

    // Check whether an active route currently prevents licence changes.
    public function hasActiveRoute(int $courierId): bool
    {
        $sql = 'SELECT route_id
                FROM routes
                WHERE courier_id = :courier_id AND status = :status
                ORDER BY route_id
                LIMIT 1';
        if ($this->isMySql()) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'courier_id' => $courierId,
            'status' => 'active',
        ]);
        return $statement->fetchColumn() !== false;
    }

    // Load licence details and ordered categories, optionally locking the licence row.
    public function getLicence(int $courierId, bool $forUpdate = false): array|false
    {
        $sql = 'SELECT licence.licence_id, licence.licence_number,
                       licence.expiry_date, licence.approval_status
                FROM driving_licences AS licence
                INNER JOIN users AS courier
                    ON courier.user_id = licence.courier_id AND courier.role = :role
                WHERE licence.courier_id = :courier_id';
        if ($forUpdate && $this->isMySql()) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'role' => 'courier',
            'courier_id' => $courierId,
        ]);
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
        $licence['categories'] = $categoryStatement->fetchAll(PDO::FETCH_COLUMN);
        return $licence;
    }

    // Insert a pending licence and its category rows.
    public function insertLicence(int $courierId, array $licence): int
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO driving_licences
                (courier_id, licence_number, expiry_date, approval_status)
             VALUES
                (:courier_id, :licence_number, :expiry_date, 'pending')"
        );
        $statement->execute([
            'courier_id' => $courierId,
            'licence_number' => $licence['number'],
            'expiry_date' => $licence['expiry_date'],
        ]);
        $licenceId = (int) $this->pdo->lastInsertId();
        $this->replaceCategories($licenceId, $licence['categories']);
        return $licenceId;
    }

    // Replace the courier’s licence fields, reset review to pending, and replace categories.
    public function updateLicence(int $courierId, int $licenceId, array $licence): void
    {
        $statement = $this->pdo->prepare(
            "UPDATE driving_licences
             SET licence_number = :licence_number,
                 expiry_date = :expiry_date,
                 approval_status = 'pending',
                 updated_at = CURRENT_TIMESTAMP
             WHERE licence_id = :licence_id AND courier_id = :courier_id"
        );
        $statement->execute([
            'licence_number' => $licence['number'],
            'expiry_date' => $licence['expiry_date'],
            'licence_id' => $licenceId,
            'courier_id' => $courierId,
        ]);

        $deleteCategories = $this->pdo->prepare(
            'DELETE FROM driving_licence_categories
             WHERE licence_id = :licence_id
               AND EXISTS (
                   SELECT 1 FROM driving_licences
                   WHERE licence_id = :licence_id_check AND courier_id = :courier_id
               )'
        );
        $deleteCategories->execute([
            'licence_id' => $licenceId,
            'licence_id_check' => $licenceId,
            'courier_id' => $courierId,
        ]);
        $this->replaceCategories($licenceId, $licence['categories']);
    }

    // Insert the supplied categories for the licence after old rows are removed.
    private function replaceCategories(int $licenceId, array $categories): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO driving_licence_categories (licence_id, category)
             VALUES (:licence_id, :category)'
        );
        foreach ($categories as $category) {
            $statement->execute([
                'licence_id' => $licenceId,
                'category' => $category,
            ]);
        }
    }

    private function isMySql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }
}
