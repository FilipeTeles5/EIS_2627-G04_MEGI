<?php
declare(strict_types=1);

use Movio\BLL\CourierProximityService;
use Movio\BLL\CourierRouteLifecycleService;
use Movio\BLL\CourierVehicleService;
use Movio\BLL\DrivingLicenceVehicleEligibilityService;
use Movio\DAL\CourierOrderHistoryRepository;
use Movio\DAL\CourierProximityRepository;
use Movio\DAL\CourierRouteLifecycleRepository;
use Movio\DAL\CourierVehicleRepository;
use Movio\DAL\DrivingLicenceVehicleEligibilityRepository;
use Movio\Services\VehicleDocumentStorage;

require_once dirname(__DIR__) . '/src/DAL/CourierOrderHistoryRepository.php';
require_once dirname(__DIR__) . '/src/DAL/CourierProximityRepository.php';
require_once dirname(__DIR__) . '/src/DAL/CourierRouteLifecycleRepository.php';
require_once dirname(__DIR__) . '/src/DAL/CourierVehicleRepository.php';
require_once dirname(__DIR__) . '/src/DAL/DrivingLicenceVehicleEligibilityRepository.php';
require_once dirname(__DIR__) . '/src/BLL/CourierRouteMapService.php';
require_once dirname(__DIR__) . '/src/BLL/CourierOrderHistoryService.php';
require_once dirname(__DIR__) . '/src/BLL/CourierVehicleService.php';
require_once dirname(__DIR__) . '/src/BLL/DrivingLicenceVehicleEligibilityService.php';
require_once dirname(__DIR__) . '/src/BLL/RoutePoolService.php';
require_once dirname(__DIR__) . '/src/BLL/VehicleDocumentPolicy.php';
require_once dirname(__DIR__) . '/src/BLL/CourierProximityService.php';
require_once dirname(__DIR__) . '/src/BLL/CourierRouteLifecycleService.php';
require_once dirname(__DIR__) . '/src/DAL/RoutePoolRepository.php';
require_once dirname(__DIR__) . '/src/Services/EpodStorageException.php';
require_once dirname(__DIR__) . '/src/Services/EpodStorage.php';
require_once dirname(__DIR__) . '/src/Services/VehicleDocumentStorage.php';

$pdo = require dirname(__DIR__) . '/config/database.php';
if (!$pdo instanceof PDO) {
    throw new RuntimeException('The database configuration did not return a PDO connection.');
}

// Use private temporary document fixtures and restore the environment after the test.
$documentDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR .
    'movio-wp3-proximity-' . bin2hex(random_bytes(6));
if (!mkdir($documentDirectory, 0700, true)) {
    throw new RuntimeException('Could not create temporary vehicle document storage.');
}
$previousDocumentDirectory = getenv('VEHICLE_DOCUMENTS_DIR');
$documentNames = [
    hash('sha256', random_bytes(32)) . '.pdf',
    hash('sha256', random_bytes(32)) . '.pdf',
];
$pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
try {
    foreach ($documentNames as $documentName) {
        if (file_put_contents($documentDirectory . DIRECTORY_SEPARATOR . $documentName, $pdf) === false) {
            throw new RuntimeException('Could not create temporary vehicle documents.');
        }
    }
    putenv('VEHICLE_DOCUMENTS_DIR=' . $documentDirectory);

    $availableOrder = $pdo->query(
        'SELECT available.order_id, available.origin_lat, available.origin_long
         FROM courier_available_orders AS available
         WHERE NOT EXISTS (
             SELECT 1 FROM delivery_proposals AS proposal
             WHERE proposal.order_id = available.order_id
         )
         ORDER BY available.order_id
         LIMIT 1'
    )->fetch();
    $historyRepository = new CourierOrderHistoryRepository($pdo);
    $historicalCouriers = $historyRepository->getLastCompletedDeliveriesForApprovedCouriers();
    $courierIds = array_map(
        static fn(array $row): int => (int) $row['courier_id'],
        array_slice($historicalCouriers, 0, 2)
    );
    $clientId = (int) $pdo->query(
        'SELECT user_id FROM users WHERE role = \'client\' ORDER BY user_id LIMIT 1'
    )->fetchColumn();
    $pendingCourierId = (int) $pdo->query(
        'SELECT user_id FROM users
         WHERE role = \'courier\' AND approved_status = \'pending\'
         ORDER BY user_id LIMIT 1'
    )->fetchColumn();
    $courierWithoutLocationId = (int) $pdo->query(
        'SELECT courier.user_id
         FROM users AS courier
         WHERE courier.role = \'courier\'
           AND courier.approved_status = \'approved\'
           AND NOT EXISTS (
               SELECT 1
               FROM routes AS assigned_route
               INNER JOIN orders AS completed ON completed.route_id = assigned_route.route_id
               WHERE assigned_route.courier_id = courier.user_id
                 AND completed.status = \'completed\'
                 AND completed.completed_at IS NOT NULL
           )
         ORDER BY courier.user_id
         LIMIT 1'
    )->fetchColumn();
    $vehicleTypes = [];
    foreach ($pdo->query(
        'SELECT type_id
         FROM vehicle_types
         WHERE type_name IN (\'Bike\', \'Van\')
         ORDER BY type_id'
    )->fetchAll(PDO::FETCH_COLUMN) as $typeId) {
        $vehicleTypes[] = (int) $typeId;
    }
    if (
        $availableOrder === false ||
        count($courierIds) !== 2 ||
        $clientId < 1 ||
        $pendingCourierId < 1 ||
        $courierWithoutLocationId === false ||
        count($vehicleTypes) !== 2
    ) {
        throw new RuntimeException(
            'The test requires a paid unassigned order, two approved Couriers with completed deliveries, ' .
            'a pending Courier, an approved Courier without a completed delivery, and Bike/Van types.'
        );
    }

    $orderId = (int) $availableOrder['order_id'];
    $originLatitude = (string) $availableOrder['origin_lat'];
    $originLongitude = (string) $availableOrder['origin_long'];
    $knownDestinations = [];
    foreach ($pdo->query(
        'SELECT DISTINCT dest_lat, dest_long FROM orders ORDER BY dest_lat, dest_long'
    ) as $destination) {
        $knownDestinations[] = [
            'latitude' => (string) $destination['dest_lat'],
            'longitude' => (string) $destination['dest_long'],
        ];
    }
    $existingCoordinates = [];
    foreach (array_slice($historicalCouriers, 0, 2) as $historicalCourier) {
        $existingCoordinates[] = [
            'latitude' => (string) $historicalCourier['latitude'],
            'longitude' => (string) $historicalCourier['longitude'],
        ];
    }
    $thirdDestination = null;
    foreach ($knownDestinations as $destination) {
        if (
            $destination['latitude'] !== $originLatitude ||
            $destination['longitude'] !== $originLongitude
        ) {
            $alreadyUsed = false;
            foreach ($existingCoordinates as $existingCoordinate) {
                if ($destination === $existingCoordinate) {
                    $alreadyUsed = true;
                    break;
                }
            }
            if (!$alreadyUsed) {
                $thirdDestination = $destination;
                break;
            }
        }
    }
    if ($thirdDestination === null) {
        throw new RuntimeException('The database has no third distinct stored delivery destination for testing.');
    }
    $bikeTypeId = $vehicleTypes[0];
    $vanTypeId = $vehicleTypes[1];
    $courierWithoutLocationId = (int) $courierWithoutLocationId;
    $suffix = bin2hex(random_bytes(5));

    // Run generated fixture data inside a transaction so it can be rolled back.
    $pdo->beginTransaction();
    try {
        $courierIdsSql = implode(',', array_map('intval', $courierIds));
        $pdo->exec(
            'UPDATE routes SET status = \'completed\'
             WHERE courier_id IN (' . $courierIdsSql . ') AND status = \'active\''
        );

        $insertVehicle = $pdo->prepare(
            'INSERT INTO vehicles
                (courier_id, type_id, license_plate, model, max_weight_kg, max_vol_m3,
                 insurance_expiry_date, inspection_expiry_date, insurance_expiry_doc,
                 inspection_expiry_doc, approval_status)
             SELECT :courier_id, vehicle_types.type_id, :license_plate, :model,
                    vehicle_types.max_weight_kg, vehicle_types.max_vol_m3,
                    DATE_ADD(CURRENT_DATE, INTERVAL 365 DAY),
                    DATE_ADD(CURRENT_DATE, INTERVAL 365 DAY),
                    :insurance_document, :inspection_document, \'approved\'
             FROM vehicle_types
             WHERE vehicle_types.type_id = :type_id'
        );
        $createVehicle = static function (
            int $courierId,
            int $typeId,
            string $plateSuffix
        ) use ($insertVehicle, $suffix, $documentNames, $pdo): int {
            $insertVehicle->execute([
                'courier_id' => $courierId,
                'license_plate' => 'WP3-' . $suffix . $plateSuffix,
                'model' => 'WP3 transaction fixture',
                'insurance_document' => $documentNames[0],
                'inspection_document' => $documentNames[1],
                'type_id' => $typeId,
            ]);
            if ($insertVehicle->rowCount() !== 1) {
                throw new RuntimeException('Could not create a temporary approved vehicle.');
            }
            return (int) $pdo->lastInsertId();
        };

        $existingVehicleIds = [];
        foreach ($courierIds as $index => $courierId) {
            $existingVehicleIds[] = $createVehicle($courierId, $bikeTypeId, 'E' . $index);
        }
        $pendingVehicleId = $createVehicle($pendingCourierId, $bikeTypeId, 'P');
        $unlocatedVehicleId = $createVehicle($courierWithoutLocationId, $bikeTypeId, 'N');

        $createUser = $pdo->prepare(
            'INSERT INTO users
                (username, password_hash, email, name, role, approved_status)
             VALUES
                (:username, :password_hash, :email, :name, \'courier\', \'approved\')'
        );
        $createUser->execute([
            'username' => 'wp3-proximity-' . $suffix,
            'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'email' => 'wp3-proximity-' . $suffix . '@example.test',
            'name' => 'WP3 Proximity Fixture',
        ]);
        $testCourierId = (int) $pdo->lastInsertId();
        $testVehicleId = $createVehicle($testCourierId, $vanTypeId, 'T');
        $createUser->execute([
            'username' => 'wp3-initial-location-' . $suffix,
            'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'email' => 'wp3-initial-location-' . $suffix . '@example.test',
            'name' => 'WP3 Initial Location Fixture',
        ]);
        $initialLocationCourierId = (int) $pdo->lastInsertId();
        $initialLocationVehicleId = $createVehicle($initialLocationCourierId, $bikeTypeId, 'I');
        $insertLicence = $pdo->prepare(
            'INSERT INTO driving_licences (courier_id, licence_number, expiry_date, approval_status)
             VALUES (:courier_id, :licence_number, DATE_ADD(CURRENT_DATE, INTERVAL 365 DAY), \'approved\')'
        );
        $insertCategory = $pdo->prepare(
            'INSERT INTO driving_licence_categories (licence_id, category)
             VALUES (:licence_id, :category)'
        );
        $addVanLicence = static function (int $courierId, string $suffix) use (
            $insertLicence,
            $insertCategory,
            $pdo
        ): void {
            $insertLicence->execute([
                'courier_id' => $courierId,
                'licence_number' => 'WP3-DEMO-' . $suffix,
            ]);
            $insertCategory->execute([
                'licence_id' => (int) $pdo->lastInsertId(),
                'category' => 'B',
            ]);
        };
        $addVanLicence($testCourierId, $suffix . 'T');

        $createUser->execute([
            'username' => 'wp3-invalid-docs-' . $suffix,
            'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'email' => 'wp3-invalid-docs-' . $suffix . '@example.test',
            'name' => 'WP3 Invalid Documents Fixture',
        ]);
        $invalidDocsCourierId = (int) $pdo->lastInsertId();
        $addVanLicence($invalidDocsCourierId, $suffix . 'X');
        $invalidVehicle = $pdo->prepare(
            'INSERT INTO vehicles
                (courier_id, type_id, license_plate, model, max_weight_kg, max_vol_m3,
                 insurance_expiry_date, inspection_expiry_date, insurance_expiry_doc,
                 inspection_expiry_doc, approval_status)
             SELECT :courier_id, vehicle_types.type_id, :license_plate, :model,
                    vehicle_types.max_weight_kg, vehicle_types.max_vol_m3,
                    DATE_ADD(CURRENT_DATE, INTERVAL 365 DAY),
                    DATE_ADD(CURRENT_DATE, INTERVAL 365 DAY),
                    \'invalid-insurance.pdf\', \'invalid-inspection.pdf\', \'approved\'
             FROM vehicle_types
             WHERE vehicle_types.type_id = :type_id'
        );
        $invalidVehicle->execute([
            'courier_id' => $invalidDocsCourierId,
            'license_plate' => 'WP3-' . $suffix . 'X',
            'model' => 'WP3 invalid documents fixture',
            'type_id' => $vanTypeId,
        ]);
        $invalidVehicleId = (int) $pdo->lastInsertId();

        $createRoute = $pdo->prepare(
            'INSERT INTO routes (courier_id, vehicle_id, status)
             VALUES (:courier_id, :vehicle_id, :status)'
        );
        $createRoute->execute([
            'courier_id' => $testCourierId,
            'vehicle_id' => $testVehicleId,
            'status' => 'completed',
        ]);
        $completedRouteId = (int) $pdo->lastInsertId();
        $createOrder = $pdo->prepare(
            'INSERT INTO orders
                (client_id, route_id, origin_lat, origin_long, dest_lat, dest_long,
                 status, total_price, completed_at)
             VALUES
                (:client_id, :route_id, :origin_lat, :origin_long, :dest_lat, :dest_long,
                 :status, :total_price, :completed_at)'
        );
        $createOrder->execute([
            'client_id' => $clientId,
            'route_id' => $completedRouteId,
            'origin_lat' => $originLatitude,
            'origin_long' => $originLongitude,
            'dest_lat' => $thirdDestination['latitude'],
            'dest_long' => $thirdDestination['longitude'],
            'status' => 'completed',
            'total_price' => '0.00',
            'completed_at' => date('Y-m-d H:i:s'),
        ]);

        $createRoute->execute([
            'courier_id' => $invalidDocsCourierId,
            'vehicle_id' => $invalidVehicleId,
            'status' => 'completed',
        ]);
        $invalidDocsRouteId = (int) $pdo->lastInsertId();
        $createOrder->execute([
            'client_id' => $clientId,
            'route_id' => $invalidDocsRouteId,
            'origin_lat' => $originLatitude,
            'origin_long' => $originLongitude,
            'dest_lat' => $originLatitude,
            'dest_long' => $originLongitude,
            'status' => 'completed',
            'total_price' => '0.00',
            'completed_at' => date('Y-m-d H:i:s'),
        ]);

        $createUser->execute([
            'username' => 'wp3-no-licence-van-' . $suffix,
            'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'email' => 'wp3-no-licence-van-' . $suffix . '@example.test',
            'name' => 'WP3 No Licence Van Fixture',
        ]);
        $noLicenceVanCourierId = (int) $pdo->lastInsertId();
        $noLicenceVanId = $createVehicle($noLicenceVanCourierId, $vanTypeId, 'U');
        $createRoute->execute([
            'courier_id' => $noLicenceVanCourierId,
            'vehicle_id' => $noLicenceVanId,
            'status' => 'completed',
        ]);
        $createOrder->execute([
            'client_id' => $clientId,
            'route_id' => (int) $pdo->lastInsertId(),
            'origin_lat' => $originLatitude,
            'origin_long' => $originLongitude,
            'dest_lat' => $originLatitude,
            'dest_long' => $originLongitude,
            'status' => 'completed',
            'total_price' => '0.00',
            'completed_at' => date('Y-m-d H:i:s'),
        ]);
        $createRoute->execute([
            'courier_id' => $noLicenceVanCourierId,
            'vehicle_id' => $noLicenceVanId,
            'status' => 'planning',
        ]);
        $ineligibleRouteId = (int) $pdo->lastInsertId();
        $lifecycleService = new CourierRouteLifecycleService(
            new CourierRouteLifecycleRepository($pdo),
            new \Movio\Services\EpodStorage(),
            new DrivingLicenceVehicleEligibilityService(
                new DrivingLicenceVehicleEligibilityRepository($pdo)
            ),
            new VehicleDocumentStorage()
        );
        $ineligibleRouteStartRejected = false;
        try {
            $lifecycleService->transition(
                'start_route',
                $ineligibleRouteId,
                null,
                $noLicenceVanCourierId
            );
        } catch (DomainException) {
            $ineligibleRouteStartRejected = true;
        }
        $routeStatusStatement = $pdo->prepare(
            'SELECT status FROM routes WHERE route_id = :route_id'
        );
        $routeStatusStatement->execute(['route_id' => $ineligibleRouteId]);
        if (
            !$ineligibleRouteStartRejected ||
            $routeStatusStatement->fetchColumn() !== 'planning'
        ) {
            throw new RuntimeException('An ineligible motorized vehicle started or changed its route.');
        }
        echo "PASS: A Courier without a licence cannot start a route with a Van.\n";

        $createRoute->execute([
            'courier_id' => $testCourierId,
            'vehicle_id' => $testVehicleId,
            'status' => 'planning',
        ]);
        $planningRouteId = (int) $pdo->lastInsertId();
        $createRoute->execute([
            'courier_id' => $courierIds[0],
            'vehicle_id' => $existingVehicleIds[0],
            'status' => 'planning',
        ]);
        $limitedRouteId = (int) $pdo->lastInsertId();

        $createLoadOrder = $pdo->prepare(
            'INSERT INTO orders
                (client_id, route_id, origin_lat, origin_long, dest_lat, dest_long,
                 status, total_price)
             VALUES
                (:client_id, :route_id, :origin_lat, :origin_long, :dest_lat, :dest_long,
                 \'initiated\', 1.00)'
        );
        $createLoadOrder->execute([
            'client_id' => $clientId,
            'route_id' => $limitedRouteId,
            'origin_lat' => $originLatitude,
            'origin_long' => $originLongitude,
            'dest_lat' => $originLatitude,
            'dest_long' => $originLongitude,
        ]);
        $loadOrderId = (int) $pdo->lastInsertId();

        // Check courier approval, location sources, and nearest-courier selection.
        $historyRows = $historyRepository->getLastCompletedDeliveriesForApprovedCouriers();
        $historyIds = array_map(
            static fn(array $row): int => (int) $row['courier_id'],
            $historyRows
        );
        if (
            in_array($pendingCourierId, $historyIds, true) ||
            in_array($courierWithoutLocationId, $historyIds, true) ||
            !in_array($testCourierId, $historyIds, true) ||
            !in_array($invalidDocsCourierId, $historyIds, true)
        ) {
            throw new RuntimeException('Approval or missing-location filters returned unexpected Couriers.');
        }

        $service = new CourierProximityService(
            new CourierProximityRepository($pdo),
            $historyRepository,
            new CourierVehicleService(
                new CourierVehicleRepository($pdo),
                new DrivingLicenceVehicleEligibilityService(
                    new DrivingLicenceVehicleEligibilityRepository($pdo)
                ),
                new VehicleDocumentStorage()
            )
        );
        $nearest = $service->findClosestCourier($orderId);
        $firstCourierLocation = null;
        foreach ($historyRows as $historyRow) {
            if ((int) $historyRow['courier_id'] === $courierIds[0]) {
                $firstCourierLocation = $historyRow;
                break;
            }
        }
        if ($firstCourierLocation === null) {
            throw new RuntimeException('The first existing Courier location was not found.');
        }
        $expectedInitialDistance = \Movio\BLL\CourierRouteMapService::greatCircleDistance(
            [(float) $originLatitude, (float) $originLongitude],
            [(float) $firstCourierLocation['latitude'], (float) $firstCourierLocation['longitude']]
        );
        if (
            $nearest === null ||
            $nearest['courier_id'] !== $courierIds[0] ||
            $nearest['distance_km'] !== round($expectedInitialDistance, 3) ||
            $nearest['route_id'] !== $limitedRouteId ||
            $nearest['vehicle_id'] !== $existingVehicleIds[0]
        ) {
            throw new RuntimeException('The nearest of three distinct eligible delivery locations was not selected.');
        }

        $startingLatitude = (float) $originLatitude;
        $startingLongitude = (float) $originLongitude;
        $saveInitialLocation = $pdo->prepare(
            'UPDATE users
             SET initial_latitude = :latitude, initial_longitude = :longitude
             WHERE user_id = :courier_id'
        );
        $saveInitialLocation->execute([
            'latitude' => $startingLatitude,
            'longitude' => $startingLongitude,
            'courier_id' => $initialLocationCourierId,
        ]);
        $locationCandidates = $historyRepository->getLastKnownLocationsForApprovedCouriers();
        $initialLocationFound = false;
        $insertLocationProbeProposal = $pdo->prepare(
            'INSERT INTO delivery_proposals (order_id, courier_id, created_at, status)
             VALUES (:order_id, :courier_id, :created_at, \'rejected\')'
        );
        foreach ($locationCandidates as $locationCandidate) {
            $candidateCourierId = (int) $locationCandidate['courier_id'];
            if ($candidateCourierId === $initialLocationCourierId) {
                $initialLocationFound = $locationCandidate['location_source'] === 'initial';
                continue;
            }
            $insertLocationProbeProposal->execute([
                'order_id' => $orderId,
                'courier_id' => $candidateCourierId,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
        if (!$initialLocationFound) {
            throw new RuntimeException('An approved Courier with a starting location was not included in dispatch candidates.');
        }

        $initialSelection = $service->findClosestCourier($orderId);
        if (
            $initialSelection === null ||
            $initialSelection['courier_id'] !== $initialLocationCourierId ||
            $initialSelection['distance_km'] !== round(
                \Movio\BLL\CourierRouteMapService::greatCircleDistance(
                    [(float) $originLatitude, (float) $originLongitude],
                    [$startingLatitude, $startingLongitude]
                ),
                3
            ) ||
            $initialSelection['vehicle_id'] !== $initialLocationVehicleId ||
            $initialSelection['location']['source'] !== 'initial' ||
            $initialSelection['location']['order_id'] !== null ||
            $initialSelection['location']['completed_at'] !== null
        ) {
            throw new RuntimeException('Dispatch did not use an eligible Courier starting location.');
        }
        $deleteLocationProbeProposal = $pdo->prepare(
            'DELETE FROM delivery_proposals
             WHERE order_id = :order_id AND courier_id = :courier_id'
        );
        foreach ($locationCandidates as $locationCandidate) {
            $candidateCourierId = (int) $locationCandidate['courier_id'];
            if ($candidateCourierId !== $initialLocationCourierId) {
                $deleteLocationProbeProposal->execute([
                    'order_id' => $orderId,
                    'courier_id' => $candidateCourierId,
                ]);
            }
        }
        $saveInitialLocation->execute([
            'latitude' => null,
            'longitude' => null,
            'courier_id' => $initialLocationCourierId,
        ]);

        // Check how proposal history and route state exclude couriers from dispatch.
        $insertProposal = $pdo->prepare(
            'INSERT INTO delivery_proposals (order_id, courier_id, created_at, status)
             VALUES (:order_id, :courier_id, :created_at, :status)'
        );
        $insertProposal->execute([
            'order_id' => $orderId,
            'courier_id' => $courierIds[0],
            'created_at' => date('Y-m-d H:i:s'),
            'status' => 'rejected',
        ]);
        $afterRejection = $service->findClosestCourier($orderId);
        if ($afterRejection === null || $afterRejection['courier_id'] !== $testCourierId) {
            throw new RuntimeException('A Courier who rejected a proposal was selected again.');
        }

        $pdo->prepare(
            'DELETE FROM delivery_proposals
             WHERE order_id = :order_id AND courier_id = :courier_id AND status = :status'
        )->execute([
            'order_id' => $orderId,
            'courier_id' => $courierIds[0],
            'status' => 'rejected',
        ]);
        // Verify route pooling uses measured weight and declared volume when checking capacity.
        $candidateLoad = (new CourierProximityRepository($pdo))->getOrderLoad($orderId);
        $limitedVehicleStatement = $pdo->prepare(
            'SELECT vehicle_types.max_weight_kg, vehicle_types.max_vol_m3
             FROM vehicles
             INNER JOIN vehicle_types ON vehicle_types.type_id = vehicles.type_id
             WHERE vehicles.vehicle_id = :vehicle_id'
        );
        $limitedVehicleStatement->execute(['vehicle_id' => $existingVehicleIds[0]]);
        $limitedVehicle = $limitedVehicleStatement->fetch();
        if ($limitedVehicle === false) {
            throw new RuntimeException('The limited fixture vehicle was not found.');
        }
        $declaredRouteWeight = round(
            max(0.0, (float) $limitedVehicle['max_weight_kg'] - (float) $candidateLoad['weight_kg']),
            3
        );
        $declaredRouteVolume = round(
            max(0.0, (float) $limitedVehicle['max_vol_m3'] - (float) $candidateLoad['volume_m3']),
            3
        );
        $loadProduct = $pdo->prepare(
            'INSERT INTO products (order_id, description, category, weight_kg, volume_m3)
             VALUES (:order_id, \'WP3 route capacity fixture\', \'Other\', :weight_kg, :volume_m3)'
        );
        $loadProduct->execute([
            'order_id' => $loadOrderId,
            'weight_kg' => $declaredRouteWeight,
            'volume_m3' => $declaredRouteVolume,
        ]);
        $measuredRouteWeight = $declaredRouteWeight + 0.001;
        $saveMeasuredWeight = $pdo->prepare(
            'UPDATE orders SET actual_weight_kg = :actual_weight_kg WHERE order_id = :order_id'
        );
        $saveMeasuredWeight->execute([
            'actual_weight_kg' => $measuredRouteWeight,
            'order_id' => $loadOrderId,
        ]);
        $measuredCapacity = (new CourierRouteLifecycleRepository($pdo))
            ->getRouteCapacityForUpdate($limitedRouteId);
        if (
            abs($measuredCapacity['weight_kg'] - $measuredRouteWeight) > 0.0001 ||
            abs($measuredCapacity['volume_m3'] - $declaredRouteVolume) > 0.0001
        ) {
            throw new RuntimeException('Route capacity did not use measured weight and declared volume.');
        }
        $afterCapacity = $service->findClosestCourier($orderId);
        if (
            $afterCapacity === null ||
            $afterCapacity['courier_id'] !== $testCourierId ||
            $afterCapacity['route_id'] !== $planningRouteId ||
            $afterCapacity['vehicle_id'] !== $testVehicleId
        ) {
            throw new RuntimeException('The selector did not preserve feasible Route pooling after capacity checks.');
        }

        $insertProposal->execute([
            'order_id' => $orderId,
            'courier_id' => $testCourierId,
            'created_at' => date('Y-m-d H:i:s'),
            'status' => 'rejected',
        ]);
        $afterSecondRejection = $service->findClosestCourier($orderId);
        if ($afterSecondRejection === null || $afterSecondRejection['courier_id'] !== $courierIds[1]) {
            throw new RuntimeException('A Courier who rejected a proposal was selected again.');
        }

        $createRoute->execute([
            'courier_id' => $courierIds[1],
            'vehicle_id' => $existingVehicleIds[1],
            'status' => 'active',
        ]);
        $activeRouteId = (int) $pdo->lastInsertId();
        $withActiveRoute = $service->findClosestCourier($orderId);
        if ($withActiveRoute !== null) {
            throw new RuntimeException('A Courier with an active Route was selected for another dispatch.');
        }
        $pdo->prepare('UPDATE routes SET status = \'completed\' WHERE route_id = :route_id')
            ->execute(['route_id' => $activeRouteId]);

        $insertProposal->execute([
            'order_id' => $orderId,
            'courier_id' => $courierIds[1],
            'created_at' => date('Y-m-d H:i:s', time() - 61),
            'status' => 'expired',
        ]);
        if ($service->findClosestCourier($orderId) !== null) {
            throw new RuntimeException('A Courier with an expired proposal was reused.');
        }

        $insertProposal->execute([
            'order_id' => $orderId,
            'courier_id' => $courierIds[1],
            'created_at' => date('Y-m-d H:i:s'),
            'status' => 'pending',
        ]);
        if ($service->findClosestCourier($orderId) !== null) {
            throw new RuntimeException('A pending proposal did not block a duplicate dispatch selection.');
        }
        $pdo->prepare(
            'UPDATE delivery_proposals
             SET status = :accepted_status
             WHERE order_id = :order_id AND courier_id = :courier_id
               AND status = :pending_status'
        )->execute([
            'accepted_status' => 'accepted',
            'order_id' => $orderId,
            'courier_id' => $courierIds[1],
            'pending_status' => 'pending',
        ]);
        if ($service->findClosestCourier($orderId) !== null) {
            throw new RuntimeException('An accepted proposal did not block another dispatch selection.');
        }

        $unavailableOrderId = $pdo->query(
            'SELECT order_row.order_id
             FROM orders AS order_row
             WHERE NOT EXISTS (
                 SELECT 1 FROM courier_available_orders AS available
                 WHERE available.order_id = order_row.order_id
             )
             ORDER BY order_row.order_id LIMIT 1'
        )->fetchColumn();
        if ($unavailableOrderId !== false && $service->findClosestCourier((int) $unavailableOrderId) !== null) {
            throw new RuntimeException('An order without confirmed payment or dispatch availability was selected.');
        }

        // Report the combined allocation scenarios after every assertion succeeds.
        echo 'PASS: nearest-distance selection, approval/location/document filters, proposal history, ' .
            'route pooling, route capacity, and dispatch eligibility.' . PHP_EOL;
        echo 'Courier ' . $courierIds[0] . ' selected first at ' .
            number_format($nearest['distance_km'], 3, '.', '') . ' km for order ' . $orderId . '.' . PHP_EOL;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
// Restore the document-storage environment and remove temporary files after rollback.
} finally {
    if ($previousDocumentDirectory === false) {
        putenv('VEHICLE_DOCUMENTS_DIR');
    } else {
        putenv('VEHICLE_DOCUMENTS_DIR=' . $previousDocumentDirectory);
    }
    foreach ($documentNames as $documentName) {
        $documentPath = $documentDirectory . DIRECTORY_SEPARATOR . $documentName;
        if (is_file($documentPath)) {
            unlink($documentPath);
        }
    }
    if (is_dir($documentDirectory)) {
        rmdir($documentDirectory);
    }
}
