<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Services/MockGatewayClient.php';
require_once dirname(__DIR__, 2) . '/src/Services/OsrmRouteDistance.php';
require_once dirname(__DIR__, 2) . '/src/Services/PriceCalculator.php';
require_once dirname(__DIR__, 2) . '/src/Services/PricingService.php';
require_once dirname(__DIR__, 2) . '/src/DAL/RtoRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/RtoService.php';

use Movio\BLL\RtoService;
use Movio\DAL\RtoRepository;
use Movio\Services\MockGatewayClient;
use Movio\Services\MockGatewayException;
use Movio\Services\PricingService;

// WP4: start the MockGateway checkout for the extra fee of an order on RTO hold.
// Body: {"incident_id": 1, "resolution": "resume" | "return"}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    movioRespond(405, ['error' => 'Method not allowed. Use POST.']);
}

$clientId = movioRequireRole('client');
$request = movioReadJsonRequest();
$unexpectedFields = array_diff(array_keys($request), ['incident_id', 'resolution']);
if ($unexpectedFields !== []) {
    movioRespond(422, ['error' => 'Only incident_id and resolution are accepted.']);
}
$incidentId = filter_var($request['incident_id'] ?? null, FILTER_VALIDATE_INT);
if ($incidentId === false || $incidentId === null || $incidentId < 1) {
    movioRespond(422, ['error' => 'incident_id must be a positive integer.']);
}
$resolution = $request['resolution'] ?? null;
if (!is_string($resolution)) {
    movioRespond(422, ['error' => 'resolution must be resume or return.']);
}

try {
    $appBaseUrl = getenv('APP_BASE_URL');
    if ($appBaseUrl === false || filter_var($appBaseUrl, FILTER_VALIDATE_URL) === false) {
        throw new RuntimeException('Set APP_BASE_URL to the absolute URL of the Movio site.');
    }
    $gateway = new MockGatewayClient();

    $pdo = movioDatabase();
    $service = new RtoService(new RtoRepository($pdo), new PricingService($pdo));

    // 1. Database step in a short transaction: validate the hold and record a pending payment.
    $pdo->beginTransaction();
    $prepared = $service->prepareExtraPayment((int) $incidentId, $clientId, $resolution);
    $pdo->commit();

    if ($prepared['checkout_url'] !== null) {
        movioRespond(200, [
            'payment_id' => $prepared['payment_id'],
            'checkout_url' => $prepared['checkout_url'],
            'status' => 'pending',
        ]);
    }

    // 2. Gateway step outside the transaction (an external call should not hold row locks).
    $paymentId = $prepared['payment_id'];
    $returnUrl = rtrim($appBaseUrl, '/') . '/api/payments/return.php?movio_payment_id=' . $paymentId;
    try {
        $gatewayPayment = $gateway->startPayment(
            $prepared['amount'],
            'EUR',
            'MOVIO-' . $prepared['order_id'] . '-RTO-' . $incidentId,
            $returnUrl
        );
    } catch (MockGatewayException $exception) {
        $service->failPayment($paymentId);
        throw $exception;
    }
    $service->saveCheckout($paymentId, $gatewayPayment['reference'], $gatewayPayment['checkout_url']);

    movioRespond(201, [
        'payment_id' => $paymentId,
        'checkout_url' => $gatewayPayment['checkout_url'],
        'status' => 'pending',
    ]);
} catch (InvalidArgumentException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (OutOfBoundsException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(404, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (MockGatewayException $exception) {
    error_log($exception->getMessage());
    movioRespond(502, ['error' => 'Could not start a payment with MockGateway.']);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not start the payment.']);
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(503, ['error' => 'Payment service is not configured correctly.']);
}
