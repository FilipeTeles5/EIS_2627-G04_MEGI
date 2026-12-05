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
use Movio\Services\PricingService;

// WP4: the signed-in Client sees why their orders are on RTO hold and how much is due.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

$clientId = movioRequireRole('client');

try {
    $pdo = movioDatabase();
    $service = new RtoService(new RtoRepository($pdo), new PricingService($pdo));
    movioRespond(200, $service->getClientHolds($clientId));
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load your orders on hold.']);
}
