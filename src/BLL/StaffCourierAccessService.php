<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\StaffCourierAccessRepository;
use OutOfBoundsException;

// Provides staff-scoped courier account details and access changes.
final class StaffCourierAccessService
{
    private const TRANSITIONS = [
        'pending' => ['approved', 'rejected'],
        'approved' => ['rejected'],
        'rejected' => ['pending'],
    ];

    private StaffCourierAccessRepository $repository;

    public function __construct(StaffCourierAccessRepository $repository)
    {
        $this->repository = $repository;
    }

    public function getCourierAccounts(): array
    {
        return ['couriers' => $this->repository->listCourierAccounts()];
    }

    // Collect a courier’s account, licence, and vehicle details for staff review.
    public function getCourierDetails(int $userId): array
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('A valid Courier user ID is required.');
        }

        $courier = $this->repository->findCourierDetails($userId);
        if ($courier === false) {
            throw new OutOfBoundsException('Courier account was not found.');
        }

        $licence = $this->repository->findDrivingLicenceDetails($userId);
        return [
            'courier' => $courier,
            'driving_licence' => $licence === false ? null : $licence,
            'vehicles' => $this->repository->listCourierVehicles($userId),
        ];
    }

    // Validate the requested access transition and prevent suspension during an active route.
    public function changeAccess(int $userId, mixed $decision, mixed $comment): array
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('A valid Courier user ID is required.');
        }
        if (!is_string($decision) || !in_array(
            $decision,
            ['pending', 'approved', 'rejected'],
            true
        )) {
            throw new InvalidArgumentException('Decision must be pending, approved or rejected.');
        }
        if (!is_string($comment)) {
            throw new InvalidArgumentException('Review comment must be text.');
        }
        $comment = trim($comment);
        if ($decision === 'rejected') {
            if (preg_match('/^.{10,2000}$/us', $comment) !== 1) {
                throw new InvalidArgumentException('A rejection reason of 10 to 2000 characters is required.');
            }
        } elseif ($comment === '') {
            $comment = $decision === 'pending'
                ? 'Courier account returned for Staff review.'
                : 'Courier application approved by Staff.';
        } elseif (strlen($comment) > 2000) {
            throw new InvalidArgumentException('Review comment must not exceed 2000 bytes.');
        }

        $courier = $this->repository->lockCourier($userId);
        if ($courier === false) {
            throw new OutOfBoundsException('Courier account was not found.');
        }
        $currentStatus = $courier['approved_status'];
        if (!in_array($decision, self::TRANSITIONS[$currentStatus] ?? [], true)) {
            throw new DomainException('This Courier account cannot make that status transition.');
        }
        if ($currentStatus === 'approved' && $decision === 'rejected' &&
            $this->repository->hasActiveRoute($userId)) {
            throw new DomainException('Courier access cannot be suspended while a route is active.');
        }
        if (!$this->repository->setAccess($userId, $currentStatus, $decision, $comment)) {
            throw new DomainException('The Courier account changed while it was being updated. Refresh and try again.');
        }

        return ['user_id' => $userId, 'approved_status' => $decision];
    }
}
