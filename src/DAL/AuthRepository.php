<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

class AuthRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function findByEmail(string $email): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT user_id, username, password_hash, email, name, role, approved_status
             FROM users
             WHERE email = :email'
        );
        $statement->execute(['email' => $email]);
        return $statement->fetch();
    }

    public function findById(int $userId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT user_id, role, approved_status
             FROM users
             WHERE user_id = :user_id'
        );
        $statement->execute(['user_id' => $userId]);
        return $statement->fetch();
    }

    public function createAccount(array $account, string $passwordHash): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users
                (username, password_hash, email, name, phone, nif, role, approved_status, review_comment)
             VALUES
                (:username, :password_hash, :email, :name, :phone, :nif, :role, :approved_status, :review_comment)'
        );
        $statement->execute([
            'username' => $account['username'],
            'password_hash' => $passwordHash,
            'email' => $account['email'],
            'name' => $account['name'],
            'phone' => $account['phone'],
            'nif' => $account['nif'],
            'role' => $account['role'],
            'approved_status' => $account['approved_status'],
            'review_comment' => $account['review_comment'],
        ]);
        return (int) $this->pdo->lastInsertId();
    }
}
