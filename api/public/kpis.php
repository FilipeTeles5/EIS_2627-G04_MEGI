<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/DAL/DashboardRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DashboardService.php';

use Movio\BLL\DashboardService;
use Movio\DAL\DashboardRepository;

// Public endpoint: no session is required because it only returns aggregated counts.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

try {
    $service = new DashboardService(new DashboardRepository(movioDatabase()));
    movioRespond(200, $service->getPublicKpis());
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load the service metrics.']);
}
