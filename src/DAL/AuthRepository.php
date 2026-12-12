<?php
declare(strict_types=1);

namespace Movio\DAL;

use InvalidArgumentException;
use PDO;
use Throwable;

// Reads account records and creates newly registered accounts.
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

    // Persist the account and optional courier licence data together, rolling back partial registration on failure.
    public function createAccount(
        array $account,
        string $passwordHash,
        ?array $drivingLicence = null
    ): int
    {
        if ($drivingLicence !== null && ($account['role'] ?? null) !== 'courier') {
            throw new InvalidArgumentException('Driving licence details are only accepted for Courier accounts.');
        }

        if (!$this->pdo->beginTransaction()) {
            throw new \PDOException('Could not start the account registration transaction.');
        }
        try {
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
            $userId = (int) $this->pdo->lastInsertId();

            if ($drivingLicence !== null) {
                $roleStatement = $this->pdo->prepare(
                    'SELECT role FROM users WHERE user_id = :user_id'
                );
                $roleStatement->execute(['user_id' => $userId]);
                if ($roleStatement->fetchColumn() !== 'courier') {
                    throw new InvalidArgumentException('Driving licence details are only accepted for Courier accounts.');
                }

                $licenceStatement = $this->pdo->prepare(
                    "INSERT INTO driving_licences
                        (courier_id, licence_number, expiry_date, approval_status)
                     VALUES
                        (:courier_id, :licence_number, :expiry_date, 'pending')"
                );
                $licenceStatement->execute([
                    'courier_id' => $userId,
                    'licence_number' => $drivingLicence['number'],
                    'expiry_date' => $drivingLicence['expiry_date'],
                ]);
                $licenceId = (int) $this->pdo->lastInsertId();

                $categoryStatement = $this->pdo->prepare(
                    'INSERT INTO driving_licence_categories (licence_id, category)
                     VALUES (:licence_id, :category)'
                );
                foreach ($drivingLicence['categories'] as $category) {
                    $categoryStatement->execute([
                        'licence_id' => $licenceId,
                        'category' => $category,
                    ]);
                }
            }

            if (!$this->pdo->commit()) {
                throw new \PDOException('Could not commit the account registration transaction.');
            }
            return $userId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
