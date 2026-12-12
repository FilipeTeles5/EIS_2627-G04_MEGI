<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Loads a courier's approved licence categories for eligibility checks.
final class DrivingLicenceVehicleEligibilityRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Load a courier licence and its categories, optionally locking the licence row for update.
    public function getCourierLicence(int $courierId, bool $forUpdate = false): array|false
    {
        $sql = 'SELECT licence_id, expiry_date, approval_status
                FROM driving_licences
                WHERE courier_id = :courier_id';
        if ($forUpdate && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['courier_id' => $courierId]);
        $licence = $statement->fetch();
        if ($licence === false) {
            return false;
        }

        $categories = $this->pdo->prepare(
            'SELECT category
             FROM driving_licence_categories
             WHERE licence_id = :licence_id
             ORDER BY category'
        );
        $categories->execute(['licence_id' => $licence['licence_id']]);
        $licence['categories'] = $categories->fetchAll(PDO::FETCH_COLUMN);
        return $licence;
    }
}
