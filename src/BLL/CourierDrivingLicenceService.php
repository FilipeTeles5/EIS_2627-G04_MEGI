<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\CourierDrivingLicenceRepository;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

// Applies ownership, validation, and status rules to courier driving-licence changes.
final class CourierDrivingLicenceService
{
    private PDO $pdo;
    private CourierDrivingLicenceRepository $repository;
    private DrivingLicenceVehicleEligibilityService $vehicleEligibility;

    public function __construct(
        PDO $pdo,
        CourierDrivingLicenceRepository $repository,
        DrivingLicenceVehicleEligibilityService $vehicleEligibility
    ) {
        $this->pdo = $pdo;
        $this->repository = $repository;
        $this->vehicleEligibility = $vehicleEligibility;
    }

    // Combine the courier licence, eligible vehicle types, active-route state, and review message.
    public function getOwnLicence(int $courierId): array
    {
        $this->assertCourierId($courierId);
        $storedLicence = $this->repository->getLicence($courierId);
        $eligibility = $this->vehicleEligibility->getCourierEligibility($courierId);
        $routeActive = $this->repository->hasActiveRoute($courierId);
        $allowedVehicleTypes = [];
        foreach ($eligibility['vehicle_types'] as $typeName => $assessment) {
            if ($assessment['eligible']) {
                $allowedVehicleTypes[] = $typeName;
            }
        }

        $licence = null;
        $message = 'No driving licence registered';
        if ($storedLicence !== false) {
            $expired = $eligibility['licence']['expired'];
            $licence = [
                'licence_number' => $storedLicence['licence_number'],
                'categories' => $storedLicence['categories'],
                'expiry_date' => $storedLicence['expiry_date'],
                'approval_status' => $storedLicence['approval_status'],
                'expired' => $expired,
            ];
            $message = $this->getStatusMessage($storedLicence['approval_status'], $expired, $allowedVehicleTypes);
        }

        return [
            'licence' => $licence,
            'allowed_vehicle_types' => $allowedVehicleTypes,
            'route_active' => $routeActive,
            'message' => $message,
        ];
    }

    // Validate permitted fields, prevent edits on active routes, and save changed licence data transactionally.
    public function saveOwnLicence(int $courierId, array $request): array
    {
        $this->assertCourierId($courierId);
        if (array_diff(array_keys($request), ['licence_number', 'categories', 'expiry_date']) !== []) {
            throw new InvalidArgumentException('Only licence number, categories and expiry date can be changed.');
        }
        $licence = DrivingLicenceDataValidator::validate([
            'number' => $request['licence_number'] ?? null,
            'categories' => $request['categories'] ?? null,
            'expiry_date' => $request['expiry_date'] ?? null,
        ]);

        if (!$this->pdo->beginTransaction()) {
            throw new PDOException('Could not start the driving licence update transaction.');
        }

        try {
            if (!$this->repository->lockApprovedCourier($courierId)) {
                throw new DomainException('An approved Courier account is required.');
            }
            if ($this->repository->hasActiveRoute($courierId)) {
                throw new DomainException('Driving licence details cannot be changed while a route is active.');
            }

            $currentLicence = $this->repository->getLicence($courierId, true);
            $changed = $currentLicence === false ||
                !$this->matches($currentLicence, $licence);
            if ($currentLicence === false) {
                $this->repository->insertLicence($courierId, $licence);
            } elseif ($changed) {
                $this->repository->updateLicence(
                    $courierId,
                    (int) $currentLicence['licence_id'],
                    $licence
                );
            }

            if (!$this->pdo->commit()) {
                throw new PDOException('Could not commit the driving licence update.');
            }
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return [
            'changed' => $changed,
            ...$this->getOwnLicence($courierId),
        ];
    }

    // Compare licence identity, expiry, and categories independent of category order.
    private function matches(array $currentLicence, array $licence): bool
    {
        $currentCategories = $currentLicence['categories'];
        $newCategories = $licence['categories'];
        sort($currentCategories, SORT_STRING);
        sort($newCategories, SORT_STRING);

        return $currentLicence['licence_number'] === $licence['number'] &&
            $currentLicence['expiry_date'] === $licence['expiry_date'] &&
            $currentCategories === $newCategories;
    }

    // Choose the courier-facing message from expiry, review status, and vehicle eligibility.
    private function getStatusMessage(
        string $approvalStatus,
        bool $expired,
        array $allowedVehicleTypes
    ): ?string {
        if ($expired) {
            return 'This driving licence has expired. Update the expiry date and resubmit it for Staff approval.';
        }
        if ($approvalStatus === 'pending') {
            return 'Your driving licence is awaiting Staff approval. Motorized vehicles remain unavailable until approval.';
        }
        if ($approvalStatus === 'rejected') {
            return 'Your driving licence was rejected. Correct its details and resubmit it for Staff approval.';
        }
        if ($allowedVehicleTypes === ['Bike']) {
            return 'Your approved licence categories do not authorize a motorized vehicle type in Movio.';
        }
        return null;
    }

    private function assertCourierId(int $courierId): void
    {
        if ($courierId < 1) {
            throw new InvalidArgumentException('A valid Courier account is required.');
        }
    }
}
