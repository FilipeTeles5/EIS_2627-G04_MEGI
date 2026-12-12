<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Loads licence review data and persists staff decisions.
final class StaffDrivingLicenceReviewRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // List courier accounts with any licence and aggregated category details for review.
    public function getCourierReviews(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT courier.user_id, courier.name, courier.email,
                    courier.approved_status AS account_approval_status, courier.created_at,
                    licence.licence_id, licence.licence_number, licence.expiry_date,
                    licence.approval_status AS licence_approval_status,
                    GROUP_CONCAT(category.category) AS category_list
             FROM users AS courier
             LEFT JOIN driving_licences AS licence ON licence.courier_id = courier.user_id
             LEFT JOIN driving_licence_categories AS category ON category.licence_id = licence.licence_id
             WHERE courier.role = :role
             GROUP BY courier.user_id, courier.name, courier.email, courier.approved_status,
                      courier.created_at, licence.licence_id, licence.licence_number,
                      licence.expiry_date, licence.approval_status
             ORDER BY courier.created_at DESC, courier.user_id DESC'
        );
        $statement->execute(['role' => 'courier']);
        return $statement->fetchAll();
    }

    // Lock and load the registered courier licence that is awaiting a decision.
    public function getLicenceForDecision(int $courierId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT licence.licence_id, licence.expiry_date, licence.approval_status
             FROM driving_licences AS licence
             INNER JOIN users AS courier ON courier.user_id = licence.courier_id
             WHERE courier.user_id = :courier_id AND courier.role = :role'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'role' => 'courier',
        ]);
        return $statement->fetch();
    }

    // Save a licence decision only while the licence remains pending.
    public function applyDecision(int $licenceId, string $decision): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE driving_licences
             SET approval_status = :decision
             WHERE licence_id = :licence_id AND approval_status = :pending_status'
        );
        $statement->execute([
            'decision' => $decision,
            'licence_id' => $licenceId,
            'pending_status' => 'pending',
        ]);
        return $statement->rowCount() === 1;
    }
}
