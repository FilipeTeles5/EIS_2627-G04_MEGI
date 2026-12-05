<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\StaffAccessRepository;
use OutOfBoundsException;

// Revoke or restore a Staff account at any time. The account is deactivated, never deleted:
// vehicle_audit and other history tables reference the Staff user with ON DELETE RESTRICT,
// so keeping the row preserves who approved what.
final class StaffAccessService
{
    private const ACTIONS = [
        'revoke' => ['from' => 'approved', 'to' => 'rejected', 'comment' => 'Access revoked by an administrator.'],
        'restore' => ['from' => 'rejected', 'to' => 'approved', 'comment' => 'Access restored by an administrator.'],
    ];

    private StaffAccessRepository $repository;

    public function __construct(StaffAccessRepository $repository)
    {
        $this->repository = $repository;
    }

    public function getStaffAccounts(): array
    {
        return ['staff' => $this->repository->listDecidedStaff()];
    }

    // Must run inside a transaction started by the caller.
    public function changeAccess(int $userId, string $action): array
    {
        if (!isset(self::ACTIONS[$action])) {
            throw new InvalidArgumentException('action must be revoke or restore.');
        }
        $rule = self::ACTIONS[$action];

        $staff = $this->repository->lockStaff($userId);
        if ($staff === false) {
            throw new OutOfBoundsException('Staff account not found.');
        }
        if ($staff['approved_status'] !== $rule['from']) {
            throw new DomainException($action === 'revoke'
                ? 'Only Staff with active access can be revoked.'
                : 'Only Staff without access can be restored.');
        }
        if (!$this->repository->setAccess($userId, $rule['from'], $rule['to'], $rule['comment'])) {
            throw new DomainException('The account changed while it was being updated. Refresh and try again.');
        }

        return ['user_id' => $userId, 'approved_status' => $rule['to']];
    }
}
