<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;
use Movio\DAL\CourierOrderHistoryRepository;
use Movio\DAL\CourierProximityRepository;
use OverflowException;
use UnexpectedValueException;

// Selects eligible couriers using location, availability, proposal, and capacity data.
final class CourierProximityService
{
    private CourierProximityRepository $repository;
    private CourierOrderHistoryRepository $historyRepository;
    private CourierVehicleService $vehicleService;

    public function __construct(
        CourierProximityRepository $repository,
        CourierOrderHistoryRepository $historyRepository,
        CourierVehicleService $vehicleService
    ) {
        $this->repository = $repository;
        $this->historyRepository = $historyRepository;
        $this->vehicleService = $vehicleService;
    }

    // Choose the nearest courier who passes dispatch-history, route, location, and vehicle-capacity checks.
    public function findClosestCourier(int $orderId, bool $includeCurrentCycleHistory = false): ?array
    {
        if ($orderId < 1) {
            throw new InvalidArgumentException('Order identifiers must be positive integers.');
        }

        $order = $this->repository->getAvailableOrder($orderId);
        if ($order === false) {
            return null;
        }
        $origin = [
            self::readCoordinate($order['origin_lat'] ?? null, -90.0, 90.0, 'origin latitude'),
            self::readCoordinate($order['origin_long'] ?? null, -180.0, 180.0, 'origin longitude'),
        ];

        $proposalStates = $this->repository->getProposalStates($orderId);
        foreach ($proposalStates as $proposal) {
            if (in_array($proposal['status'], ['pending', 'accepted'], true)) {
                return null;
            }
        }

        $orderLoad = $this->repository->getOrderLoad($orderId);
        $excludedCourierId = ($order['reassignment_excluded_courier_id'] ?? null) === null
            ? null
            : (int) $order['reassignment_excluded_courier_id'];
        // Compare only couriers with a valid current location and a vehicle that can carry the order.
        $bestCandidate = null;
        foreach ($this->historyRepository->getLastKnownLocationsForApprovedCouriers() as $location) {
            $courierId = (int) $location['courier_id'];
            if (
                $courierId === $excludedCourierId ||
                (!$includeCurrentCycleHistory && self::hasProposalHistory($proposalStates, $courierId))
            ) {
                continue;
            }

            $courierLocation = [
                self::readCoordinate(
                    $location['latitude'] ?? null,
                    -90.0,
                    90.0,
                    'Courier ' . $courierId . ' delivery latitude'
                ),
                self::readCoordinate(
                    $location['longitude'] ?? null,
                    -180.0,
                    180.0,
                    'Courier ' . $courierId . ' delivery longitude'
                ),
            ];
            $vehicle = $this->getVehicleThatCanAcceptOrder($courierId, $orderLoad);
            if ($vehicle === null) {
                continue;
            }

            $distance = CourierRouteMapService::greatCircleDistance($origin, $courierLocation);
            if (
                $bestCandidate === null ||
                $distance < $bestCandidate['distance'] ||
                ($distance === $bestCandidate['distance'] && $courierId < $bestCandidate['courier_id'])
            ) {
                $hasCompletedDelivery = $location['location_source'] === 'completed_delivery';
                $bestCandidate = [
                    'courier_id' => $courierId,
                    'distance' => $distance,
                    'location' => [
                        'source' => $location['location_source'],
                        'order_id' => $hasCompletedDelivery ? (int) $location['order_id'] : null,
                        'completed_at' => $hasCompletedDelivery ? (string) $location['completed_at'] : null,
                        'latitude' => $courierLocation[0],
                        'longitude' => $courierLocation[1],
                    ],
                    'vehicle_id' => (int) $vehicle['vehicle_id'],
                    'route_id' => $vehicle['route_id'],
                ];
            }
        }

        if ($bestCandidate === null) {
            return null;
        }

        return [
            'courier_id' => $bestCandidate['courier_id'],
            'distance_km' => round($bestCandidate['distance'], 3),
            'location' => $bestCandidate['location'],
            'vehicle_id' => $bestCandidate['vehicle_id'],
            'route_id' => $bestCandidate['route_id'],
        ];
    }

    // Check whether an approved vehicle and the courier’s current route can fit the supplied load.
    public function canCourierAcceptOrder(int $courierId, array $orderLoad): bool
    {
        if ($courierId < 1) {
            throw new InvalidArgumentException('Courier identifiers must be positive integers.');
        }
        return $this->getVehicleThatCanAcceptOrder($courierId, $orderLoad) !== null;
    }

    // Find an approved vehicle with room on the courier’s sole planning route and no active route.
    private function getVehicleThatCanAcceptOrder(int $courierId, array $orderLoad): ?array
    {
        $openRoutes = $this->repository->getOpenRoutes($courierId);
        $activeRoutes = array_filter(
            $openRoutes,
            static fn(array $route): bool => $route['status'] === 'active'
        );
        $planningRoutes = array_values(array_filter(
            $openRoutes,
            static fn(array $route): bool => $route['status'] === 'planning'
        ));
        if (count($activeRoutes) > 0 || count($planningRoutes) > 1) {
            return null;
        }

        $planningRoute = $planningRoutes[0] ?? null;
        $existingWeight = $planningRoute === null ? 0.0 : (float) $planningRoute['weight_kg'];
        $existingVolume = $planningRoute === null ? 0.0 : (float) $planningRoute['volume_m3'];
        foreach ($this->vehicleService->getApprovedVehicles($courierId) as $vehicle) {
            try {
                RoutePoolService::assertCapacityWithinVehicle(
                    $vehicle,
                    $existingWeight + (float) $orderLoad['weight_kg'],
                    $existingVolume + (float) $orderLoad['volume_m3']
                );
            } catch (OverflowException) {
                continue;
            }

            return [
                'vehicle_id' => (int) $vehicle['vehicle_id'],
                'route_id' => $planningRoute === null ? null : (int) $planningRoute['route_id'],
            ];
        }

        return null;
    }

    // Detect whether this courier was already contacted during the current proposal cycle.
    private static function hasProposalHistory(array $proposalStates, int $courierId): bool
    {
        foreach ($proposalStates as $proposal) {
            if ((int) $proposal['courier_id'] === $courierId) {
                return true;
            }
        }
        return false;
    }

    // Validate a coordinate value and enforce its latitude or longitude range.
    private static function readCoordinate(
        mixed $value,
        float $minimum,
        float $maximum,
        string $name
    ): float {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            throw new UnexpectedValueException($name . ' is not numeric.');
        }

        $coordinate = (float) $value;
        if (!is_finite($coordinate) || $coordinate < $minimum || $coordinate > $maximum) {
            throw new UnexpectedValueException($name . ' is outside its valid range.');
        }
        return $coordinate;
    }
}
