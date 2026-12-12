<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;
use Movio\DAL\CourierVehicleRepository;
use Movio\Services\VehicleDocumentStorage;
use RuntimeException;
use Throwable;

// Validates courier vehicle details and manages their documents and approval data.
final class CourierVehicleService
{
    private CourierVehicleRepository $repository;
    private DrivingLicenceVehicleEligibilityService $drivingLicenceEligibility;
    private VehicleDocumentStorage $documentStorage;

    public function __construct(
        CourierVehicleRepository $repository,
        DrivingLicenceVehicleEligibilityService $drivingLicenceEligibility,
        ?VehicleDocumentStorage $documentStorage = null
    ) {
        $this->repository = $repository;
        $this->drivingLicenceEligibility = $drivingLicenceEligibility;
        $this->documentStorage = $documentStorage ?? new VehicleDocumentStorage();
    }

    // Add document and licence eligibility results to the courier’s vehicles and available vehicle types.
    public function getVehicleData(int $courierId): array
    {
        $vehicles = $this->repository->getVehiclesByCourier($courierId);
        $eligibility = $this->drivingLicenceEligibility->getCourierEligibility($courierId);
        foreach ($vehicles as &$vehicle) {
            if (VehicleDocumentPolicy::requiresDocuments($vehicle['type_name'])) {
                $vehicle['insurance_document_status'] = $this->documentStorage->documentStatus(
                    $vehicle['insurance_expiry_date'],
                    $vehicle['insurance_expiry_doc']
                );
                $vehicle['inspection_document_status'] = $this->documentStorage->documentStatus(
                    $vehicle['inspection_expiry_date'],
                    $vehicle['inspection_expiry_doc']
                );
                $vehicle['documents_eligible'] =
                    in_array($vehicle['insurance_document_status'], ['valid', 'expiring'], true) &&
                    in_array($vehicle['inspection_document_status'], ['valid', 'expiring'], true);
            } else {
                $vehicle['insurance_document_status'] = 'not_required';
                $vehicle['inspection_document_status'] = 'not_required';
                $vehicle['documents_eligible'] = true;
            }
            $vehicleEligibility = $this->drivingLicenceEligibility->assessType(
                $eligibility['licence'],
                $vehicle['type_name']
            );
            $vehicle['driving_licence_eligible'] = $vehicleEligibility['eligible'];
            $vehicle['driving_licence_ineligibility_reason'] = $vehicleEligibility['reason'];
        }
        unset($vehicle);

        $vehicleTypes = $this->repository->getTypes();
        foreach ($vehicleTypes as &$vehicleType) {
            $vehicleEligibility = $this->drivingLicenceEligibility->assessType(
                $eligibility['licence'],
                $vehicleType['type_name']
            );
            $vehicleType['eligible'] = $vehicleEligibility['eligible'];
            $vehicleType['eligibility_reason'] = $vehicleEligibility['reason'];
        }
        unset($vehicleType);

        return [
            'vehicles' => $vehicles,
            'vehicle_types' => $vehicleTypes,
            'licence_eligibility' => $eligibility['licence'],
            'eligibility_notice' => $eligibility['restriction_message'],
        ];
    }

    // Validate vehicle details and uploads, persist the vehicle, and remove files if registration fails.
    public function registerVehicle(int $courierId, array $request, array $uploads): array
    {
        $model = trim((string) ($request['model'] ?? ''));
        $typeId = filter_var($request['type_id'] ?? null, FILTER_VALIDATE_INT);

        if ($typeId === false || $typeId === null || $typeId < 1) {
            throw new InvalidArgumentException('type_id must be a positive integer.');
        }

        $type = $this->repository->getTypeById((int) $typeId);
        if ($type === false) {
            throw new InvalidArgumentException('The selected vehicle type does not exist.');
        }
        $licensePlate = $this->validateLicensePlate(
            $request['license_plate'] ?? null,
            $type['type_name']
        );
        if ($model === '' || strlen($model) > 100) {
            throw new InvalidArgumentException('model must contain between 1 and 100 characters.');
        }
        $requiresDocuments = VehicleDocumentPolicy::requiresDocuments($type['type_name']);
        $this->drivingLicenceEligibility->requireEligibleType($courierId, $type['type_name']);
        if ($licensePlate !== null && $this->repository->licensePlateExists($licensePlate)) {
            throw new InvalidArgumentException('A vehicle with this license plate already exists.');
        }

        $insuranceExpiry = $this->validateExpiryDate(
            $request['insurance_expiry_date'] ?? null,
            'insurance_expiry_date',
            $requiresDocuments
        );
        $inspectionExpiry = $this->validateExpiryDate(
            $request['inspection_expiry_date'] ?? null,
            'inspection_expiry_date',
            $requiresDocuments
        );

        $storedDocuments = [];
        try {
            $insuranceDocument = $this->documentStorage->storeUploadedDocument(
                $uploads['insurance_document'] ?? null,
                $requiresDocuments
            );
            if ($insuranceDocument !== null) {
                $storedDocuments[] = $insuranceDocument;
            }
            $inspectionDocument = $this->documentStorage->storeUploadedDocument(
                $uploads['inspection_document'] ?? null,
                $requiresDocuments
            );
            if ($inspectionDocument !== null) {
                $storedDocuments[] = $inspectionDocument;
            }
            $vehicleId = $this->repository->insertVehicle(
                $courierId,
                (int) $typeId,
                $licensePlate,
                $model,
                (float) $type['max_weight_kg'],
                (float) $type['max_vol_m3'],
                $insuranceExpiry,
                $inspectionExpiry,
                $insuranceDocument,
                $inspectionDocument
            );
        } catch (Throwable $exception) {
            $this->cleanupDocuments($storedDocuments);
            throw $exception;
        }
        if ($vehicleId < 1) {
            $this->cleanupDocuments($storedDocuments);
            throw new RuntimeException('The vehicle could not be registered.');
        }

        return [
            'vehicle_id' => $vehicleId,
            'courier_id' => $courierId,
            'type_id' => (int) $typeId,
            'type_name' => $type['type_name'],
            'license_plate' => $licensePlate,
            'model' => $model,
            'max_weight_kg' => $type['max_weight_kg'],
            'max_vol_m3' => $type['max_vol_m3'],
            'insurance_expiry_date' => $insuranceExpiry,
            'inspection_expiry_date' => $inspectionExpiry,
            'approval_status' => 'pending',
            '_new_document_refs' => $storedDocuments,
        ];
    }

    // Validate and save vehicle changes, reset review when needed, and return document refs for cleanup.
    public function updateVehicle(
        int $courierId,
        array $request,
        array $uploads
    ): array {
        $vehicleId = filter_var($request['vehicle_id'] ?? null, FILTER_VALIDATE_INT);
        if ($vehicleId === false || $vehicleId === null || $vehicleId < 1) {
            throw new InvalidArgumentException('vehicle_id must be a positive integer.');
        }

        $vehicle = $this->repository->getVehicleForCourierForUpdate($courierId, (int) $vehicleId);
        if ($vehicle === false) {
            throw new \OutOfBoundsException('Vehicle not found.');
        }
        if ($this->repository->hasActiveRoute((int) $vehicleId)) {
            throw new \DomainException('Vehicle details cannot be updated while it is on an active route.');
        }

        $modelValue = $request['model'] ?? $vehicle['model'];
        if (!is_string($modelValue)) {
            throw new InvalidArgumentException('model must be text.');
        }
        $model = trim($modelValue);
        if ($model === '' || strlen($model) > 100) {
            throw new InvalidArgumentException('model must contain between 1 and 100 characters.');
        }

        $typeId = filter_var($request['type_id'] ?? $vehicle['type_id'], FILTER_VALIDATE_INT);
        if ($typeId === false || $typeId === null || $typeId < 1) {
            throw new InvalidArgumentException('type_id must be a positive integer.');
        }
        $type = $this->repository->getTypeById((int) $typeId);
        if ($type === false) {
            throw new InvalidArgumentException('The selected vehicle type does not exist.');
        }
        $licensePlateValue = array_key_exists('license_plate', $request)
            ? $request['license_plate']
            : $vehicle['license_plate'];
        $licensePlate = $this->validateLicensePlate($licensePlateValue, $type['type_name']);
        $requiresDocuments = VehicleDocumentPolicy::requiresDocuments($type['type_name']);
        if ((int) $typeId !== (int) $vehicle['type_id']) {
            $this->drivingLicenceEligibility->requireEligibleType($courierId, $type['type_name']);
        }
        if ($licensePlate !== null &&
            $this->repository->licensePlateExists($licensePlate, (int) $vehicleId)) {
            throw new InvalidArgumentException('A vehicle with this license plate already exists.');
        }

        $insuranceExpiry = $this->validateExpiryDate(
            $request['insurance_expiry_date'] ?? $vehicle['insurance_expiry_date'],
            'insurance_expiry_date',
            $requiresDocuments
        );
        $inspectionExpiry = $this->validateExpiryDate(
            $request['inspection_expiry_date'] ?? $vehicle['inspection_expiry_date'],
            'inspection_expiry_date',
            $requiresDocuments
        );

        $storedDocuments = [];
        try {
            $insuranceDocument = $this->documentStorage->storeUploadedDocument(
                $uploads['insurance_document'] ?? null,
                false
            );
            if ($insuranceDocument !== null) {
                $storedDocuments[] = $insuranceDocument;
            }
            $inspectionDocument = $this->documentStorage->storeUploadedDocument(
                $uploads['inspection_document'] ?? null,
                false
            );
            if ($inspectionDocument !== null) {
                $storedDocuments[] = $inspectionDocument;
            }

            // Track document changes separately from vehicle fields to identify files that may need cleanup.
            $documentsChanged = $insuranceDocument !== null ||
                $inspectionDocument !== null ||
                $insuranceExpiry !== $vehicle['insurance_expiry_date'] ||
                $inspectionExpiry !== $vehicle['inspection_expiry_date'];
            $vehicleDetailsChanged =
                $licensePlate !== $vehicle['license_plate'] ||
                $model !== $vehicle['model'] ||
                (int) $typeId !== (int) $vehicle['type_id'];
            $changed = $documentsChanged || $vehicleDetailsChanged;

            if ($changed) {
                $this->repository->updateVehicle(
                    $courierId,
                    (int) $vehicleId,
                    (int) $typeId,
                    $licensePlate,
                    $model,
                    (float) $type['max_weight_kg'],
                    (float) $type['max_vol_m3'],
                    $insuranceExpiry,
                    $inspectionExpiry,
                    $insuranceDocument,
                    $inspectionDocument,
                    $documentsChanged
                );
            }
        } catch (Throwable $exception) {
            $this->cleanupDocuments($storedDocuments);
            throw $exception;
        }

        // Collect replaced file references for cleanup after the caller completes the update.
        $oldDocuments = [];
        if ($insuranceDocument !== null && is_string($vehicle['insurance_expiry_doc']) &&
            preg_match('/\A[a-f0-9]{64}\.(?:pdf|jpg|png)\z/D', $vehicle['insurance_expiry_doc'])) {
            $oldDocuments[] = $vehicle['insurance_expiry_doc'];
        }
        if ($inspectionDocument !== null && is_string($vehicle['inspection_expiry_doc']) &&
            preg_match('/\A[a-f0-9]{64}\.(?:pdf|jpg|png)\z/D', $vehicle['inspection_expiry_doc'])) {
            $oldDocuments[] = $vehicle['inspection_expiry_doc'];
        }

        return [
            'vehicle_id' => (int) $vehicleId,
            'type_id' => (int) $typeId,
            'type_name' => $type['type_name'],
            'license_plate' => $licensePlate,
            'model' => $model,
            'max_weight_kg' => $type['max_weight_kg'],
            'max_vol_m3' => $type['max_vol_m3'],
            'insurance_expiry_date' => $insuranceExpiry,
            'inspection_expiry_date' => $inspectionExpiry,
            'approval_status' => $changed ? 'pending' : $vehicle['approval_status'],
            'changed' => $changed,
            '_new_document_refs' => $storedDocuments,
            '_old_document_refs' => $oldDocuments,
        ];
    }

    // Filter approved vehicles by valid required documents and current licence eligibility.
    public function getApprovedVehicles(int $courierId, bool $forUpdate = false): array
    {
        $eligibility = $this->drivingLicenceEligibility->getCourierEligibility($courierId, $forUpdate);
        return array_values(array_filter(
            $this->repository->getApprovedVehicles($courierId),
            fn(array $vehicle): bool => $this->hasValidDocuments($vehicle) &&
                $this->drivingLicenceEligibility->assessType(
                    $eligibility['licence'],
                    $vehicle['type_name']
                )['eligible']
        ));
    }

    // Return one approved vehicle only when its documents and licence requirements remain valid.
    public function getApprovedVehicle(int $courierId, int $vehicleId, bool $forUpdate = false): array|false
    {
        $vehicle = $this->repository->getApprovedVehicle($courierId, $vehicleId);
        if ($vehicle === false || !$this->hasValidDocuments($vehicle)) {
            return false;
        }
        $eligibility = $this->drivingLicenceEligibility->getCourierEligibility($courierId, $forUpdate);
        return $this->drivingLicenceEligibility->assessType(
            $eligibility['licence'],
            $vehicle['type_name']
        )['eligible']
            ? $vehicle
            : false;
    }

    public function documentStatus(?string $expiryDate, ?string $filename): string
    {
        return $this->documentStorage->documentStatus($expiryDate, $filename);
    }

    // Require eligible insurance and inspection records only for vehicle types that need them.
    public function hasValidDocuments(array $vehicle): bool
    {
        if (!VehicleDocumentPolicy::requiresDocuments($vehicle['type_name'])) {
            return true;
        }

        return $this->documentStorage->isDocumentEligible(
            is_string($vehicle['insurance_expiry_date'] ?? null)
                ? $vehicle['insurance_expiry_date']
                : null,
            is_string($vehicle['insurance_expiry_doc'] ?? null)
                ? $vehicle['insurance_expiry_doc']
                : null
        ) && $this->documentStorage->isDocumentEligible(
            is_string($vehicle['inspection_expiry_date'] ?? null)
                ? $vehicle['inspection_expiry_date']
                : null,
            is_string($vehicle['inspection_expiry_doc'] ?? null)
                ? $vehicle['inspection_expiry_doc']
                : null
        );
    }

    // Parse an exact calendar date and reject missing required or already expired dates.
    private function validateExpiryDate(
        mixed $value,
        string $fieldName,
        bool $required
    ): ?string
    {
        if ($value === null || $value === '') {
            if ($required) {
                throw new InvalidArgumentException($fieldName . ' is required.');
            }
            return null;
        }
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            throw new InvalidArgumentException($fieldName . ' must use the YYYY-MM-DD format.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) ||
            $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException($fieldName . ' is not a valid date.');
        }
        if ($value < (new \DateTimeImmutable('today'))->format('Y-m-d')) {
            throw new InvalidArgumentException($fieldName . ' must be today or later.');
        }
        return $value;
    }

    // Normalize and validate Portuguese plates, omitting plates for vehicle types that do not require them.
    private function validateLicensePlate(mixed $value, string $typeName): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException('license_plate must be text.');
        }
        if (!VehicleDocumentPolicy::requiresLicensePlate($typeName)) {
            return null;
        }

        $licensePlate = strtoupper(trim($value ?? ''));
        if (!preg_match('/^(?:[A-Z]{2}-[0-9]{2}-[A-Z]{2}|[0-9]{2}-[A-Z]{2}-[0-9]{2}|[0-9]{2}-[0-9]{2}-[A-Z]{2}|[A-Z]{2}-[0-9]{2}-[0-9]{2})$/D', $licensePlate)) {
            throw new InvalidArgumentException('license_plate must use a valid Portuguese format.');
        }
        return $licensePlate;
    }

    // Best-effort delete newly stored documents after a failed vehicle update.
    private function cleanupDocuments(array $filenames): void
    {
        foreach ($filenames as $filename) {
            try {
                $this->documentStorage->deleteStoredDocument($filename);
            } catch (Throwable $exception) {
                error_log($exception->getMessage());
            }
        }
    }
}
