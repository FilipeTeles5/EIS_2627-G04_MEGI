<?php
declare(strict_types=1);

namespace Movio\BLL;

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
}
