<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Services/OsrmRouteDistance.php';
require_once dirname(__DIR__, 2) . '/src/Services/PriceCalculator.php';
require_once dirname(__DIR__, 2) . '/src/Services/PricingService.php';
require_once dirname(__DIR__, 2) . '/src/DAL/RtoRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/RtoService.php';

use Movio\BLL\RtoService;
use Movio\DAL\RtoRepository;
use Movio\Services\OsrmRouteDistanceException;
use Movio\Services\PricingService;

// WP4: a Courier submits the real weight of an Initiated or In Progress order.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    movioRespond(405, ['error' => 'Method not allowed. Use POST.']);
}

$courierId = movioRequireRole('courier');
$request = movioReadJsonRequest();

$unexpectedFields = array_diff(array_keys($request), ['order_id', 'actual_weight_kg']);
if ($unexpectedFields !== []) {
    movioRespond(422, ['error' => 'Only order_id and actual_weight_kg are accepted.']);
}
$orderId = filter_var($request['order_id'] ?? null, FILTER_VALIDATE_INT);
if ($orderId === false || $orderId === null || $orderId < 1) {
    movioRespond(422, ['error' => 'order_id must be a positive integer.']);
}
try {
    $actualWeightKg = movioReadNumber($request, 'actual_weight_kg', 0.001);
} catch (InvalidArgumentException $exception) {
    movioRespond(422, ['error' => 'actual_weight_kg must be a number greater than 0.']);
}

try {
    $pdo = movioDatabase();
    $service = new RtoService(new RtoRepository($pdo), new PricingService($pdo));
    // One transaction: weight, incident, status and log are saved together or not at all.
    $pdo->beginTransaction();
    $result = $service->reweigh((int) $orderId, $courierId, $actualWeightKg);
    $pdo->commit();
    movioRespond(200, $result);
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
} catch (OsrmRouteDistanceException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(502, ['error' => 'Could not calculate the route distance. Try again shortly.']);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not save the weight.']);
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Pricing service is not configured correctly.']);
}
