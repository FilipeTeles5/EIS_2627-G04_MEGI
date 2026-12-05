<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

final class DashboardRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Count routes created today, using the MySQL server date so PHP and MySQL time zones cannot disagree.
    public function countRoutesCreatedToday(): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM routes
             WHERE created_at >= CURDATE()
               AND created_at < CURDATE() + INTERVAL 1 DAY'
        );
        $statement->execute();
        return (int) $statement->fetchColumn();
    }

    // Count accounts with a given role and approval state (for example approved couriers).
    public function countUsersByRoleAndStatus(string $role, string $approvedStatus): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM users
             WHERE role = :role
               AND approved_status = :approved_status'
        );
        $statement->execute([
            'role' => $role,
            'approved_status' => $approvedStatus,
        ]);
        return (int) $statement->fetchColumn();
    }

    // List every vehicle type with its number of vehicles in the given approval state.
    // LEFT JOIN keeps types with zero vehicles in the result.
    public function countVehiclesByType(string $approvalStatus): array
    {
        $statement = $this->pdo->prepare(
            'SELECT vehicle_type.type_name, COUNT(vehicle.vehicle_id) AS vehicle_count
             FROM vehicle_types AS vehicle_type
             LEFT JOIN vehicles AS vehicle
                    ON vehicle.type_id = vehicle_type.type_id
                   AND vehicle.approval_status = :approval_status
             GROUP BY vehicle_type.type_id, vehicle_type.type_name
             ORDER BY vehicle_type.type_id'
        );
        $statement->execute(['approval_status' => $approvalStatus]);
        return $statement->fetchAll();
    }
}
