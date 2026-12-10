<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierVehicleService;
use Movio\BLL\CourierOrderHistoryService;
use Movio\BLL\DrivingLicenceVehicleEligibilityService;
use Movio\BLL\RoutePoolService;
use Movio\DAL\CourierOrderHistoryRepository;
use Movio\DAL\CourierVehicleRepository;
use Movio\DAL\DrivingLicenceVehicleEligibilityRepository;
use Movio\DAL\RoutePoolRepository;
use Movio\Services\VehicleDocumentStorage;

require_once dirname(__DIR__, 2) . '/src/DAL/CourierOrderHistoryRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierOrderHistoryService.php';
require_once dirname(__DIR__, 2) . '/src/DAL/CourierVehicleRepository.php';
require_once dirname(__DIR__, 2) . '/src/DAL/DrivingLicenceVehicleEligibilityRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierVehicleService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DrivingLicenceVehicleEligibilityService.php';
require_once dirname(__DIR__, 2) . '/src/DAL/RoutePoolRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/RoutePoolService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/VehicleDocumentPolicy.php';
require_once dirname(__DIR__, 2) . '/src/Services/VehicleDocumentStorage.php';

// Return this Courier's route data/history and update only routes the Courier owns.
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or POST.']);
}
$courierId = movioRequireRole('courier');

function movioCourierVehicle(
    PDO $pdo,
    int $courierId,
    DrivingLicenceVehicleEligibilityService $licenceEligibility,
    VehicleDocumentStorage $documentStorage,
    ?int $vehicleId = null
): array|false
{
    $service = new CourierVehicleService(
        new CourierVehicleRepository($pdo),
        $licenceEligibility,
        $documentStorage
    );
    if ($vehicleId !== null) {
        return $service->getApprovedVehicle($courierId, $vehicleId);
    }
    return $service->getApprovedVehicles($courierId)[0] ?? false;
}

try {
    $pdo = movioDatabase();
    $licenceEligibility = new DrivingLicenceVehicleEligibilityService(
        new DrivingLicenceVehicleEligibilityRepository($pdo)
    );

    if ($method === 'GET') {
        // Build the Courier dashboard with paid available orders and completed history.
        $courierStatement = $pdo->prepare(
            'SELECT user_id
             FROM users
             WHERE user_id = :user_id AND role = :role AND approved_status = :approved_status'
        );
        $courierStatement->execute([
            'user_id' => $courierId,
            'role' => 'courier',
            'approved_status' => 'approved',
        ]);
        if ($courierStatement->fetchColumn() === false) {
            movioRespond(403, ['error' => 'An approved Courier account is required.']);
        }

        $routeStatement = $pdo->prepare(
            'SELECT route_id, status, vehicle_id
             FROM routes
             WHERE courier_id = :courier_id AND status IN (:planning_status, :active_status)
             ORDER BY CASE status WHEN :active_sort THEN 0 ELSE 1 END, route_id DESC'
        );
        $routeStatement->execute([
            'courier_id' => $courierId,
            'planning_status' => 'planning',
            'active_status' => 'active',
            'active_sort' => 'active',
        ]);
        $routes = $routeStatement->fetchAll();
        $activeRoutes = array_filter($routes, static fn(array $route): bool => $route['status'] === 'active');
        $currentRoute = $routes[0] ?? null;
        $currentRouteOrderCount = 0;
        if ($currentRoute !== null) {
            $routeOrderCountStatement = $pdo->prepare(
                'SELECT COUNT(*) FROM orders WHERE route_id = :route_id'
            );
            $routeOrderCountStatement->execute(['route_id' => $currentRoute['route_id']]);
            $currentRouteOrderCount = (int) $routeOrderCountStatement->fetchColumn();
        }

        $completedOrders = (new CourierOrderHistoryService(
            new CourierOrderHistoryRepository($pdo)
        ))->getCompletedDeliveries($courierId);
        $completedOrderCount = count($completedOrders);

        $documentStorage = new VehicleDocumentStorage();
        $vehicleService = new CourierVehicleService(
            new CourierVehicleRepository($pdo),
            $licenceEligibility,
            $documentStorage
        );
        $approvedVehicles = $vehicleService->getApprovedVehicles($courierId);
        $approvedVehicleCount = count($approvedVehicles);
        if ($currentRoute === null) {
            $vehicle = $approvedVehicles[0] ?? false;
        } elseif ($currentRoute['status'] === 'active') {
            $routeVehicles = $vehicleService->getVehicleData($courierId)['vehicles'];
            $vehicle = false;
            foreach ($routeVehicles as $routeVehicle) {
                if ((int) $routeVehicle['vehicle_id'] === (int) $currentRoute['vehicle_id']) {
                    $vehicle = $routeVehicle;
                    break;
                }
            }
        } else {
            $vehicle = movioCourierVehicle(
                $pdo,
                $courierId,
                $licenceEligibility,
                $documentStorage,
                (int) $currentRoute['vehicle_id']
            );
        }
        $orders = [];

        $routeDetails = null;
        $routeOrders = [];
        $routeCanStart = false;
        $routeStartBlockReason = null;
        if ($currentRoute !== null) {
            $routeOrderStatement = $pdo->prepare(
                'SELECT assigned.order_id, assigned.status, assigned.created_at,
                        assigned.reassignment_required, assigned.origin_lat, assigned.origin_long,
                        CASE WHEN assigned.reassignment_required = 1
                                  AND NOT EXISTS (
                                      SELECT 1
                                      FROM rto_incidents AS incident
                                      WHERE incident.order_id = assigned.order_id
                                        AND (
                                            incident.status <> \'resolved\'
                                            OR NOT EXISTS (
                                                SELECT 1 FROM payments AS extra_payment
                                                WHERE extra_payment.rto_incident_id = incident.incident_id
                                                  AND extra_payment.status = \'confirmed\'
                                            )
                                        )
                                  )
                             THEN 1 ELSE 0 END AS reassignment_ready,
                        COALESCE(assigned.actual_weight_kg, SUM(product.weight_kg), 0) AS order_weight_kg,
                        COALESCE(SUM(product.volume_m3), 0) AS order_volume_m3
                 FROM orders AS assigned
                 LEFT JOIN products AS product ON product.order_id = assigned.order_id
                 WHERE assigned.route_id = :route_id
                 GROUP BY assigned.order_id, assigned.status, assigned.created_at,
                          assigned.reassignment_required, assigned.origin_lat, assigned.origin_long,
                          assigned.actual_weight_kg
                 ORDER BY assigned.order_id'
            );
            $routeOrderStatement->execute(['route_id' => (int) $currentRoute['route_id']]);
            $routeOrders = array_map(static fn(array $routeOrder): array => [
                'order_id' => (int) $routeOrder['order_id'],
                'status' => $routeOrder['status'],
                'created_at' => $routeOrder['created_at'],
                'reassignment_required' => (bool) $routeOrder['reassignment_required'],
                'reassignment_ready' => (bool) $routeOrder['reassignment_ready'],
                'origin_lat' => (float) $routeOrder['origin_lat'],
                'origin_long' => (float) $routeOrder['origin_long'],
                'weight_kg' => $routeOrder['order_weight_kg'],
                'volume_m3' => $routeOrder['order_volume_m3'],
            ], $routeOrderStatement->fetchAll());

            $routeCapacity = (new RoutePoolRepository($pdo))->sumRouteProducts(
                (int) $currentRoute['route_id']
            );
            $startEligibilityStatement = $pdo->prepare(
                'SELECT COUNT(*) AS order_count,
                        SUM(CASE
                            WHEN assigned.status <> :initiated_status
                              OR NOT EXISTS (
                                  SELECT 1 FROM payments AS confirmed_payment
                                  WHERE confirmed_payment.order_id = assigned.order_id
                                    AND confirmed_payment.status = :confirmed_status
                              )
                              OR EXISTS (
                                  SELECT 1 FROM payments AS pending_payment
                                  WHERE pending_payment.order_id = assigned.order_id
                                    AND pending_payment.status = :pending_status
                              )
                            THEN 1 ELSE 0
                        END) AS ineligible_order_count
                 FROM orders AS assigned
                 WHERE assigned.route_id = :route_id'
            );
            $startEligibilityStatement->execute([
                'initiated_status' => 'initiated',
                'confirmed_status' => 'confirmed',
                'pending_status' => 'pending',
                'route_id' => (int) $currentRoute['route_id'],
            ]);
            $startEligibility = $startEligibilityStatement->fetch();
            $routeCanStart = $currentRoute['status'] === 'planning'
                && (int) $startEligibility['order_count'] > 0
                && (int) $startEligibility['ineligible_order_count'] === 0
                && $vehicle !== false
                && count($activeRoutes) === 0
                && (float) $routeCapacity['weight_kg'] <= (float) $vehicle['max_weight_kg']
                && (float) $routeCapacity['volume_m3'] <= (float) $vehicle['max_vol_m3'];
            if ($currentRoute['status'] === 'planning' && !$routeCanStart) {
                $routeStartBlockReason = (int) $startEligibility['order_count'] === 0
                    ? 'Add at least one order before starting the route.'
                    : ((int) $startEligibility['ineligible_order_count'] > 0
                        ? 'All route orders must be initiated, paid and free of pending payments.'
                        : ($vehicle === false
                            ? 'The route vehicle must be approved, document-eligible and compatible with your driving licence.'
                            : (count($activeRoutes) > 0
                                ? 'Finish the active route before starting this route.'
                                : 'The route exceeds vehicle capacity.')));
            }

            $routeDetails = [
                'route_id' => (int) $currentRoute['route_id'],
                'status' => $currentRoute['status'],
                'vehicle' => $vehicle === false ? null : [
                    'vehicle_id' => (int) $vehicle['vehicle_id'],
                    'model' => $vehicle['model'],
                    'license_plate' => $vehicle['license_plate'],
                    'approval_status' => $vehicle['approval_status'],
                    'type_name' => $vehicle['type_name'] ?? null,
                    'max_weight_kg' => $vehicle['max_weight_kg'],
                    'max_vol_m3' => $vehicle['max_vol_m3'],
                ],
                'weight_kg' => $routeCapacity['weight_kg'],
                'volume_m3' => $routeCapacity['volume_m3'],
                'can_start' => $routeCanStart,
                'start_block_reason' => $routeStartBlockReason,
            ];
        }

        movioRespond(200, [
            'orders' => $orders,
            'completed_orders' => $completedOrders,
            'dashboard' => [
                'open_routes' => count($routes),
                'orders_on_current_route' => $currentRouteOrderCount,
                'approved_vehicles' => $approvedVehicleCount,
                'completed_deliveries' => $completedOrderCount,
            ],
            'current_route' => $currentRoute === null ? null : [
                'route_id' => (int) $currentRoute['route_id'],
                'status' => $currentRoute['status'],
            ],
            'vehicle' => $vehicle === false ? null : [
                'vehicle_id' => (int) $vehicle['vehicle_id'],
                'model' => $vehicle['model'],
                'license_plate' => $vehicle['license_plate'],
                'type_name' => $vehicle['type_name'] ?? null,
                'max_weight_kg' => $vehicle['max_weight_kg'],
                'max_vol_m3' => $vehicle['max_vol_m3'],
            ],
            'approved_vehicles' => array_map(static fn(array $approvedVehicle): array => [
                'vehicle_id' => (int) $approvedVehicle['vehicle_id'],
                'model' => $approvedVehicle['model'],
                'license_plate' => $approvedVehicle['license_plate'],
                'type_name' => $approvedVehicle['type_name'],
                'max_weight_kg' => $approvedVehicle['max_weight_kg'],
                'max_vol_m3' => $approvedVehicle['max_vol_m3'],
            ], $approvedVehicles),
            'route' => $routeDetails,
            'route_orders' => $routeOrders,
            'can_assign' => false,
            'assignment_block_reason' => 'dispatch_managed',
        ]);
    }

    // Process only route or order updates that belong to this authenticated Courier.
    $request = movioReadJsonRequest();
    if (($request['action'] ?? null) === 'set_route_vehicle') {
        $routeId = filter_var($request['route_id'] ?? null, FILTER_VALIDATE_INT);
        $vehicleId = filter_var($request['vehicle_id'] ?? null, FILTER_VALIDATE_INT);
        if ($routeId === false || $routeId === null || $routeId < 1 ||
            $vehicleId === false || $vehicleId === null || $vehicleId < 1) {
            movioRespond(422, ['error' => 'route_id and vehicle_id must be positive integers.']);
        }

        $pdo->beginTransaction();
        $poolService = new RoutePoolService(
            new RoutePoolRepository($pdo),
            $licenceEligibility,
            new VehicleDocumentStorage()
        );
        try {
            $poolService->requireApprovedCourier($courierId);
        } catch (DomainException $exception) {
            $pdo->rollBack();
            movioRespond(403, ['error' => $exception->getMessage()]);
        }

        $routeStatement = $pdo->prepare(
            'SELECT route_id, status
             FROM routes
             WHERE route_id = :route_id AND courier_id = :courier_id
             FOR UPDATE'
        );
        $routeStatement->execute(['route_id' => $routeId, 'courier_id' => $courierId]);
        $route = $routeStatement->fetch();
        if ($route === false) {
            $pdo->rollBack();
            movioRespond(404, ['error' => 'Route not found.']);
        }
        if ($route['status'] !== 'planning') {
            $pdo->rollBack();
            movioRespond(409, ['error' => 'The vehicle cannot be changed after route execution starts.']);
        }

        $vehicleService = new CourierVehicleService(
            new CourierVehicleRepository($pdo),
            $licenceEligibility,
            new VehicleDocumentStorage()
        );
        $vehicle = $vehicleService->getApprovedVehicle($courierId, (int) $vehicleId, true);
        if ($vehicle === false) {
            $pdo->rollBack();
            movioRespond(409, ['error' => 'Select an approved vehicle belonging to this Courier.']);
        }

        $routeCapacity = (new RoutePoolRepository($pdo))->sumRouteProducts($routeId);
        if (
            (float) $routeCapacity['weight_kg'] > (float) $vehicle['max_weight_kg']
            || (float) $routeCapacity['volume_m3'] > (float) $vehicle['max_vol_m3']
        ) {
            $pdo->rollBack();
            movioRespond(409, ['error' => 'The route exceeds the selected vehicle capacity.']);
        }

        $updateRoute = $pdo->prepare(
            'UPDATE routes
             SET vehicle_id = :vehicle_id
             WHERE route_id = :route_id AND courier_id = :courier_id AND status = :status'
        );
        $updateRoute->execute([
            'vehicle_id' => $vehicleId,
            'route_id' => $routeId,
            'courier_id' => $courierId,
            'status' => 'planning',
        ]);
        $pdo->commit();
        movioRespond(200, [
            'route_id' => (int) $routeId,
            'status' => 'planning',
            'vehicle' => [
                'vehicle_id' => (int) $vehicle['vehicle_id'],
                'model' => $vehicle['model'],
                'license_plate' => $vehicle['license_plate'],
                'type_name' => $vehicle['type_name'],
                'max_weight_kg' => $vehicle['max_weight_kg'],
                'max_vol_m3' => $vehicle['max_vol_m3'],
            ],
        ]);
    }

    if (($request['action'] ?? null) === 'remove_route_order') {
        $routeId = filter_var($request['route_id'] ?? null, FILTER_VALIDATE_INT);
        $orderId = filter_var($request['order_id'] ?? null, FILTER_VALIDATE_INT);
        if ($routeId === false || $routeId === null || $routeId < 1 ||
            $orderId === false || $orderId === null || $orderId < 1) {
            movioRespond(422, ['error' => 'route_id and order_id must be positive integers.']);
        }

        $pdo->beginTransaction();
        $poolService = new RoutePoolService(
            new RoutePoolRepository($pdo),
            $licenceEligibility,
            new VehicleDocumentStorage()
        );
        $poolService->removeOrder((int) $routeId, (int) $orderId, $courierId);
        $pdo->commit();
        movioRespond(200, [
            'route_id' => (int) $routeId,
            'removed_order_id' => (int) $orderId,
        ]);
    }

    if (($request['action'] ?? null) === 'assign_pool' ||
        array_key_exists('order_ids', $request) || array_key_exists('order_id', $request)) {
        movioRespond(403, ['error' => 'Couriers can only access orders assigned to their own routes.']);
    }

    movioRespond(422, ['error' => 'Provide order_id/order_ids or a supported action.']);
} catch (InvalidArgumentException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (OverflowException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load Courier orders.']);
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(409, ['error' => $exception->getMessage()]);
}
