<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;
use Movio\DAL\AuthRepository;
use RuntimeException;

// Coordinates account authentication, registration, and active-session checks.
final class AuthService
{
    private AuthRepository $repository;

    public function __construct(AuthRepository $repository)
    {
        $this->repository = $repository;
    }

    // Verify the supplied password and return account details without the stored hash.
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

    // Reload the account and reject sessions whose role or staff/courier approval is no longer valid.
    public function findActiveSession(int $userId, string $sessionRole): array|false
    {
        $account = $this->repository->findById($userId);
        if ($account === false) {
            return false;
        }

        $role = strtolower((string) $account['role']);
        if ($role !== strtolower($sessionRole)) {
            return false;
        }
        if (
            in_array($role, ['courier', 'staff'], true) &&
            $account['approved_status'] !== 'approved'
        ) {
            return false;
        }

        return [
            'user_id' => (int) $account['user_id'],
            'role' => $role,
        ];
    }

    // Validate optional courier licence data, assign the role-specific review state, and persist the account.
    public function register(
        array $account,
        string $password,
        ?string $hasDrivingLicence = null,
        ?array $drivingLicence = null
    ): array
    {
        $role = $account['role'] ?? null;
        if (!is_string($role)) {
            throw new InvalidArgumentException('Choose a supported account type.');
        }

        $licence = null;
        if ($role === 'courier') {
            if (!in_array($hasDrivingLicence, ['yes', 'no'], true)) {
                throw new InvalidArgumentException('Select whether you have a driving licence.');
            }
            if ($hasDrivingLicence === 'yes') {
                $licence = DrivingLicenceDataValidator::validate($drivingLicence ?? []);
            }
        } elseif (
            $hasDrivingLicence !== null ||
            $drivingLicence !== null
        ) {
            throw new InvalidArgumentException('Driving licence details are only accepted for Courier accounts.');
        }

        switch ($role) {
            case 'client':
                $account['approved_status'] = 'approved';
                $account['review_comment'] = null;
                break;
            case 'courier':
                $account['approved_status'] = 'pending';
                $account['review_comment'] = 'Application awaiting Staff approval.';
                break;
            case 'staff':
                $account['approved_status'] = 'pending';
                $account['review_comment'] = 'Application awaiting Admin approval.';
                break;
            default:
                throw new InvalidArgumentException('Choose a supported account type.');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('Could not secure the account password.');
        }

        $userId = $this->repository->createAccount($account, $passwordHash, $licence);

        return [
            'user_id' => $userId,
            'username' => $account['username'],
            'name' => $account['name'],
            'email' => $account['email'],
            'role' => $account['role'],
        ];
    }

}
