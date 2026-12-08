<?php
declare(strict_types=1);

use Movio\BLL\DeliveryProposalWorkflowFactory;

require_once dirname(__DIR__) . '/src/BLL/DeliveryProposalWorkflowFactory.php';

$pdo = require dirname(__DIR__) . '/config/database.php';
if (!$pdo instanceof PDO) {
    throw new RuntimeException('The database configuration did not return a PDO connection.');
}

$tableCheck = $pdo->query("SHOW TABLES LIKE 'delivery_proposals'");
if ($tableCheck->fetchColumn() === false) {
    throw new RuntimeException('Import database/schema.sql before running this test.');
}

$clientId = (int) $pdo->query(
    "SELECT user_id FROM users WHERE role = 'client' ORDER BY user_id LIMIT 1"
)->fetchColumn();
$vehicleType = $pdo->query(
    'SELECT type_id, max_weight_kg, max_vol_m3
     FROM vehicle_types
     ORDER BY max_weight_kg DESC, type_id
     LIMIT 1'
)->fetch();
if ($clientId < 1 || $vehicleType === false) {
    throw new RuntimeException('The test requires one Client account and at least one vehicle type.');
}

$documentDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR .
    'movio-wp3-proposals-' . bin2hex(random_bytes(6));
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

    $pdo->beginTransaction();
    try {
        $suffix = bin2hex(random_bytes(6));
        $createCourier = $pdo->prepare(
            'INSERT INTO users
                (username, password_hash, email, name, role, approved_status)
             VALUES
                (:username, :password_hash, :email, :name, \'courier\', \'approved\')'
        );
        $insertVehicle = $pdo->prepare(
            'INSERT INTO vehicles
                (courier_id, type_id, license_plate, model, max_weight_kg, max_vol_m3,
                 insurance_expiry_date, inspection_expiry_date, insurance_expiry_doc,
                 inspection_expiry_doc, approval_status)
             VALUES
                (:courier_id, :type_id, :license_plate, :model, :max_weight_kg, :max_vol_m3,
                 DATE_ADD(CURRENT_DATE, INTERVAL 365 DAY),
                 DATE_ADD(CURRENT_DATE, INTERVAL 365 DAY),
                 :insurance_document, :inspection_document, \'approved\')'
        );
        $insertDrivingLicence = $pdo->prepare(
            'INSERT INTO driving_licences
                (courier_id, licence_number, expiry_date, approval_status)
             VALUES
                (:courier_id, :licence_number, DATE_ADD(CURRENT_DATE, INTERVAL 365 DAY), \'approved\')'
        );
        $insertDrivingLicenceCategory = $pdo->prepare(
            'INSERT INTO driving_licence_categories (licence_id, category)
             VALUES (:licence_id, :category)'
        );
        $insertRoute = $pdo->prepare(
            'INSERT INTO routes (courier_id, vehicle_id, status)
             VALUES (:courier_id, :vehicle_id, \'completed\')'
        );
        $insertHistoryOrder = $pdo->prepare(
            'INSERT INTO orders
                (client_id, route_id, origin_lat, origin_long, dest_lat, dest_long,
                 status, total_price, completed_at)
             VALUES
                (:client_id, :route_id, 41.14, -8.61, :latitude, :longitude,
                 \'completed\', 1.00, CURRENT_TIMESTAMP)'
        );
        $courierIds = [];
        $locations = [
            [41.150000, -8.600000],
            [41.160000, -8.600000],
            [41.180000, -8.600000],
        ];
        foreach ($locations as $index => $location) {
            $createCourier->execute([
                'username' => 'wp3-proposal-' . $suffix . '-' . $index,
                'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                'email' => 'wp3-proposal-' . $suffix . '-' . $index . '@example.test',
                'name' => 'WP3 Proposal Test ' . $index,
            ]);
            $courierId = (int) $pdo->lastInsertId();
            $courierIds[] = $courierId;
            $insertDrivingLicence->execute([
                'courier_id' => $courierId,
                'licence_number' => 'WP3-DEMO-' . strtoupper($suffix) . $index,
            ]);
            $licenceId = (int) $pdo->lastInsertId();
            foreach (['A', 'B', 'C'] as $category) {
                $insertDrivingLicenceCategory->execute([
                    'licence_id' => $licenceId,
                    'category' => $category,
                ]);
            }
            $insertVehicle->execute([
                'courier_id' => $courierId,
                'type_id' => (int) $vehicleType['type_id'],
                'license_plate' => 'W' . strtoupper(substr($suffix, 0, 6)) . $index,
                'model' => 'WP3 proposal fixture',
                'max_weight_kg' => $vehicleType['max_weight_kg'],
                'max_vol_m3' => $vehicleType['max_vol_m3'],
                'insurance_document' => $documentNames[0],
                'inspection_document' => $documentNames[1],
            ]);
            $vehicleId = (int) $pdo->lastInsertId();
            $insertRoute->execute([
                'courier_id' => $courierId,
                'vehicle_id' => $vehicleId,
            ]);
            $insertHistoryOrder->execute([
                'client_id' => $clientId,
                'route_id' => (int) $pdo->lastInsertId(),
                'latitude' => $location[0],
                'longitude' => $location[1],
            ]);
        }

        $createOrder = $pdo->prepare(
            'INSERT INTO orders
                (client_id, route_id, origin_lat, origin_long, dest_lat, dest_long, status, total_price)
             VALUES
                (:client_id, NULL, 41.150000, -8.600000, 41.170000, -8.610000, \'pending\', 10.00)'
        );
        $insertPayment = $pdo->prepare(
            'INSERT INTO payments (order_id, amount, status)
             VALUES (:order_id, 10.00, \'confirmed\')'
        );
        $insertPendingPayment = $pdo->prepare(
            'INSERT INTO payments (order_id, amount, status)
             VALUES (:order_id, 10.00, \'pending\')'
        );
        $insertProduct = $pdo->prepare(
            'INSERT INTO products
                (order_id, description, category, weight_kg, volume_m3)
             VALUES (:order_id, \'WP3 test parcel\', \'Other\', :weight_kg, 0.010)'
        );
        $createOrder->execute(['client_id' => $clientId]);
        $orderId = (int) $pdo->lastInsertId();
        $insertPayment->execute(['order_id' => $orderId]);
        $insertProduct->execute(['order_id' => $orderId, 'weight_kg' => 1.000]);

        $workflow = DeliveryProposalWorkflowFactory::create($pdo);
        $first = $workflow->dispatchNextProposal($orderId);
        if ($first === null || (int) $first['courier_id'] !== $courierIds[0]) {
            throw new RuntimeException('The nearest eligible Courier did not receive the first proposal.');
        }
        $courierProposals = $workflow->getPendingProposalsForCourier($courierIds[0]);
        $listedProposal = $courierProposals[0] ?? null;
        if (
            $listedProposal === null ||
            (int) $listedProposal['proposal_id'] !== (int) $first['proposal_id'] ||
            !is_numeric($listedProposal['expires_at_epoch']) ||
            (int) $listedProposal['expires_at_epoch'] <= time() ||
            $listedProposal['product_descriptions'] !== 'WP3 test parcel'
        ) {
            throw new RuntimeException('The pending proposal list omitted countdown or product details.');
        }
        echo "PASS: Pending Courier proposals include an epoch expiry and product descriptions.\n";

        $wrongCourierRejected = false;
        try {
            $workflow->respondToProposal(
                (int) $first['proposal_id'],
                $courierIds[1],
                'accepted'
            );
        } catch (OutOfBoundsException) {
            $wrongCourierRejected = true;
        }
        if (!$wrongCourierRejected) {
            throw new RuntimeException('A Courier other than the recipient answered the proposal.');
        }
        echo "PASS: Only the addressed Courier can answer a proposal.\n";

        $duplicatePendingRejected = false;
        try {
            $duplicatePending = $pdo->prepare(
                'INSERT INTO delivery_proposals (order_id, courier_id, status)
                 VALUES (:order_id, :courier_id, \'pending\')'
            );
            $duplicatePending->execute([
                'order_id' => $orderId,
                'courier_id' => $courierIds[1],
            ]);
        } catch (PDOException $exception) {
            if ($exception->getCode() !== '23000') {
                throw $exception;
            }
            $duplicatePendingRejected = true;
        }
        if (!$duplicatePendingRejected) {
            throw new RuntimeException('The database allowed two pending proposals for one order.');
        }

        $rejection = $workflow->respondToProposal(
            (int) $first['proposal_id'],
            $courierIds[0],
            'rejected'
        );
        $second = $rejection['next_proposal'];
        if (
            $rejection['proposal']['status'] !== 'rejected' ||
            $second === null ||
            (int) $second['courier_id'] !== $courierIds[1]
        ) {
            throw new RuntimeException('Reject did not persist and offer the order to the next-nearest Courier.');
        }
        $unassignedOrder = $pdo->prepare(
            'SELECT status, route_id FROM orders WHERE order_id = :order_id'
        );
        $unassignedOrder->execute(['order_id' => $orderId]);
        $orderAfterRejection = $unassignedOrder->fetch();
        if (
            $orderAfterRejection === false ||
            $orderAfterRejection['status'] !== 'pending' ||
            $orderAfterRejection['route_id'] !== null
        ) {
            throw new RuntimeException('Reject changed the order or created a Route before acceptance.');
        }
        echo "PASS: Reject records Rejected and offers the next eligible Courier.\n";

        $ageProposal = $pdo->prepare(
            'UPDATE delivery_proposals
             SET created_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 61 SECOND)
             WHERE proposal_id = :proposal_id'
        );
        $ageProposal->execute(['proposal_id' => (int) $second['proposal_id']]);
        $timeout = $workflow->processExpiredProposals();
        $third = $timeout['created_proposals'][0] ?? null;
        if (
            !in_array((int) $orderId, $timeout['expired_order_ids'], true) ||
            $third === null ||
            (int) $third['courier_id'] !== $courierIds[2]
        ) {
            throw new RuntimeException('Timeout did not persist Expired and offer the order to the next Courier.');
        }
        $expiredAcceptanceRejected = false;
        try {
            $workflow->respondToProposal(
                (int) $second['proposal_id'],
                $courierIds[1],
                'accepted'
            );
        } catch (DomainException) {
            $expiredAcceptanceRejected = true;
        }
        if (!$expiredAcceptanceRejected) {
            throw new RuntimeException('A timed-out proposal was accepted.');
        }
        $unassignedOrder->execute(['order_id' => $orderId]);
        $orderAfterTimeout = $unassignedOrder->fetch();
        if (
            $orderAfterTimeout === false ||
            $orderAfterTimeout['status'] !== 'pending' ||
            $orderAfterTimeout['route_id'] !== null
        ) {
            throw new RuntimeException('Timeout changed the order or created a Route before acceptance.');
        }
        echo "PASS: Timeout persists Expired, blocks late acceptance and advances the proposal.\n";

        $pdo->prepare(
            'UPDATE driving_licences
             SET approval_status = :approval_status
             WHERE courier_id = :courier_id'
        )->execute([
            'approval_status' => 'pending',
            'courier_id' => $courierIds[2],
        ]);
        $ineligibleAcceptanceRejected = false;
        try {
            $workflow->respondToProposal(
                (int) $third['proposal_id'],
                $courierIds[2],
                'accepted'
            );
        } catch (DomainException) {
            $ineligibleAcceptanceRejected = true;
        }
        $thirdProposalStatus = $pdo->prepare(
            'SELECT status FROM delivery_proposals WHERE proposal_id = :proposal_id'
        );
        $thirdProposalStatus->execute(['proposal_id' => (int) $third['proposal_id']]);
        if (
            !$ineligibleAcceptanceRejected ||
            $thirdProposalStatus->fetchColumn() !== 'pending'
        ) {
            throw new RuntimeException('Proposal acceptance did not revalidate the changed licence approval.');
        }
        $pdo->prepare(
            'UPDATE driving_licences
             SET approval_status = :approval_status
             WHERE courier_id = :courier_id'
        )->execute([
            'approval_status' => 'approved',
            'courier_id' => $courierIds[2],
        ]);
        echo "PASS: Acceptance revalidates the Courier's current licence approval.\n";

        $acceptance = $workflow->respondToProposal(
            (int) $third['proposal_id'],
            $courierIds[2],
            'accepted'
        );
        if (
            $acceptance['proposal']['status'] !== 'accepted' ||
            (int) ($acceptance['proposal']['assignment']['order_ids'][0] ?? 0) !== $orderId
        ) {
            throw new RuntimeException('Accept did not assign the order through the route-pooling service.');
        }

        $assignedOrderStatement = $pdo->prepare(
            'SELECT order_row.status, order_row.route_id, route.courier_id, route.status AS route_status
             FROM orders AS order_row
             INNER JOIN routes AS route ON route.route_id = order_row.route_id
             WHERE order_row.order_id = :order_id'
        );
        $assignedOrderStatement->execute(['order_id' => $orderId]);
        $assignedOrder = $assignedOrderStatement->fetch();
        if (
            $assignedOrder === false ||
            $assignedOrder['status'] !== 'initiated' ||
            (int) $assignedOrder['courier_id'] !== $courierIds[2] ||
            $assignedOrder['route_status'] !== 'planning'
        ) {
            throw new RuntimeException('Accepted assignment did not update the order and planning Route.');
        }
        $proposalStates = $pdo->prepare(
            'SELECT proposal_id, courier_id, status
             FROM delivery_proposals
             WHERE order_id = :order_id
             ORDER BY proposal_id'
        );
        $proposalStates->execute(['order_id' => $orderId]);
        $states = $proposalStates->fetchAll();
        if (
            array_column($states, 'status') !== ['rejected', 'expired', 'accepted'] ||
            array_map('intval', array_column($states, 'courier_id')) !== $courierIds
        ) {
            throw new RuntimeException('Proposal history repeated a Courier or did not retain the full state sequence.');
        }
        $duplicateAcceptanceRejected = false;
        try {
            $workflow->respondToProposal(
                (int) $third['proposal_id'],
                $courierIds[2],
                'accepted'
            );
        } catch (DomainException) {
            $duplicateAcceptanceRejected = true;
        }
        if (!$duplicateAcceptanceRejected) {
            throw new RuntimeException('An already accepted order was accepted a second time.');
        }
        echo "PASS: Accept assigns one Courier, updates the planning Route and prevents duplicate assignment.\n";

        $createOrder->execute(['client_id' => $clientId]);
        $unassignedOrderId = (int) $pdo->lastInsertId();
        $insertPayment->execute(['order_id' => $unassignedOrderId]);
        $insertProduct->execute([
            'order_id' => $unassignedOrderId,
            'weight_kg' => (float) $vehicleType['max_weight_kg'] + 1.0,
        ]);
        if ($workflow->dispatchNextProposal($unassignedOrderId) !== null) {
            throw new RuntimeException('An order exceeding every eligible vehicle capacity received a proposal.');
        }
        $unassigned = $pdo->prepare(
            'SELECT status, route_id FROM orders WHERE order_id = :order_id'
        );
        $unassigned->execute(['order_id' => $unassignedOrderId]);
        $unassignedOrder = $unassigned->fetch();
        if (
            $unassignedOrder === false ||
            $unassignedOrder['status'] !== 'pending' ||
            $unassignedOrder['route_id'] !== null
        ) {
            throw new RuntimeException('An order without eligible Couriers was assigned instead of remaining available.');
        }
        echo "PASS: No eligible Couriers leaves the paid order pending and unassigned for retry.\n";

        $createOrder->execute(['client_id' => $clientId]);
        $paymentBlockedOrderId = (int) $pdo->lastInsertId();
        $insertPayment->execute(['order_id' => $paymentBlockedOrderId]);
        $insertPendingPayment->execute(['order_id' => $paymentBlockedOrderId]);
        $insertProduct->execute([
            'order_id' => $paymentBlockedOrderId,
            'weight_kg' => 1.000,
        ]);
        if ($workflow->dispatchNextProposal($paymentBlockedOrderId) !== null) {
            throw new RuntimeException('An order with a pending payment attempt received a proposal.');
        }
        echo "PASS: A pending payment attempt keeps the order outside the dispatch queue.\n";

        $pdo->rollBack();
        echo "PASS: Database fixtures and state changes were rolled back.\n";
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($previousDocumentDirectory === false) {
        putenv('VEHICLE_DOCUMENTS_DIR');
    } else {
        putenv('VEHICLE_DOCUMENTS_DIR=' . $previousDocumentDirectory);
    }
    foreach ($documentNames as $documentName) {
        $path = $documentDirectory . DIRECTORY_SEPARATOR . $documentName;
        if (is_file($path) && !unlink($path)) {
            throw new RuntimeException('Could not remove a temporary vehicle document.');
        }
    }
    if (!rmdir($documentDirectory)) {
        throw new RuntimeException('Could not remove temporary vehicle document storage.');
    }
}
