<?php
declare(strict_types=1);

use Movio\BLL\DeliveryProposalWorkflowFactory;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/BLL/DeliveryProposalWorkflowFactory.php';

try {
    $pdo = require dirname(__DIR__) . '/config/database.php';
    $lock = $pdo->query(
        "SELECT GET_LOCK('movio_delivery_proposal_worker', 0)"
    )->fetchColumn();
    if ((int) $lock !== 1) {
        throw new RuntimeException('Another delivery-proposal worker already holds the database lock.');
    }

    $workflow = DeliveryProposalWorkflowFactory::create($pdo);
    $runOnce = in_array('--once', $argv, true);
    $lastRetryAt = 0;

    do {
        try {
            $expired = $workflow->processExpiredProposals();
            if ($expired['created_proposals'] !== [] || $expired['unassigned_order_ids'] !== []) {
                fwrite(STDOUT, json_encode($expired, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
            }

            if ($runOnce || time() - $lastRetryAt >= 30) {
                $retry = $workflow->processAvailableOrders();
                if ($retry['created_proposals'] !== [] || $retry['unassigned_order_ids'] !== []) {
                    fwrite(STDOUT, json_encode($retry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
                }
                $lastRetryAt = time();
            }
        } catch (\Throwable $exception) {
            error_log('Delivery-proposal worker iteration failed: ' . $exception->getMessage());
            if ($runOnce) {
                throw $exception;
            }
        }

        if (!$runOnce) {
            sleep(1);
        }
    } while (!$runOnce);

    $pdo->query("SELECT RELEASE_LOCK('movio_delivery_proposal_worker')");
} catch (\Throwable $exception) {
    fwrite(STDERR, 'Delivery-proposal worker failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
