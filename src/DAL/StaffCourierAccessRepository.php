<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

final class StaffCourierAccessRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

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
