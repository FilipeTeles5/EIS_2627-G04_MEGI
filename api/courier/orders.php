<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierVehicleService;
use Movio\BLL\RoutePoolService;
use Movio\DAL\CourierVehicleRepository;
use Movio\DAL\RoutePoolRepository;

require_once dirname(__DIR__, 2) . '/src/DAL/CourierVehicleRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierVehicleService.php';
require_once dirname(__DIR__, 2) . '/src/DAL/RoutePoolRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/RoutePoolService.php';

// List paid orders eligible for Couriers and assign a selected order transactionally.
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or POST.']);
}
$courierId = movioRequireRole('courier');

function movioCourierVehicle(
    PDO $pdo,
    int $courierId,
    ?int $vehicleId = null,
    bool $forUpdate = false
): array|false
{
    // Find an approved vehicle belonging to this Courier, optionally locking it for assignment.
    $sql = 'SELECT vehicles.vehicle_id, vehicles.model, vehicles.license_plate,
                   vehicles.approval_status,
                   vehicle_types.type_name,
                   vehicle_types.max_weight_kg AS max_weight_kg,
                   vehicle_types.max_vol_m3 AS max_vol_m3
            FROM vehicles
            INNER JOIN vehicle_types
                ON vehicle_types.type_id = vehicles.type_id
            WHERE vehicles.courier_id = :courier_id
              AND vehicles.approval_status = :approval_status';
    $parameters = ['courier_id' => $courierId, 'approval_status' => 'approved'];
    if ($vehicleId !== null) {
        $sql .= ' AND vehicles.vehicle_id = :vehicle_id';
        $parameters['vehicle_id'] = $vehicleId;
    }
    $sql .= ' ORDER BY vehicle_id LIMIT 1';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    return $statement->fetch();
}

try {
    $pdo = movioDatabase();

    if ($method === 'GET') {
        // Build the Courier dashboard and list only orders with confirmed payments.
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
        $planningRoutes = array_filter($routes, static fn(array $route): bool => $route['status'] === 'planning');
        $currentRoute = $routes[0] ?? null;
        $currentRouteOrderCount = 0;
        if ($currentRoute !== null) {
            $routeOrderCountStatement = $pdo->prepare(
                'SELECT COUNT(*) FROM orders WHERE route_id = :route_id'
            );
            $routeOrderCountStatement->execute(['route_id' => $currentRoute['route_id']]);
            $currentRouteOrderCount = (int) $routeOrderCountStatement->fetchColumn();
        }

        $vehicleCountStatement = $pdo->prepare(
            'SELECT COUNT(*) FROM vehicles
             WHERE courier_id = :courier_id AND approval_status = :approval_status'
        );
        $vehicleCountStatement->execute([
            'courier_id' => $courierId,
            'approval_status' => 'approved',
        ]);
        $approvedVehicleCount = (int) $vehicleCountStatement->fetchColumn();

        $completedOrderCountStatement = $pdo->prepare(
            'SELECT COUNT(*)
             FROM orders AS completed
             INNER JOIN routes AS assigned_route ON assigned_route.route_id = completed.route_id
             WHERE assigned_route.courier_id = :courier_id AND completed.status = :status'
        );
        $completedOrderCountStatement->execute([
            'courier_id' => $courierId,
            'status' => 'completed',
        ]);
        $completedOrderCount = (int) $completedOrderCountStatement->fetchColumn();

        $vehicle = $currentRoute !== null
            ? movioCourierVehicle($pdo, $courierId, (int) $currentRoute['vehicle_id'])
            : movioCourierVehicle($pdo, $courierId);
        $vehicleService = new CourierVehicleService(new CourierVehicleRepository($pdo));
        $approvedVehicles = $vehicleService->getApprovedVehicles($courierId);
        $blockReason = null;
        if (count($activeRoutes) > 0) {
            $blockReason = 'active_route';
        } elseif (count($planningRoutes) > 1) {
            $blockReason = 'multiple_planning_routes';
        } elseif ($vehicle === false) {
            $blockReason = 'no_approved_vehicle';
        }

        $ordersStatement = $pdo->prepare(
            'SELECT available.order_id, available.created_at, available.total_price,
                    CONCAT(available.origin_lat, \', \', available.origin_long) AS pickup,
                    CONCAT(available.dest_lat, \', \', available.dest_long) AS destination,
                    client.name AS client_name
             FROM courier_available_orders AS available
             INNER JOIN users AS client ON client.user_id = available.client_id
             ORDER BY available.created_at, available.order_id'
        );
        $ordersStatement->execute();
        $orders = [];
        $orderIndexes = [];
        while ($row = $ordersStatement->fetch()) {
            $orderId = (int) $row['order_id'];
            $orderIndexes[(string) $orderId] = count($orders);
            $orders[] = [
                'id' => $orderId,
                'created_at' => $row['created_at'],
                'totalPrice' => $row['total_price'],
                'pickup' => $row['pickup'],
                'destination' => $row['destination'],
                'clientName' => $row['client_name'],
                'paymentStatus' => 'confirmed',
                'products' => [],
            ];
        }

        $productStatement = $pdo->prepare(
            'SELECT product.order_id, product.description, product.category,
                    product.weight_kg, product.volume_m3
             FROM products AS product
             INNER JOIN courier_available_orders AS available
                 ON available.order_id = product.order_id
             ORDER BY product.product_id'
        );
        $productStatement->execute();
        while ($product = $productStatement->fetch()) {
            $orderKey = (string) $product['order_id'];
            if (isset($orderIndexes[$orderKey])) {
                $orders[$orderIndexes[$orderKey]]['products'][] = [
                    'description' => $product['description'],
                    'category' => $product['category'],
                    'weight_kg' => $product['weight_kg'],
                    'volume_m3' => $product['volume_m3'],
                ];
            }
        }

        $routeDetails = null;
        $routeOrders = [];
        $routeCanStart = false;
        $routeStartBlockReason = null;
        if ($currentRoute !== null) {
            $routeOrderStatement = $pdo->prepare(
                'SELECT assigned.order_id, assigned.status, assigned.created_at,
                        COALESCE(SUM(product.weight_kg), 0) AS order_weight_kg,
                        COALESCE(SUM(product.volume_m3), 0) AS order_volume_m3
                 FROM orders AS assigned
                 LEFT JOIN products AS product ON product.order_id = assigned.order_id
                 WHERE assigned.route_id = :route_id
                 GROUP BY assigned.order_id, assigned.status, assigned.created_at
                 ORDER BY assigned.order_id'
            );
            $routeOrderStatement->execute(['route_id' => (int) $currentRoute['route_id']]);
            $routeOrders = array_map(static fn(array $routeOrder): array => [
                'order_id' => (int) $routeOrder['order_id'],
                'status' => $routeOrder['status'],
                'created_at' => $routeOrder['created_at'],
                'weight_kg' => $routeOrder['order_weight_kg'],
                'volume_m3' => $routeOrder['order_volume_m3'],
            ], $routeOrderStatement->fetchAll());

            $routeCapacityStatement = $pdo->prepare(
                'SELECT COALESCE(SUM(product.weight_kg), 0) AS weight_kg,
                        COALESCE(SUM(product.volume_m3), 0) AS volume_m3
                 FROM orders AS assigned
                 INNER JOIN products AS product ON product.order_id = assigned.order_id
                 WHERE assigned.route_id = :route_id'
            );
            $routeCapacityStatement->execute(['route_id' => (int) $currentRoute['route_id']]);
            $routeCapacity = $routeCapacityStatement->fetch();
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
                            ? 'An approved route vehicle is required.'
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
            'can_assign' => $blockReason === null,
            'assignment_block_reason' => $blockReason,
        ]);
    }

    // Lock and validate the order, payment, route, and vehicle before assigning the order.
    $request = movioReadJsonRequest();
    if (($request['action'] ?? null) === 'set_route_vehicle') {
        $routeId = filter_var($request['route_id'] ?? null, FILTER_VALIDATE_INT);
        $vehicleId = filter_var($request['vehicle_id'] ?? null, FILTER_VALIDATE_INT);
        if ($routeId === false || $routeId === null || $routeId < 1 ||
            $vehicleId === false || $vehicleId === null || $vehicleId < 1) {
            movioRespond(422, ['error' => 'route_id and vehicle_id must be positive integers.']);
        }

        $pdo->beginTransaction();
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

        $vehicleService = new CourierVehicleService(new CourierVehicleRepository($pdo));
        $vehicle = $vehicleService->getApprovedVehicle($courierId, (int) $vehicleId);
        if ($vehicle === false) {
            $pdo->rollBack();
            movioRespond(409, ['error' => 'Select an approved vehicle belonging to this Courier.']);
        }

        $capacityStatement = $pdo->prepare(
            'SELECT COALESCE(SUM(product.weight_kg), 0) AS weight_kg,
                    COALESCE(SUM(product.volume_m3), 0) AS volume_m3
             FROM orders AS assigned
             INNER JOIN products AS product ON product.order_id = assigned.order_id
             WHERE assigned.route_id = :route_id'
        );
        $capacityStatement->execute(['route_id' => $routeId]);
        $routeCapacity = $capacityStatement->fetch();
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
        $poolService = new RoutePoolService(new RoutePoolRepository($pdo));
        $poolService->removeOrder((int) $routeId, (int) $orderId, $courierId);
        $pdo->commit();
        movioRespond(200, [
            'route_id' => (int) $routeId,
            'removed_order_id' => (int) $orderId,
        ]);
    }

    if (($request['action'] ?? null) === 'assign_pool' || array_key_exists('order_ids', $request) ||
        array_key_exists('order_id', $request)) {
        $poolService = new RoutePoolService(new RoutePoolRepository($pdo));
        if (array_key_exists('order_ids', $request)) {
            $orderIds = $poolService->normalizeOrderIds($request);
        } elseif (array_key_exists('order_id', $request)) {
            $singleOrderId = filter_var($request['order_id'], FILTER_VALIDATE_INT);
            if ($singleOrderId === false || $singleOrderId === null || $singleOrderId < 1) {
                movioRespond(422, ['error' => 'order_id must be a positive integer.']);
            }
            $orderIds = [(int) $singleOrderId];
        } else {
            movioRespond(422, ['error' => 'Provide order_ids or order_id.']);
        }

        $vehicleId = filter_var($request['vehicle_id'] ?? null, FILTER_VALIDATE_INT);
        if ($vehicleId === false || $vehicleId === null || $vehicleId < 1) {
            movioRespond(422, ['error' => 'vehicle_id must be a positive integer.']);
        }

        $pdo->beginTransaction();
        $result = $poolService->validateAndAssign($orderIds, $courierId, (int) $vehicleId);
        $pdo->commit();
        movioRespond(200, [
            'order_ids' => $result['order_ids'],
            'order_id' => count($result['order_ids']) === 1 ? $result['order_ids'][0] : null,
            'route_id' => $result['route_id'],
            'status' => 'initiated',
            'route_created' => $result['route_created'],
            'vehicle' => [
                'vehicle_id' => (int) $result['vehicle']['vehicle_id'],
                'model' => $result['vehicle']['model'],
                'license_plate' => $result['vehicle']['license_plate'],
                'type_name' => $result['vehicle']['type_name'],
                'max_weight_kg' => $result['vehicle']['max_weight_kg'],
                'max_vol_m3' => $result['vehicle']['max_vol_m3'],
            ],
        ]);
    }

    $orderId = filter_var($request['order_id'] ?? null, FILTER_VALIDATE_INT);
    if ($orderId === false || $orderId === null || $orderId < 1) {
        movioRespond(422, ['error' => 'order_id must be a positive integer.']);
    }
    $requestedVehicleId = null;
    if (array_key_exists('vehicle_id', $request)) {
        $requestedVehicleId = filter_var($request['vehicle_id'], FILTER_VALIDATE_INT);
        if ($requestedVehicleId === false || $requestedVehicleId === null || $requestedVehicleId < 1) {
            movioRespond(422, ['error' => 'vehicle_id must be a positive integer.']);
        }
    }

    $pdo->beginTransaction();
    $courierStatement = $pdo->prepare(
        'SELECT user_id
         FROM users
         WHERE user_id = :user_id AND role = :role AND approved_status = :approved_status
         FOR UPDATE'
    );
    $courierStatement->execute([
        'user_id' => $courierId,
        'role' => 'courier',
        'approved_status' => 'approved',
    ]);
    if ($courierStatement->fetchColumn() === false) {
        $pdo->rollBack();
        movioRespond(403, ['error' => 'An approved Courier account is required.']);
    }

    $orderStatement = $pdo->prepare(
        'SELECT order_id, status, route_id
         FROM orders
         WHERE order_id = :order_id
         FOR UPDATE'
    );
    $orderStatement->execute(['order_id' => $orderId]);
    $order = $orderStatement->fetch();
    if ($order === false) {
        $pdo->rollBack();
        movioRespond(404, ['error' => 'Order not found.']);
    }
    if ($order['status'] !== 'pending' || $order['route_id'] !== null) {
        $pdo->rollBack();
        movioRespond(409, ['error' => 'Only unassigned pending orders can be assigned.']);
    }

    $paymentStatement = $pdo->prepare(
        'SELECT payment_id
         FROM payments
         WHERE order_id = :order_id AND status = :status
         LIMIT 1
         FOR UPDATE'
    );
    $paymentStatement->execute(['order_id' => $orderId, 'status' => 'confirmed']);
    if ($paymentStatement->fetchColumn() === false) {
        $pdo->rollBack();
        movioRespond(409, ['error' => 'Only orders with a confirmed payment can be assigned.']);
    }

    $routeStatement = $pdo->prepare(
        'SELECT route_id, status, vehicle_id
         FROM routes
         WHERE courier_id = :courier_id AND status IN (:planning_status, :active_status)
         ORDER BY route_id DESC
         FOR UPDATE'
    );
    $routeStatement->execute([
        'courier_id' => $courierId,
        'planning_status' => 'planning',
        'active_status' => 'active',
    ]);
    $routes = $routeStatement->fetchAll();
    $activeRoutes = array_filter($routes, static fn(array $route): bool => $route['status'] === 'active');
    $planningRoutes = array_filter($routes, static fn(array $route): bool => $route['status'] === 'planning');
    if (count($activeRoutes) > 0) {
        $pdo->rollBack();
        movioRespond(409, ['error' => 'Finish the active route before assigning new orders.']);
    }
    if (count($planningRoutes) > 1) {
        $pdo->rollBack();
        movioRespond(409, ['error' => 'More than one route is being prepared. Contact an Admin.']);
    }

    $routeCreated = false;
    if (count($planningRoutes) === 1) {
        $route = reset($planningRoutes);
        $routeId = (int) $route['route_id'];
        $selectedVehicleId = $requestedVehicleId !== null
            ? (int) $requestedVehicleId
            : (int) $route['vehicle_id'];
        $vehicle = movioCourierVehicle($pdo, $courierId, $selectedVehicleId, true);
        if ($vehicle === false) {
            $pdo->rollBack();
            movioRespond(409, ['error' => 'The route does not have an approved vehicle.']);
        }
        if ($requestedVehicleId !== null && $selectedVehicleId !== (int) $route['vehicle_id']) {
            $capacityStatement = $pdo->prepare(
                'SELECT COALESCE(SUM(product.weight_kg), 0) AS weight_kg,
                        COALESCE(SUM(product.volume_m3), 0) AS volume_m3
                 FROM orders AS assigned
                 INNER JOIN products AS product ON product.order_id = assigned.order_id
                 WHERE assigned.route_id = :route_id'
            );
            $capacityStatement->execute(['route_id' => $routeId]);
            $existingRouteCapacity = $capacityStatement->fetch();
            if (
                (float) $existingRouteCapacity['weight_kg'] > (float) $vehicle['max_weight_kg']
                || (float) $existingRouteCapacity['volume_m3'] > (float) $vehicle['max_vol_m3']
            ) {
                $pdo->rollBack();
                movioRespond(409, ['error' => 'The route exceeds the selected vehicle capacity.']);
            }
            $updateRouteVehicle = $pdo->prepare(
                'UPDATE routes SET vehicle_id = :vehicle_id
                 WHERE route_id = :route_id AND courier_id = :courier_id AND status = :status'
            );
            $updateRouteVehicle->execute([
                'vehicle_id' => $selectedVehicleId,
                'route_id' => $routeId,
                'courier_id' => $courierId,
                'status' => 'planning',
            ]);
        }
    } else {
        $vehicle = movioCourierVehicle(
            $pdo,
            $courierId,
            $requestedVehicleId !== null ? (int) $requestedVehicleId : null,
            true
        );
        if ($vehicle === false) {
            $pdo->rollBack();
            movioRespond(409, ['error' => 'An approved vehicle is required before assigning orders.']);
        }
        $routeInsert = $pdo->prepare(
            'INSERT INTO routes (courier_id, vehicle_id, status)
             VALUES (:courier_id, :vehicle_id, :status)'
        );
        $routeInsert->execute([
            'courier_id' => $courierId,
            'vehicle_id' => $vehicle['vehicle_id'],
            'status' => 'planning',
        ]);
        $routeId = (int) $pdo->lastInsertId();
        $routeCreated = true;
    }

    $capacityStatement = $pdo->prepare(
        'SELECT COALESCE(SUM(product.weight_kg), 0) AS weight_kg,
                COALESCE(SUM(product.volume_m3), 0) AS volume_m3
         FROM orders AS assigned
         INNER JOIN products AS product ON product.order_id = assigned.order_id
         WHERE assigned.route_id = :route_id'
    );
    $capacityStatement->execute(['route_id' => $routeId]);
    $routeCapacity = $capacityStatement->fetch();

    $orderProductsStatement = $pdo->prepare(
        'SELECT COALESCE(SUM(weight_kg), 0) AS weight_kg,
                COALESCE(SUM(volume_m3), 0) AS volume_m3
         FROM products
         WHERE order_id = :order_id'
    );
    $orderProductsStatement->execute(['order_id' => $orderId]);
    $orderCapacity = $orderProductsStatement->fetch();
    if (
        (float) $routeCapacity['weight_kg'] + (float) $orderCapacity['weight_kg'] > (float) $vehicle['max_weight_kg']
        || (float) $routeCapacity['volume_m3'] + (float) $orderCapacity['volume_m3'] > (float) $vehicle['max_vol_m3']
    ) {
        $pdo->rollBack();
        movioRespond(409, ['error' => 'The order exceeds the remaining capacity of the route vehicle.']);
    }

    $updateOrder = $pdo->prepare(
        'UPDATE orders
         SET route_id = :route_id, status = :status
         WHERE order_id = :order_id AND route_id IS NULL AND status = :pending_status'
    );
    $updateOrder->execute([
        'route_id' => $routeId,
        'status' => 'initiated',
        'order_id' => $orderId,
        'pending_status' => 'pending',
    ]);
    if ($updateOrder->rowCount() !== 1) {
        $pdo->rollBack();
        movioRespond(409, ['error' => 'The order is no longer available. Refresh the list and try again.']);
    }

    $logStatement = $pdo->prepare(
        'INSERT INTO order_status_log (order_id, changed_by_user_id, status_name)
         VALUES (:order_id, :courier_id, :status_name)'
    );
    $logStatement->execute([
        'order_id' => $orderId,
        'courier_id' => $courierId,
        'status_name' => 'initiated',
    ]);
    $pdo->commit();

    movioRespond(200, [
        'order_id' => (int) $orderId,
        'route_id' => $routeId,
        'status' => 'initiated',
        'route_created' => $routeCreated,
        'vehicle' => [
            'vehicle_id' => (int) $vehicle['vehicle_id'],
            'model' => $vehicle['model'],
            'license_plate' => $vehicle['license_plate'],
        ],
    ]);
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
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load or assign Courier orders.']);
}
