<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Reads and updates courier vehicle records and their approval state.
final class CourierVehicleRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // List vehicle types with their configured capacity limits.
    public function getTypes(): array
    {
        $statement = $this->pdo->query(
            'SELECT type_id, type_name, max_weight_kg, max_vol_m3
             FROM vehicle_types
             ORDER BY type_name, type_id'
        );
        return $statement->fetchAll();
    }

    // Load the capacity and name for one vehicle type.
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

    // Load a courier’s vehicles with type, approval, and document references.
    public function getVehiclesByCourier(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicles.vehicle_id, vehicles.license_plate, vehicles.model,
                    vehicles.type_id, vehicle_types.type_name,
                    vehicle_types.max_weight_kg, vehicle_types.max_vol_m3,
                    vehicles.approval_status,
                    vehicles.insurance_expiry_date, vehicles.inspection_expiry_date,
                    vehicles.insurance_expiry_doc, vehicles.inspection_expiry_doc,
                    vehicles.approval_status AS approval_status,
                    vehicles.documents_updated_at
             FROM vehicles
             INNER JOIN vehicle_types ON vehicle_types.type_id = vehicles.type_id
             WHERE vehicles.courier_id = :courier_id
             ORDER BY vehicles.vehicle_id DESC'
        );
        $statement->execute(['courier_id' => $courierId]);
        return $statement->fetchAll();
    }

    // Check plate uniqueness, optionally excluding the vehicle being edited.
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

    // Create a vehicle application with the supplied type limits and document references.
    public function insertVehicle(
        int $courierId,
        int $typeId,
        ?string $licensePlate,
        string $model,
        float $maxWeightKg,
        float $maxVolumeM3,
        ?string $insuranceExpiryDate,
        ?string $inspectionExpiryDate,
        ?string $insuranceDocument,
        ?string $inspectionDocument
    ): int {
        $statement = $this->pdo->prepare(
            'INSERT INTO vehicles
                (courier_id, type_id, license_plate, model, max_weight_kg, max_vol_m3,
                 insurance_expiry_date, inspection_expiry_date, insurance_expiry_doc,
                 inspection_expiry_doc, approval_status, documents_updated_at)
             VALUES
                (:courier_id, :type_id, :license_plate, :model, :max_weight_kg, :max_vol_m3,
                 :insurance_expiry_date, :inspection_expiry_date, :insurance_expiry_doc,
                 :inspection_expiry_doc, :approval_status, CURRENT_TIMESTAMP)'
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
            'insurance_expiry_doc' => $insuranceDocument,
            'inspection_expiry_doc' => $inspectionDocument,
            'approval_status' => 'pending',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    // Lock one vehicle only when it belongs to this courier.
    public function getVehicleForCourierForUpdate(int $courierId, int $vehicleId): array|false
    {
        $sql = 'SELECT vehicle_id, license_plate, model, type_id, approval_status,
                       insurance_expiry_date, inspection_expiry_date,
                       insurance_expiry_doc, inspection_expiry_doc
                FROM vehicles
                WHERE vehicle_id = :vehicle_id AND courier_id = :courier_id';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'vehicle_id' => $vehicleId,
            'courier_id' => $courierId,
        ]);
        return $statement->fetch();
    }

    // Check whether an active route currently uses the vehicle.
    public function hasActiveRoute(int $vehicleId): bool
    {
        $sql = 'SELECT route_id
                FROM routes
                WHERE vehicle_id = :vehicle_id AND status = :status
                LIMIT 1';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'vehicle_id' => $vehicleId,
            'status' => 'active',
        ]);
        return $statement->fetchColumn() !== false;
    }

    // Save vehicle details and document refs, resetting approval when reviewable data changed.
    public function updateVehicle(
        int $courierId,
        int $vehicleId,
        int $typeId,
        ?string $licensePlate,
        string $model,
        float $maxWeightKg,
        float $maxVolumeM3,
        ?string $insuranceExpiryDate,
        ?string $inspectionExpiryDate,
        ?string $insuranceDocument,
        ?string $inspectionDocument,
        bool $documentsChanged
    ): void {
        $statement = $this->pdo->prepare(
            'UPDATE vehicles
             SET type_id = :type_id,
                 license_plate = :license_plate,
                 model = :model,
                 max_weight_kg = :max_weight_kg,
                 max_vol_m3 = :max_vol_m3,
                 insurance_expiry_date = :insurance_expiry_date,
                 inspection_expiry_date = :inspection_expiry_date,
                 insurance_expiry_doc = COALESCE(:insurance_expiry_doc, insurance_expiry_doc),
                 inspection_expiry_doc = COALESCE(:inspection_expiry_doc, inspection_expiry_doc),
                 approval_status = :approval_status,
                 documents_updated_at = CASE
                     WHEN :documents_changed = 1 THEN CURRENT_TIMESTAMP
                     ELSE documents_updated_at
                 END
             WHERE vehicle_id = :vehicle_id AND courier_id = :courier_id'
        );
        $statement->execute([
            'type_id' => $typeId,
            'license_plate' => $licensePlate,
            'model' => $model,
            'max_weight_kg' => number_format($maxWeightKg, 3, '.', ''),
            'max_vol_m3' => number_format($maxVolumeM3, 3, '.', ''),
            'insurance_expiry_date' => $insuranceExpiryDate,
            'inspection_expiry_date' => $inspectionExpiryDate,
            'insurance_expiry_doc' => $insuranceDocument,
            'inspection_expiry_doc' => $inspectionDocument,
            'approval_status' => 'pending',
            'documents_changed' => $documentsChanged ? 1 : 0,
            'vehicle_id' => $vehicleId,
            'courier_id' => $courierId,
        ]);
    }

    // Load one vehicle only when its owner and approval status match.
    public function getApprovedVehicle(int $courierId, int $vehicleId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicles.vehicle_id, vehicles.license_plate, vehicles.model,
                    vehicles.type_id, vehicle_types.type_name,
                    vehicle_types.max_weight_kg, vehicle_types.max_vol_m3,
                    vehicles.approval_status,
                    vehicles.insurance_expiry_date, vehicles.inspection_expiry_date,
                    vehicles.insurance_expiry_doc, vehicles.inspection_expiry_doc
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

    // List a courier’s currently approved vehicles.
    public function getApprovedVehicles(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicles.vehicle_id, vehicles.license_plate, vehicles.model,
                    vehicles.type_id, vehicle_types.type_name,
                    vehicle_types.max_weight_kg, vehicle_types.max_vol_m3,
                    vehicles.insurance_expiry_date, vehicles.inspection_expiry_date,
                    vehicles.insurance_expiry_doc, vehicles.inspection_expiry_doc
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
