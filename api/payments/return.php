<?php
declare(strict_types=1);

use Movio\BLL\RtoService;
use Movio\BLL\DeliveryProposalWorkflowFactory;
use Movio\DAL\RtoRepository;
use Movio\Services\MockGatewayClient;
use Movio\Services\MockGatewayException;
use Movio\Services\PricingService;

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Services/MockGatewayClient.php';
// WP4: an extra RTO payment also releases the order from RTO hold.
require_once dirname(__DIR__, 2) . '/src/Services/OsrmRouteDistance.php';
require_once dirname(__DIR__, 2) . '/src/Services/PriceCalculator.php';
require_once dirname(__DIR__, 2) . '/src/Services/PricingService.php';
require_once dirname(__DIR__, 2) . '/src/DAL/RtoRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/RtoService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DeliveryProposalWorkflowFactory.php';

// Verify an owned payment with MockGateway and update its local status before returning.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

$clientId = movioRequireRole('client');
$jsonResponse = ($_GET['format'] ?? '') === 'json';
$paymentId = filter_var($_GET['movio_payment_id'] ?? null, FILTER_VALIDATE_INT);
if ($paymentId === false || $paymentId === null || $paymentId < 1) {
    movioRespond(422, ['error' => 'movio_payment_id must be a positive integer.']);
}

$appBaseUrl = getenv('APP_BASE_URL');
if ($appBaseUrl === false || filter_var($appBaseUrl, FILTER_VALIDATE_URL) === false) {
    error_log('Set APP_BASE_URL to the absolute URL of the Movio site.');
    movioRespond(503, ['error' => 'Payment return is not configured.']);
}
$returnUrlParts = parse_url($appBaseUrl);
if (!in_array($returnUrlParts['scheme'] ?? null, ['http', 'https'], true)) {
    error_log('APP_BASE_URL must use HTTP or HTTPS.');
    movioRespond(503, ['error' => 'Payment return is not configured.']);
}

$finish = static function (string $paymentStatus) use ($appBaseUrl, $jsonResponse, $paymentId): void {
    if ($jsonResponse) {
        movioRespond(200, ['payment_id' => $paymentId, 'status' => $paymentStatus]);
    }
    $target = rtrim($appBaseUrl, '/') . '/client-orders.html?payment=' . rawurlencode($paymentStatus);
    header('Location: ' . $target, true, 303);
    exit;
};

try {
    // Restrict verification to this Client's payment and avoid reprocessing final statuses.
    $pdo = movioDatabase();
    $paymentStatement = $pdo->prepare(
        'SELECT p.payment_id, p.order_id, p.amount, p.currency, p.status, p.gateway_reference,
                p.rto_incident_id, o.client_id
         FROM payments AS p
         JOIN orders AS o ON o.order_id = p.order_id
         WHERE p.payment_id = :payment_id AND o.client_id = :client_id'
    );
    $paymentStatement->execute(['payment_id' => $paymentId, 'client_id' => $clientId]);
    $payment = $paymentStatement->fetch();
    if ($payment === false) {
        movioRespond(404, ['error' => 'Payment not found.']);
    }
    if ($payment['status'] === 'confirmed') {
        $finish('confirmed');
    }
    if ($payment['status'] !== 'pending' || !is_string($payment['gateway_reference'])
        || $payment['gateway_reference'] === '') {
        $finish($payment['status']);
    }

    // Trust only the gateway's server-side verification, not the browser redirect parameters.
    $gateway = new MockGatewayClient();
    $verification = $gateway->verifyPayment(
        $payment['gateway_reference'],
        (float) $payment['amount'],
        (string) $payment['currency']
    );
    $gatewayStatus = strtolower(trim($verification['txn_status']));
    // Translate provider status names into the application's payment states.
    $statusMap = [
        'success' => 'confirmed',
        'succeeded' => 'confirmed',
        'paid' => 'confirmed',
        'failed' => 'failed',
        'declined' => 'failed',
        'canceled' => 'cancelled',
        'cancelled' => 'cancelled',
        'pending' => 'pending',
        'processing' => 'pending',
    ];
    if (!isset($statusMap[$gatewayStatus])) {
        throw new MockGatewayException('MockGateway returned an unsupported payment status.');
    }
    $localStatus = $statusMap[$gatewayStatus];

    // WP4: for an extra RTO payment, the payment update and the order release are one transaction.
    $isRtoPayment = $payment['rto_incident_id'] !== null;
    if ($isRtoPayment) {
        $pdo->beginTransaction();
    }

    $updateStatement = $pdo->prepare(
        'UPDATE payments
         SET status = :status, completed_at = :completed_at
         WHERE payment_id = :payment_id AND status = :pending_status'
    );
    $updateStatement->execute([
        'status' => $localStatus,
        'completed_at' => $localStatus === 'pending' ? null : date('Y-m-d H:i:s'),
        'payment_id' => $paymentId,
        'pending_status' => 'pending',
    ]);

    if ($localStatus === 'confirmed') {
        if ($isRtoPayment) {
            if ($updateStatement->rowCount() === 1) {
                $rtoService = new RtoService(new RtoRepository($pdo), new PricingService($pdo));
                $rtoService->resolvePaidIncident((int) $payment['rto_incident_id'], $clientId);
            }
        } else {
            try {
                DeliveryProposalWorkflowFactory::create($pdo)->dispatchNextProposal(
                    (int) $payment['order_id']
                );
            } catch (Throwable $exception) {
                error_log('Payment was confirmed but initial delivery-proposal dispatch failed: ' .
                    $exception->getMessage());
            }
        }
    }

    if ($isRtoPayment) {
        $pdo->commit();
    }

    $finish($localStatus);
} catch (MockGatewayException $exception) {
    error_log($exception->getMessage());
    if ($jsonResponse) {
        movioRespond(502, ['error' => 'Could not verify the payment.']);
    }
    $finish('verification_error');
} catch (DomainException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(409, ['error' => 'The order is no longer on hold.']);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not verify the payment.']);
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    if ($jsonResponse) {
        movioRespond(503, ['error' => 'Payment verification is not configured correctly.']);
    }
    $finish('verification_error');
}
