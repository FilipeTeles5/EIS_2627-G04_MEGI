<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/DAL/OrderTrackingRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/OrderTrackingService.php';

use Movio\BLL\OrderTrackingService;
use Movio\DAL\OrderTrackingRepository;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

$clientId = movioRequireRole('client');
$rawOrderId = $_GET['order'] ?? null;
if (!is_string($rawOrderId)) {
    movioRespond(422, ['error' => 'A valid order number is required.']);
}
$orderId = filter_var(ltrim(trim($rawOrderId), '#'), FILTER_VALIDATE_INT);
if ($orderId === false || $orderId === null || $orderId < 1) {
    movioRespond(422, ['error' => 'A valid order number is required.']);
}

try {
    $service = new OrderTrackingService(new OrderTrackingRepository(movioDatabase()));
    $order = $service->getOrderForClient($clientId, (int) $orderId);
    if ($order === false) {
        movioRespond(404, ['error' => 'Order not found.']);
    }
    movioRespond(200, $order);
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load tracking details.']);
}
