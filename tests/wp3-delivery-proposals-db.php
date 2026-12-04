<?php
declare(strict_types=1);

use Movio\BLL\DeliveryProposalService;
use Movio\DAL\DeliveryProposalRepository;

require_once dirname(__DIR__) . '/src/DAL/DeliveryProposalRepository.php';
require_once dirname(__DIR__) . '/src/BLL/DeliveryProposalService.php';

$pdo = require dirname(__DIR__) . '/config/database.php';
if (!$pdo instanceof PDO) {
    throw new RuntimeException('The database configuration did not return a PDO connection.');
}

$tableCheck = $pdo->query("SHOW TABLES LIKE 'delivery_proposals'");
if ($tableCheck->fetchColumn() === false) {
    throw new RuntimeException('Run database/migrations/003_create_delivery_proposals.sql before this test.');
}

$orderId = $pdo->query(
    'SELECT order_id FROM courier_available_orders ORDER BY order_id LIMIT 1'
)->fetchColumn();
$ineligibleOrderId = $pdo->query(
    'SELECT order_row.order_id
     FROM orders AS order_row
     LEFT JOIN courier_available_orders AS eligible ON eligible.order_id = order_row.order_id
     WHERE eligible.order_id IS NULL
     ORDER BY order_row.order_id
     LIMIT 1'
)->fetchColumn();
$courierStatement = $pdo->prepare(
    'SELECT user_id
     FROM users
     WHERE role = :role
       AND approved_status = :approved_status
     ORDER BY user_id
     LIMIT 2'
);
$courierStatement->execute([
    'role' => 'courier',
    'approved_status' => 'approved',
]);
$courierIds = array_map('intval', $courierStatement->fetchAll(PDO::FETCH_COLUMN));
if ($orderId === false || count($courierIds) < 2) {
    throw new RuntimeException(
        'The test requires one paid, pending, unassigned order and two approved Courier accounts.'
    );
}

$orderId = (int) $orderId;
$pdo->beginTransaction();
try {
    $service = new DeliveryProposalService($pdo, new DeliveryProposalRepository($pdo));
    if ($ineligibleOrderId !== false) {
        $ineligibleOrderRejected = false;
        try {
            $service->createProposal((int) $ineligibleOrderId, $courierIds[0]);
        } catch (DomainException) {
            $ineligibleOrderRejected = true;
        }
        if (!$ineligibleOrderRejected) {
            throw new RuntimeException('An unpaid, assigned or non-pending order received a proposal.');
        }
    }

    $first = $service->createProposal($orderId, $courierIds[0]);
    $createdAt = strtotime($first['created_at']);
    $expiresAt = strtotime($first['expires_at']);
    if ($first['status'] !== 'pending' || $createdAt === false || $expiresAt - $createdAt !== 60) {
        throw new RuntimeException('A new proposal must be pending and expire exactly 60 seconds after creation.');
    }

    $duplicateRejected = false;
    try {
        $service->createProposal($orderId, $courierIds[1]);
    } catch (DomainException) {
        $duplicateRejected = true;
    }
    if (!$duplicateRejected) {
        throw new RuntimeException('A second pending proposal for the same order was accepted.');
    }

    $databaseDuplicateRejected = false;
    try {
        $duplicateInsert = $pdo->prepare(
            'INSERT INTO delivery_proposals (order_id, courier_id, status)
             VALUES (:order_id, :courier_id, :status)'
        );
        $duplicateInsert->execute([
            'order_id' => $orderId,
            'courier_id' => $courierIds[1],
            'status' => 'pending',
        ]);
    } catch (PDOException $exception) {
        if ($exception->getCode() !== '23000') {
            throw $exception;
        }
        $databaseDuplicateRejected = true;
    }
    if (!$databaseDuplicateRejected) {
        throw new RuntimeException('The database unique index allowed a duplicate pending proposal.');
    }

    $wrongCourierRejected = false;
    try {
        $service->respondToProposal((int) $first['proposal_id'], $courierIds[1], 'accepted');
    } catch (OutOfBoundsException) {
        $wrongCourierRejected = true;
    }
    if (!$wrongCourierRejected) {
        throw new RuntimeException('A different Courier was allowed to answer the proposal.');
    }

    $ageProposal = $pdo->prepare(
        'UPDATE delivery_proposals
         SET created_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 61 SECOND)
         WHERE proposal_id = :proposal_id'
    );
    $ageProposal->execute(['proposal_id' => (int) $first['proposal_id']]);
    $expiredResponseRejected = false;
    try {
        $service->respondToProposal((int) $first['proposal_id'], $courierIds[0], 'accepted');
    } catch (DomainException) {
        $expiredResponseRejected = true;
    }
    if (!$expiredResponseRejected) {
        throw new RuntimeException('An expired proposal was accepted.');
    }
    $expiredProposals = $service->getProposalsForOrder($orderId);
    if (($expiredProposals[0]['status'] ?? null) !== 'expired') {
        throw new RuntimeException('A proposal past its response window was not persisted as expired.');
    }

    $second = $service->createProposal($orderId, $courierIds[1]);
    $rejected = $service->respondToProposal(
        (int) $second['proposal_id'],
        $courierIds[1],
        'rejected'
    );
    if ($rejected['status'] !== 'rejected') {
        throw new RuntimeException('A Courier rejection was not persisted.');
    }

    $third = $service->createProposal($orderId, $courierIds[0]);
    $accepted = $service->respondToProposal(
        (int) $third['proposal_id'],
        $courierIds[0],
        'accepted'
    );
    if ($accepted['status'] !== 'accepted') {
        throw new RuntimeException('A Courier acceptance was not persisted.');
    }

    $proposals = $service->getProposalsForOrder($orderId);
    if (array_column($proposals, 'status') !== ['expired', 'rejected', 'accepted']) {
        throw new RuntimeException('Sequential proposals did not retain their complete state history.');
    }
    if ($service->getCourierIdsAlreadyProposed($orderId) !== $courierIds) {
        throw new RuntimeException('The service did not return all Couriers previously proposed for this order.');
    }

    $orderStatement = $pdo->prepare(
        'SELECT status, route_id FROM orders WHERE order_id = :order_id'
    );
    $orderStatement->execute(['order_id' => $orderId]);
    $order = $orderStatement->fetch();
    if ($order === false || $order['status'] !== 'pending' || $order['route_id'] !== null) {
        throw new RuntimeException('Recording acceptance must not assign or change the order in this phase.');
    }

    $acceptedBlocksAnotherProposal = false;
    try {
        $service->createProposal($orderId, $courierIds[1]);
    } catch (DomainException) {
        $acceptedBlocksAnotherProposal = true;
    }
    if (!$acceptedBlocksAnotherProposal) {
        throw new RuntimeException('A new proposal was allowed after one had already been accepted.');
    }

    echo "PASS: proposal persistence, expiry, sequential history, ownership, duplicate protection, and acceptance state.\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
