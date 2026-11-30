<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;
use Movio\DAL\CourierVehicleRepository;
use RuntimeException;

final class CourierVehicleService
{
    private CourierVehicleRepository $repository;

    public function __construct(CourierVehicleRepository $repository)
    {
        $this->repository = $repository;
    }

    public function getVehicleData(int $courierId): array
    {
        return [
            'vehicles' => $this->repository->getVehiclesByCourier($courierId),
            'vehicle_types' => $this->repository->getTypes(),
        ];
    }

    public function registerVehicle(int $courierId, array $request): array
    {
        $licensePlate = strtoupper(trim((string) ($request['license_plate'] ?? '')));
        $model = trim((string) ($request['model'] ?? ''));
        $typeId = filter_var($request['type_id'] ?? null, FILTER_VALIDATE_INT);

        if (!preg_match('/^(?:[A-Z]{2}-[0-9]{2}-[A-Z]{2}|[0-9]{2}-[A-Z]{2}-[0-9]{2}|[0-9]{2}-[0-9]{2}-[A-Z]{2}|[A-Z]{2}-[0-9]{2}-[0-9]{2})$/D', $licensePlate)) {
            throw new InvalidArgumentException('license_plate must use a valid Portuguese format.');
        }
        if ($model === '' || strlen($model) > 100) {
            throw new InvalidArgumentException('model must contain between 1 and 100 characters.');
        }
        if ($typeId === false || $typeId === null || $typeId < 1) {
            throw new InvalidArgumentException('type_id must be a positive integer.');
        }

        $type = $this->repository->getTypeById((int) $typeId);
        if ($type === false) {
            throw new InvalidArgumentException('The selected vehicle type does not exist.');
        }
        if ($this->repository->licensePlateExists($licensePlate)) {
            throw new InvalidArgumentException('A vehicle with this license plate already exists.');
        }

        $insuranceExpiry = $this->validateExpiryDate($request['insurance_expiry_date'] ?? null, 'insurance_expiry_date');
        $inspectionExpiry = $this->validateExpiryDate($request['inspection_expiry_date'] ?? null, 'inspection_expiry_date');

        $vehicleId = $this->repository->insertVehicle(
            $courierId,
            (int) $typeId,
            $licensePlate,
            $model,
            (float) $type['max_weight_kg'],
            (float) $type['max_vol_m3'],
            $insuranceExpiry,
            $inspectionExpiry
        );
        if ($vehicleId < 1) {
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
        ];
    }

    public function getApprovedVehicles(int $courierId): array
    {
        return $this->repository->getApprovedVehicles($courierId);
    }

    public function getApprovedVehicle(int $courierId, int $vehicleId): array|false
    {
        return $this->repository->getApprovedVehicle($courierId, $vehicleId);
    }

    private function validateExpiryDate(mixed $value, string $fieldName): ?string
    {
        if ($value === null || $value === '') {
            throw new InvalidArgumentException($fieldName . ' is required.');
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
}
