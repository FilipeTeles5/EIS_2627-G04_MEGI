<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Loads vehicle review data, applies decisions, and records audit details.
final class StaffVehicleReviewRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Load vehicle, courier, type, and document fields needed to calculate review status.
    public function getVehiclesForReview(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicle.vehicle_id, vehicle.courier_id, courier.name AS courier_name,
                    courier.email AS courier_email, vehicle.license_plate, vehicle.model,
                    vehicle.type_id, vehicle_type.type_name,
                    vehicle.insurance_expiry_date, vehicle.inspection_expiry_date,
                    vehicle.insurance_expiry_doc, vehicle.inspection_expiry_doc,
                    vehicle.approval_status, vehicle.documents_updated_at, vehicle.created_at,
                    EXISTS(
                        SELECT 1
                        FROM routes AS active_route
                        WHERE active_route.vehicle_id = vehicle.vehicle_id
                          AND active_route.status = \'active\'
                    ) AS has_active_route
             FROM vehicles AS vehicle
             INNER JOIN users AS courier ON courier.user_id = vehicle.courier_id
             INNER JOIN vehicle_types AS vehicle_type ON vehicle_type.type_id = vehicle.type_id
             ORDER BY vehicle.created_at DESC, vehicle.vehicle_id DESC'
        );
        $statement->execute();
        return $statement->fetchAll();
    }

    // Return vehicle approval decisions with the reviewing staff account.
    public function getDecisionHistory(): array
    {
        $statement = $this->pdo->query(
            'SELECT audit.audit_id, audit.vehicle_id, vehicle.license_plate,
                    vehicle.model, vehicle_type.type_name, reviewer.name AS reviewer_name,
                    audit.audit_date, audit.decision, audit.comments
             FROM vehicle_audit AS audit
             INNER JOIN vehicles AS vehicle ON vehicle.vehicle_id = audit.vehicle_id
             INNER JOIN vehicle_types AS vehicle_type ON vehicle_type.type_id = vehicle.type_id
             INNER JOIN users AS reviewer ON reviewer.user_id = audit.staff_id
             ORDER BY audit.audit_date DESC, audit.audit_id DESC'
        );
        return $statement->fetchAll();
    }

    // Load a vehicle’s approval, document, and type data before applying a decision.
    public function getVehicleForDecision(int $vehicleId): array|false
    {
        $sql = 'SELECT vehicle.vehicle_id, vehicle.approval_status, vehicle.insurance_expiry_date,
                       vehicle.inspection_expiry_date, vehicle.insurance_expiry_doc,
                       vehicle.inspection_expiry_doc, vehicle_type.type_name
                FROM vehicles AS vehicle
                INNER JOIN vehicle_types AS vehicle_type ON vehicle_type.type_id = vehicle.type_id
                WHERE vehicle.vehicle_id = :vehicle_id';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute(['vehicle_id' => $vehicleId]);
        return $statement->fetch();
    }

    // Check whether the vehicle is currently in use on an active route.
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

    // Change vehicle approval only when its status still matches the expected value.
    public function applyDecision(int $vehicleId, string $from, string $decision): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE vehicles
             SET approval_status = :decision
             WHERE vehicle_id = :vehicle_id AND approval_status = :current_status'
        );
        $statement->execute([
            'decision' => $decision,
            'vehicle_id' => $vehicleId,
            'current_status' => $from,
        ]);
        return $statement->rowCount() === 1;
    }

    // Append the staff member’s decision and review comment to vehicle history.
    public function addAudit(int $vehicleId, int $staffId, string $decision, string $comment): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO vehicle_audit (vehicle_id, staff_id, decision, comments)
             VALUES (:vehicle_id, :staff_id, :decision, :comments)'
        );
        $statement->execute([
            'vehicle_id' => $vehicleId,
            'staff_id' => $staffId,
            'decision' => $decision,
            'comments' => $comment,
        ]);
    }

    // Fetch the selected insurance or inspection file reference for the vehicle.
    public function getDocumentReference(int $vehicleId, string $documentType): string|null|false
    {
        $column = match ($documentType) {
            'insurance' => 'insurance_expiry_doc',
            'inspection' => 'inspection_expiry_doc',
            default => false,
        };
        if ($column === false) {
            return false;
        }

        $statement = $this->pdo->prepare(
            'SELECT ' . $column . '
             FROM vehicles
             WHERE vehicle_id = :vehicle_id'
        );
        $statement->execute(['vehicle_id' => $vehicleId]);
        $reference = $statement->fetchColumn();
        return $reference === false || $reference === null ? $reference : (string) $reference;
    }
}
