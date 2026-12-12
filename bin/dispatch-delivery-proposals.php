<?php
declare(strict_types=1);

use Movio\BLL\DeliveryProposalWorkflowFactory;

// Keep this background worker unavailable to HTTP requests.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/BLL/DeliveryProposalWorkflowFactory.php';

try {
    $pdo = require dirname(__DIR__) . '/config/database.php';
    // Acquire a database advisory lock to prevent concurrent dispatch workers.
    $lock = $pdo->query(
        "SELECT GET_LOCK('movio_delivery_proposal_worker', 0)"
    )->fetchColumn();
    if ((int) $lock !== 1) {
        throw new RuntimeException('Another delivery-proposal worker already holds the database lock.');
    }

    $workflow = DeliveryProposalWorkflowFactory::create($pdo);
    // Run one pass with --once; otherwise repeat dispatch checks every ten seconds.
    $runOnce = in_array('--once', $argv, true);

    do {
        try {
            $result = $workflow->processAvailableOrders();
            if ($result['created_proposals'] !== [] || $result['unassigned_order_ids'] !== []) {
                fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
            }
        } catch (\Throwable $exception) {
            error_log('Delivery-proposal worker iteration failed: ' . $exception->getMessage());
            if ($runOnce) {
                throw $exception;
            }
        }

        if (!$runOnce) {
            sleep(10);
        }
    } while (!$runOnce);

    $pdo->query("SELECT RELEASE_LOCK('movio_delivery_proposal_worker')");
} catch (\Throwable $exception) {
    fwrite(STDERR, 'Delivery-proposal worker failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
