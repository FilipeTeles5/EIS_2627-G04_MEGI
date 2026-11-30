<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

final class CourierVehicleRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getTypes(): array
    {
        $statement = $this->pdo->query(
            'SELECT type_id, type_name, max_weight_kg, max_vol_m3
             FROM vehicle_types
             ORDER BY type_name, type_id'
        );
        return $statement->fetchAll();
    }

    public function getTypeById(int $typeId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT type_id, type_name, max_weight_kg, max_vol_m3
             FROM vehicle_types
             WHERE type_id = :type_id'
        );
        $statement->execute(['type_id' => $typeId]);
        return $statement->fetch();
    }

    public function getVehiclesByCourier(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicles.vehicle_id, vehicles.license_plate, vehicles.model,
                    vehicles.type_id, vehicle_types.type_name,
                    vehicle_types.max_weight_kg, vehicle_types.max_vol_m3,
                    vehicles.insurance_expiry_date, vehicles.inspection_expiry_date,
                    vehicles.insurance_expiry_doc, vehicles.inspection_expiry_doc,
                    vehicles.approval_status AS approval_status
             FROM vehicles
             INNER JOIN vehicle_types ON vehicle_types.type_id = vehicles.type_id
             WHERE vehicles.courier_id = :courier_id
             ORDER BY vehicles.vehicle_id DESC'
        );
        $statement->execute(['courier_id' => $courierId]);
        return $statement->fetchAll();
    }

    public function licensePlateExists(string $licensePlate, ?int $exceptVehicleId = null): bool
    {
        $sql = 'SELECT vehicle_id FROM vehicles WHERE license_plate = :license_plate';
        $parameters = ['license_plate' => $licensePlate];
        if ($exceptVehicleId !== null) {
            $sql .= ' AND vehicle_id <> :vehicle_id';
            $parameters['vehicle_id'] = $exceptVehicleId;
        }
        $statement = $this->pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($parameters);
        return $statement->fetchColumn() !== false;
    }

    public function insertVehicle(
        int $courierId,
        int $typeId,
        string $licensePlate,
        string $model,
        float $maxWeightKg,
        float $maxVolumeM3,
        ?string $insuranceExpiryDate,
        ?string $inspectionExpiryDate
    ): int {
        $statement = $this->pdo->prepare(
            'INSERT INTO vehicles
                (courier_id, type_id, license_plate, model, max_weight_kg, max_vol_m3,
                 insurance_expiry_date, inspection_expiry_date, insurance_expiry_doc,
                 inspection_expiry_doc, approval_status)
             VALUES
                (:courier_id, :type_id, :license_plate, :model, :max_weight_kg, :max_vol_m3,
                 :insurance_expiry_date, :inspection_expiry_date, NULL, NULL, :approval_status)'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'type_id' => $typeId,
            'license_plate' => $licensePlate,
            'model' => $model,
            'max_weight_kg' => number_format($maxWeightKg, 3, '.', ''),
            'max_vol_m3' => number_format($maxVolumeM3, 3, '.', ''),
            'insurance_expiry_date' => $insuranceExpiryDate,
            'inspection_expiry_date' => $inspectionExpiryDate,
            'approval_status' => 'pending',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function getApprovedVehicle(int $courierId, int $vehicleId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicles.vehicle_id, vehicles.license_plate, vehicles.model,
                    vehicles.type_id, vehicle_types.type_name,
                    vehicle_types.max_weight_kg, vehicle_types.max_vol_m3
             FROM vehicles
             INNER JOIN vehicle_types ON vehicle_types.type_id = vehicles.type_id
             WHERE vehicles.vehicle_id = :vehicle_id
               AND vehicles.courier_id = :courier_id
               AND vehicles.approval_status = :approval_status'
        );
        $statement->execute([
            'vehicle_id' => $vehicleId,
            'courier_id' => $courierId,
            'approval_status' => 'approved',
        ]);
        return $statement->fetch();
    }

    public function getApprovedVehicles(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicles.vehicle_id, vehicles.license_plate, vehicles.model,
                    vehicles.type_id, vehicle_types.type_name,
                    vehicle_types.max_weight_kg, vehicle_types.max_vol_m3
             FROM vehicles
             INNER JOIN vehicle_types ON vehicle_types.type_id = vehicles.type_id
             WHERE vehicles.courier_id = :courier_id
               AND vehicles.approval_status = :approval_status
             ORDER BY vehicles.vehicle_id'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'approval_status' => 'approved',
        ]);
        return $statement->fetchAll();
    }
}
