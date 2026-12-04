<?php
declare(strict_types=1);

namespace Movio\BLL;

use Movio\DAL\AuthRepository;
use RuntimeException;

final class AuthService
{
    private AuthRepository $repository;

    public function __construct(AuthRepository $repository)
    {
        $this->repository = $repository;
    }

    public function authenticate(string $email, string $password): array|false
    {
        $account = $this->repository->findByEmail($email);
        if ($account === false || !password_verify($password, $account['password_hash'])) {
            return false;
        }

        return [
            'user_id' => (int) $account['user_id'],
            'username' => $account['username'],
            'email' => $account['email'],
            'name' => $account['name'],
            'role' => $account['role'],
            'approved_status' => $account['approved_status'],
        ];
    }

    public function register(array $account, string $password): array
    {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('Could not secure the account password.');
        }

        $userId = $this->repository->createAccount($account, $passwordHash);
        return [
            'user_id' => $userId,
            'username' => $account['username'],
            'name' => $account['name'],
            'email' => $account['email'],
            'role' => $account['role'],
        ];
    }
}
