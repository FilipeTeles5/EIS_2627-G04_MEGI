<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierRouteMapService;
use Movio\BLL\CourierOrderHistoryService;
use Movio\DAL\CourierOrderHistoryRepository;
use Movio\DAL\CourierRouteMapRepository;
use Movio\Services\EpodStorage;
use Movio\Services\OsrmRouteDistance;
use Movio\Services\OsrmRouteDistanceException;

require_once dirname(__DIR__, 2) . '/src/DAL/CourierRouteMapRepository.php';
require_once dirname(__DIR__, 2) . '/src/DAL/CourierOrderHistoryRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierOrderHistoryService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierInitialLocation.php';
require_once dirname(__DIR__, 2) . '/src/Services/OsrmRouteDistance.php';
require_once dirname(__DIR__, 2) . '/src/Services/EpodStorageException.php';
require_once dirname(__DIR__, 2) . '/src/Services/EpodStorage.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierRouteMapService.php';

// Build the signed-in Courier's road itinerary and include relevant order history.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

$courierId = movioRequireRole('courier');
$routeId = filter_var($_GET['route_id'] ?? null, FILTER_VALIDATE_INT);
if ($routeId === false || $routeId === null || $routeId < 1) {
    movioRespond(422, ['error' => 'route_id must be a positive integer.']);
}

try {
    $pdo = movioDatabase();
    $service = new CourierRouteMapService(
        new CourierRouteMapRepository($pdo),
        new OsrmRouteDistance(),
        new EpodStorage(),
        new CourierOrderHistoryService(new CourierOrderHistoryRepository($pdo))
    );
    movioRespond(200, $service->getItinerary((int) $routeId, $courierId));
} catch (OsrmRouteDistanceException $exception) {
    error_log($exception->getMessage());
    movioRespond(502, [
        'error' => 'Could not calculate the road itinerary because OSRM is unavailable. Please try again.',
    ]);
} catch (InvalidArgumentException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'The route contains invalid stored coordinates.']);
} catch (DomainException $exception) {
    movioRespond(404, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load the route from the database.']);
} catch (RuntimeException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not build the route itinerary.']);
}
