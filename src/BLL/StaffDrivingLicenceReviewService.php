<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\StaffDrivingLicenceReviewRepository;
use OutOfBoundsException;

// Loads courier licence reviews and applies staff decisions.
final class StaffDrivingLicenceReviewService
{
    private StaffDrivingLicenceReviewRepository $repository;

    public function __construct(StaffDrivingLicenceReviewRepository $repository)
    {
        $this->repository = $repository;
    }

    // Normalize licence categories and expose missing, approval, and expiry details for staff.
    public function getCourierReviews(): array
    {
        $couriers = $this->repository->getCourierReviews();
        foreach ($couriers as &$courier) {
            $hasLicence = $courier['licence_id'] !== null;
            $categoryList = $courier['category_list'] ?? null;
            $categories = is_string($categoryList) && $categoryList !== ''
                ? explode(',', $categoryList)
                : [];
            sort($categories, SORT_STRING);

            $courier['has_driving_licence'] = $hasLicence;
            $courier['licence_number'] = $hasLicence ? $courier['licence_number'] : null;
            $courier['categories'] = $categories;
            $courier['expiry_date'] = $hasLicence ? $courier['expiry_date'] : null;
            $courier['licence_approval_status'] = $hasLicence
                ? $courier['licence_approval_status']
                : null;
            $courier['licence_expired'] = $hasLicence
                ? $this->isExpired($courier['expiry_date'])
                : false;

            unset($courier['licence_id'], $courier['category_list']);
        }
        unset($courier);

        return ['couriers' => $couriers];
    }

    // Apply an allowed staff decision only to a pending, nonexpired courier licence.
    public function decide(int $courierId, mixed $decision): array
    {
        if ($courierId < 1) {
            throw new InvalidArgumentException('A valid Courier user ID is required.');
        }
        if (!is_string($decision) || !in_array($decision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Decision must be approved or rejected.');
        }

        $licence = $this->repository->getLicenceForDecision($courierId);
        if ($licence === false) {
            throw new OutOfBoundsException('No driving licence is registered for this Courier.');
        }
        if ($licence['approval_status'] !== 'pending') {
            throw new DomainException('Only a pending driving licence can be reviewed.');
        }
        if ($decision === 'approved' && $this->isExpired($licence['expiry_date'])) {
            throw new DomainException('An expired driving licence cannot be approved.');
        }
        if (!$this->repository->applyDecision((int) $licence['licence_id'], $decision)) {
            throw new DomainException('The driving licence changed before the decision could be saved.');
        }

        return [
            'user_id' => $courierId,
            'approval_status' => $decision,
        ];
    }

    // Validate the stored expiry date before checking whether it has passed.
    private function isExpired(mixed $expiryDate): bool
    {
        if (
            !is_string($expiryDate) ||
            !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $expiryDate)
        ) {
            throw new DomainException('The stored driving licence expiry date is invalid.');
        }
        $expiry = \DateTimeImmutable::createFromFormat('!Y-m-d', $expiryDate);
        $dateErrors = \DateTimeImmutable::getLastErrors();
        if (
            !$expiry ||
            ($dateErrors !== false &&
                ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) ||
            $expiry->format('Y-m-d') !== $expiryDate
        ) {
            throw new DomainException('The stored driving licence expiry date is invalid.');
        }

        return $expiryDate < (new \DateTimeImmutable('today'))->format('Y-m-d');
    }
}
