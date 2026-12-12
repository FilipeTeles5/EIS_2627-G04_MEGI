<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\DrivingLicenceVehicleEligibilityRepository;

// Determines which vehicle types a courier's current licence permits.
final class DrivingLicenceVehicleEligibilityService
{
    private const REQUIRED_CATEGORY_BY_TYPE = [
        'Moto' => 'A',
        'Van' => 'B',
        'Truck' => 'C',
    ];

    private DrivingLicenceVehicleEligibilityRepository $repository;

    public function __construct(DrivingLicenceVehicleEligibilityRepository $repository)
    {
        $this->repository = $repository;
    }

    // Load the licence once, assess each vehicle type, and explain any motorized-vehicle restriction.
    public function getCourierEligibility(int $courierId, bool $forUpdate = false): array
    {
        if ($courierId < 1) {
            throw new InvalidArgumentException('Courier ID must be a positive integer.');
        }

        $licenceRow = $this->repository->getCourierLicence($courierId, $forUpdate);
        $licence = [
            'has_licence' => $licenceRow !== false,
            'approval_status' => $licenceRow === false ? null : $licenceRow['approval_status'],
            'expiry_date' => $licenceRow === false ? null : $licenceRow['expiry_date'],
            'expired' => $licenceRow === false ? false : $this->isExpired($licenceRow['expiry_date']),
            'categories' => $licenceRow === false ? [] : $licenceRow['categories'],
        ];
        $vehicleTypes = [];
        foreach (['Bike', 'Moto', 'Van', 'Truck'] as $typeName) {
            $vehicleTypes[$typeName] = $this->assessType($licence, $typeName);
        }

        $motorizedRestricted = false;
        foreach (self::REQUIRED_CATEGORY_BY_TYPE as $typeName => $_category) {
            if (!$vehicleTypes[$typeName]['eligible']) {
                $motorizedRestricted = true;
                break;
            }
        }

        $restrictionMessage = null;
        if ($motorizedRestricted) {
            if (!$licence['has_licence']) {
                $restrictionMessage = 'No driving licence is registered. Only bikes can be registered and used.';
            } elseif ($licence['expired']) {
                $restrictionMessage = 'The driving licence has expired. Only bikes can be registered and used.';
            } elseif ($licence['approval_status'] !== 'approved') {
                $restrictionMessage = 'The driving licence is not approved. Only bikes can be registered and used.';
            } else {
                $restrictionMessage =
                    'Only motorized vehicle types compatible with your approved licence categories are available.';
            }
        }

        return [
            'licence' => $licence,
            'vehicle_types' => $vehicleTypes,
            'restriction_message' => $restrictionMessage,
        ];
    }

    // Check the type’s required category against licence presence, approval, and expiry.
    public function assessType(array $licence, string $typeName): array
    {
        if ($typeName === 'Bike') {
            return ['eligible' => true, 'required_category' => null, 'reason' => null];
        }

        $requiredCategory = self::REQUIRED_CATEGORY_BY_TYPE[$typeName] ?? null;
        if ($requiredCategory === null) {
            return [
                'eligible' => false,
                'required_category' => null,
                'reason' => 'This vehicle type has no configured licence requirement.',
            ];
        }
        if (empty($licence['has_licence'])) {
            return [
                'eligible' => false,
                'required_category' => $requiredCategory,
                'reason' => 'A registered, approved and valid driving licence is required.',
            ];
        }
        if (!empty($licence['expired'])) {
            return [
                'eligible' => false,
                'required_category' => $requiredCategory,
                'reason' => 'The driving licence has expired.',
            ];
        }
        if (($licence['approval_status'] ?? null) !== 'approved') {
            return [
                'eligible' => false,
                'required_category' => $requiredCategory,
                'reason' => 'The driving licence must be approved by Staff.',
            ];
        }
        if (!in_array($requiredCategory, $licence['categories'] ?? [], true)) {
            return [
                'eligible' => false,
                'required_category' => $requiredCategory,
                'reason' => 'Driving licence category ' . $requiredCategory . ' is required.',
            ];
        }

        return [
            'eligible' => true,
            'required_category' => $requiredCategory,
            'reason' => null,
        ];
    }

    // Raise a domain error when the courier’s current licence does not permit the requested type.
    public function requireEligibleType(int $courierId, string $typeName): void
    {
        $eligibility = $this->getCourierEligibility($courierId, true);
        $assessment = $this->assessType($eligibility['licence'], $typeName);
        if (!$assessment['eligible']) {
            throw new DomainException($assessment['reason']);
        }
    }

    // Validate the stored calendar date before comparing it with today.
    private function isExpired(mixed $expiryDate): bool
    {
        if (
            !is_string($expiryDate) ||
            !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $expiryDate)
        ) {
            throw new DomainException('The stored driving licence expiry date is invalid.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $expiryDate);
        $errors = \DateTimeImmutable::getLastErrors();
        if (
            !$date ||
            ($errors !== false &&
                ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) ||
            $date->format('Y-m-d') !== $expiryDate
        ) {
            throw new DomainException('The stored driving licence expiry date is invalid.');
        }

        return $expiryDate < (new \DateTimeImmutable('today'))->format('Y-m-d');
    }
}
