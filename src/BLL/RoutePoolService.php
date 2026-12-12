<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;
use Movio\DAL\RoutePoolRepository;
use Movio\Services\VehicleDocumentStorage;
use RuntimeException;

// Validates and assigns compatible orders to a courier's planning route.
final class RoutePoolService
{
    private RoutePoolRepository $repository;
    private DrivingLicenceVehicleEligibilityService $drivingLicenceEligibility;
    private VehicleDocumentStorage $documentStorage;

    public function __construct(
        RoutePoolRepository $repository,
        DrivingLicenceVehicleEligibilityService $drivingLicenceEligibility,
        ?VehicleDocumentStorage $documentStorage = null
    ) {
        $this->repository = $repository;
        $this->drivingLicenceEligibility = $drivingLicenceEligibility;
        $this->documentStorage = $documentStorage ?? new VehicleDocumentStorage();
    }

    // Validate a bounded list of unique positive order IDs and sort it for stable processing.
    public function normalizeOrderIds(array $request): array
    {
        $orderIds = $request['order_ids'] ?? null;
        if (!is_array($orderIds) || count($orderIds) === 0 || count($orderIds) > 100) {
            throw new InvalidArgumentException('order_ids must contain between 1 and 100 order identifiers.');
        }

        $normalized = [];
        foreach ($orderIds as $orderId) {
            $validated = filter_var($orderId, FILTER_VALIDATE_INT);
            if ($validated === false || $validated === null || $validated < 1) {
                throw new InvalidArgumentException('Every order_id must be a positive integer.');
            }
            $normalized[] = (int) $validated;
        }
        if (count($normalized) !== count(array_unique($normalized))) {
            throw new InvalidArgumentException('Duplicate order identifiers are not allowed.');
        }
        sort($normalized, SORT_NUMERIC);
        return $normalized;
    }

    public function requireApprovedCourier(int $courierId): void
    {
        $courier = $this->repository->getCourier(['courier_id' => $courierId]);
        if ($courier === false) {
            throw new \DomainException('An approved Courier account is required.');
        }
    }

    // Verify vehicle ownership, approval, required documents, and licence eligibility.
    public function requireApprovedVehicle(int $courierId, int $vehicleId): array
    {
        $vehicle = $this->repository->getApprovedVehicle($courierId, $vehicleId);
        if ($vehicle === false ||
            (VehicleDocumentPolicy::requiresDocuments($vehicle['type_name']) &&
                (!$this->documentStorage->isDocumentEligible(
                    is_string($vehicle['insurance_expiry_date'] ?? null)
                        ? $vehicle['insurance_expiry_date']
                        : null,
                    is_string($vehicle['insurance_expiry_doc'] ?? null)
                        ? $vehicle['insurance_expiry_doc']
                        : null
                ) ||
                !$this->documentStorage->isDocumentEligible(
                    is_string($vehicle['inspection_expiry_date'] ?? null)
                        ? $vehicle['inspection_expiry_date']
                        : null,
                    is_string($vehicle['inspection_expiry_doc'] ?? null)
                        ? $vehicle['inspection_expiry_doc']
                        : null
                )))) {
            throw new InvalidArgumentException('Select an approved vehicle belonging to this Courier.');
        }
        $this->drivingLicenceEligibility->requireEligibleType($courierId, $vehicle['type_name']);
        return $vehicle;
    }

    // Validate route, orders, payments, and combined capacity before assigning orders to a planning route.
    public function validateAndAssign(array $orderIds, int $courierId, int $vehicleId): array
    {
        $this->requireApprovedCourier($courierId);
        $vehicle = $this->requireApprovedVehicle($courierId, $vehicleId);

        $openRoutes = $this->repository->getOpenRoutes($courierId);
        $activeRoutes = array_values(array_filter(
            $openRoutes,
            static fn(array $route): bool => $route['status'] === 'active'
        ));
        if (count($activeRoutes) > 0) {
            throw new \DomainException('Finish the active route before assigning new orders.');
        }
        $planningRoutes = array_values(array_filter(
            $openRoutes,
            static fn(array $route): bool => $route['status'] === 'planning'
        ));
        if (count($planningRoutes) > 1) {
            throw new RuntimeException('More than one route is being prepared.');
        }

        $orders = $this->repository->getOrdersForUpdate($orderIds);
        if (count($orders) !== count($orderIds)) {
            throw new InvalidArgumentException('One or more orders do not exist.');
        }
        foreach ($orders as $order) {
            if ($order['status'] !== 'pending' || $order['route_id'] !== null) {
                throw new InvalidArgumentException('Only unassigned pending orders can be assigned.');
            }
        }

        $confirmedPaymentIds = $this->repository->getConfirmedPayments($orderIds);
        $missingPayments = array_values(array_diff($orderIds, $confirmedPaymentIds));
        if (count($missingPayments) > 0) {
            throw new InvalidArgumentException('All selected orders must have a confirmed payment.');
        }

        // Reuse the courier’s planning route when possible; otherwise start a new one.
        $routeId = null;
        $routeCreated = false;
        if (count($planningRoutes) === 1) {
            $routeId = (int) $planningRoutes[0]['route_id'];
            $this->repository->updatePlanningRouteVehicle($routeId, $courierId, $vehicleId);
        } else {
            $routeId = $this->repository->createPlanningRoute($courierId, $vehicleId);
            $routeCreated = true;
        }

        // Include existing route load before checking the selected orders against vehicle capacity.
        $existingCapacity = $this->repository->sumRouteProducts($routeId);
        $newCapacity = $this->repository->sumOrderProducts($orderIds);
        $totalWeight = (float) $existingCapacity['weight_kg'] + (float) $newCapacity['weight_kg'];
        $totalVolume = (float) $existingCapacity['volume_m3'] + (float) $newCapacity['volume_m3'];

        self::assertCapacityWithinVehicle($vehicle, $totalWeight, $totalVolume);

        $this->repository->assignOrders($orderIds, $routeId, $courierId);
        return [
            'route_id' => $routeId,
            'route_created' => $routeCreated,
            'order_ids' => $orderIds,
            'vehicle' => $vehicle,
            'total_weight_kg' => $totalWeight,
            'total_volume_m3' => $totalVolume,
        ];
    }

    // Reject the proposed route load when either weight or volume exceeds vehicle limits.
    public static function assertCapacityWithinVehicle(array $vehicle, float $weight, float $volume): void
    {
        $maxWeight = (float) $vehicle['max_weight_kg'];
        $maxVolume = (float) $vehicle['max_vol_m3'];
        if ($weight > $maxWeight || $volume > $maxVolume) {
            throw new \OverflowException(
                'The selected orders exceed the vehicle capacity: weight ' .
                number_format($weight, 3, '.', '') . '/' . number_format($maxWeight, 3, '.', '') .
                ' kg; volume ' . number_format($volume, 3, '.', '') . '/' .
                number_format($maxVolume, 3, '.', '') . ' m³.'
            );
        }
    }

    // Return an initiated order to pending only when it belongs to the courier’s planning route.
    public function removeOrder(int $routeId, int $orderId, int $courierId): void
    {
        $this->requireApprovedCourier($courierId);
        $route = $this->repository->getPlanningRoute($routeId, $courierId);
        if ($route === false) {
            throw new \DomainException('The route is not available for removal because it is missing or not in planning.');
        }

        $orders = $this->repository->getOrdersForUpdate([$orderId]);
        if (count($orders) !== 1 ||
            (int) $orders[0]['route_id'] !== $routeId ||
            $orders[0]['status'] !== 'initiated') {
            throw new InvalidArgumentException('The order is not assigned to this planning route.');
        }

        $this->repository->removeOrderFromPlanningRoute($routeId, $courierId, $orderId);
    }
}
