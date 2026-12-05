<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Admin management of Staff access after the application was decided.
final class StaffAccessRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Approved and rejected Staff accounts (pending applications are handled on the same page above).
    public function listDecidedStaff(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT user_id, name, username, email, approved_status, review_comment, created_at
             FROM users
             WHERE role = :role
               AND approved_status IN (:approved_status, :rejected_status)
             ORDER BY name, user_id'
        );
        $statement->execute([
            'role' => 'staff',
            'approved_status' => 'approved',
            'rejected_status' => 'rejected',
        ]);
        return $statement->fetchAll();
    }

    public function lockStaff(int $userId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT user_id, approved_status
             FROM users
             WHERE user_id = :user_id
               AND role = :role
             FOR UPDATE'
        );
        $statement->execute([
            'user_id' => $userId,
            'role' => 'staff',
        ]);
        return $statement->fetch();
    }

    // Change the access state only if it is still the expected one.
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
            'role' => 'staff',
            'old_status' => $from,
        ]);
        return $statement->rowCount() === 1;
    }
}
