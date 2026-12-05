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

    // Count distinct couriers that currently own a route in the given status (for example 'active').
    public function countCouriersWithRouteStatus(string $routeStatus): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(DISTINCT courier_id)
             FROM routes
             WHERE status = :route_status'
        );
        $statement->execute(['route_status' => $routeStatus]);
        return (int) $statement->fetchColumn();
    }

    // Number of completed orders and their average time, in minutes, from order creation to delivery.
    public function getCompletedOrderTimes(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) AS completed_orders,
                    AVG(TIMESTAMPDIFF(MINUTE, created_at, completed_at)) AS avg_minutes
             FROM orders
             WHERE status = :completed_status
               AND completed_at IS NOT NULL
               AND completed_at >= created_at'
        );
        $statement->execute(['completed_status' => 'completed']);
        $row = $statement->fetch();
        return $row === false ? ['completed_orders' => 0, 'avg_minutes' => null] : $row;
    }

    // Sum of payments in the given status (confirmed payments are the company's revenue).
    public function sumPaymentsByStatus(string $paymentStatus): float
    {
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0)
             FROM payments
             WHERE status = :payment_status'
        );
        $statement->execute(['payment_status' => $paymentStatus]);
        return (float) $statement->fetchColumn();
    }

    // Confirmed revenue grouped by month (YYYY-MM), starting at $fromDate (format Y-m-d H:i:s).
    public function sumPaymentsByMonth(string $paymentStatus, string $fromDate): array
    {
        $statement = $this->pdo->prepare(
            "SELECT DATE_FORMAT(COALESCE(completed_at, created_at), '%Y-%m') AS month_key,
                    SUM(amount) AS revenue
             FROM payments
             WHERE status = :payment_status
               AND COALESCE(completed_at, created_at) >= :from_date
             GROUP BY month_key
             ORDER BY month_key"
        );
        $statement->execute([
            'payment_status' => $paymentStatus,
            'from_date' => $fromDate,
        ]);
        return $statement->fetchAll();
    }

    // WP4: RTO incident totals. SUM over a condition counts the rows where it is true.
    public function getRtoStats(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) AS incidents,
                    COUNT(DISTINCT order_id) AS orders_affected,
                    COALESCE(SUM(status = :awaiting_status), 0) AS open_incidents,
                    COALESCE(SUM(status = :resolved_status AND resolution = :return_resolution), 0) AS returned_orders
             FROM rto_incidents'
        );
        $statement->execute([
            'awaiting_status' => 'awaiting_payment',
            'resolved_status' => 'resolved',
            'return_resolution' => 'return',
        ]);
        $row = $statement->fetch();
        return $row === false ? [] : $row;
    }

    // Orders that were assigned to a route (only these can be weighed by a Courier).
    public function countDispatchedOrders(): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM orders WHERE route_id IS NOT NULL'
        );
        $statement->execute();
        return (int) $statement->fetchColumn();
    }
}
