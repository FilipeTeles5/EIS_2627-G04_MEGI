<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/DAL/DashboardRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DashboardService.php';

use Movio\BLL\DashboardService;
use Movio\DAL\DashboardRepository;

// Admin-only analytics: delivery speed, revenue by month, couriers on active routes and fleet by type.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

movioRequireRole('admin');

try {
    $service = new DashboardService(new DashboardRepository(movioDatabase()));
    movioRespond(200, $service->getAdminAnalytics(6));
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load the Admin analytics.']);
}
