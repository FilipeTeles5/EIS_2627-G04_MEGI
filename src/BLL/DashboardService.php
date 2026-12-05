<?php
declare(strict_types=1);

namespace Movio\BLL;

use DateTimeImmutable;
use Movio\DAL\DashboardRepository;

final class DashboardService
{
    private DashboardRepository $repository;

    public function __construct(DashboardRepository $repository)
    {
        $this->repository = $repository;
    }

    // Aggregated, non-personal figures that unauthenticated visitors may see (spec section 3).
    public function getPublicKpis(): array
    {
        $vehiclesByType = [];
        $vehiclesTotal = 0;
        foreach ($this->repository->countVehiclesByType('approved') as $row) {
            $count = (int) $row['vehicle_count'];
            $vehiclesByType[] = [
                'type_name' => (string) $row['type_name'],
                'vehicle_count' => $count,
            ];
            $vehiclesTotal += $count;
        }

        return [
            'routes_today' => $this->repository->countRoutesCreatedToday(),
            'couriers' => $this->repository->countUsersByRoleAndStatus('courier', 'approved'),
            'vehicles_total' => $vehiclesTotal,
            'vehicles_by_type' => $vehiclesByType,
        ];
    }

    // Admin analytics (spec section 6): couriers on active routes, delivery speed,
    // revenue in total and by month, and approved vehicles by type.
    public function getAdminAnalytics(int $months = 6): array
    {
        $months = max(1, min(24, $months));

        $times = $this->repository->getCompletedOrderTimes();
        $averageMinutes = $times['avg_minutes'] === null ? null : (int) round((float) $times['avg_minutes']);

        // Build the month list first so months without revenue still appear with 0.
        $firstMonth = new DateTimeImmutable('first day of this month 00:00:00');
        $firstMonth = $firstMonth->modify('-' . ($months - 1) . ' months');
        $revenueByMonth = [];
        for ($index = 0; $index < $months; $index++) {
            $monthKey = $firstMonth->modify('+' . $index . ' months')->format('Y-m');
            $revenueByMonth[$monthKey] = 0.0;
        }
        $rows = $this->repository->sumPaymentsByMonth('confirmed', $firstMonth->format('Y-m-d H:i:s'));
        foreach ($rows as $row) {
            $monthKey = (string) $row['month_key'];
            if (array_key_exists($monthKey, $revenueByMonth)) {
                $revenueByMonth[$monthKey] = round((float) $row['revenue'], 2);
            }
        }

        $monthList = [];
        foreach ($revenueByMonth as $monthKey => $revenue) {
            $monthList[] = ['month' => $monthKey, 'revenue' => $revenue];
        }

        // RTO incident rate = orders with a weight discrepancy / orders dispatched to a route.
        $rto = $this->repository->getRtoStats();
        $dispatchedOrders = $this->repository->countDispatchedOrders();
        $ordersAffected = (int) ($rto['orders_affected'] ?? 0);

        return [
            'rto' => [
                'incidents' => (int) ($rto['incidents'] ?? 0),
                'orders_affected' => $ordersAffected,
                'open_incidents' => (int) ($rto['open_incidents'] ?? 0),
                'returned_orders' => (int) ($rto['returned_orders'] ?? 0),
                'dispatched_orders' => $dispatchedOrders,
                'rate_percent' => $dispatchedOrders === 0
                    ? 0.0
                    : round($ordersAffected / $dispatchedOrders * 100, 1),
            ],
            'couriers_on_active_routes' => $this->repository->countCouriersWithRouteStatus('active'),
            'completed_orders' => (int) $times['completed_orders'],
            'avg_delivery_minutes' => $averageMinutes,
            'revenue_total' => round($this->repository->sumPaymentsByStatus('confirmed'), 2),
            'revenue_by_month' => $monthList,
            'vehicles_by_type' => $this->getPublicKpis()['vehicles_by_type'],
        ];
    }
}
