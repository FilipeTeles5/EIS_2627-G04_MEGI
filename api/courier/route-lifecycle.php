<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierRouteLifecycleService;
use Movio\BLL\CourierRouteMapService;
use Movio\BLL\CourierOrderHistoryService;
use Movio\BLL\DrivingLicenceVehicleEligibilityService;
use Movio\DAL\CourierOrderHistoryRepository;
use Movio\DAL\CourierRouteLifecycleRepository;
use Movio\DAL\CourierRouteMapRepository;
use Movio\DAL\DrivingLicenceVehicleEligibilityRepository;
use Movio\Services\EpodStorage;
use Movio\Services\OsrmRouteDistance;

require_once dirname(__DIR__, 2) . '/src/DAL/CourierRouteLifecycleRepository.php';
require_once dirname(__DIR__, 2) . '/src/DAL/CourierRouteMapRepository.php';
require_once dirname(__DIR__, 2) . '/src/DAL/CourierOrderHistoryRepository.php';
require_once dirname(__DIR__, 2) . '/src/DAL/DrivingLicenceVehicleEligibilityRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/RoutePoolService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierRouteLifecycleService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DrivingLicenceVehicleEligibilityService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/VehicleDocumentPolicy.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierRouteMapService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierOrderHistoryService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierInitialLocation.php';
require_once dirname(__DIR__, 2) . '/src/Services/OsrmRouteDistance.php';
require_once dirname(__DIR__, 2) . '/src/Services/EpodStorageException.php';
require_once dirname(__DIR__, 2) . '/src/Services/EpodStorage.php';
require_once dirname(__DIR__, 2) . '/src/Services/VehicleDocumentStorage.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DeliveryProposalWorkflowFactory.php';

// Return route progress on GET and apply Courier route/order transitions on POST.
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or POST.']);
}

$courierId = movioRequireRole('courier');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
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
        movioRespond(200, $service->getProgress((int) $routeId, $courierId));
    } catch (DomainException $exception) {
        movioRespond(404, ['error' => $exception->getMessage()]);
    } catch (InvalidArgumentException $exception) {
        error_log($exception->getMessage());
        movioRespond(500, ['error' => 'The route contains invalid stored coordinates.']);
    } catch (PDOException $exception) {
        error_log($exception->getMessage());
        movioRespond(500, ['error' => 'Could not load route progress.']);
    } catch (RuntimeException $exception) {
        error_log($exception->getMessage());
        movioRespond(500, ['error' => 'Could not load route progress.']);
    }
}

$request = movioReadJsonRequest();
$action = $request['action'] ?? null;
$atPickupLocation = $request['at_pickup_location'] ?? false;
$routeId = filter_var($request['route_id'] ?? null, FILTER_VALIDATE_INT);
$orderId = array_key_exists('order_id', $request)
    ? filter_var($request['order_id'], FILTER_VALIDATE_INT)
    : null;

if (!is_string($action) || $action === '') {
    movioRespond(422, ['error' => 'action is required.']);
}
if ($action === 'release_order_for_reassignment' && !is_bool($atPickupLocation)) {
    movioRespond(422, ['error' => 'at_pickup_location must be a boolean confirmation.']);
}
if ($routeId === false || $routeId === null || $routeId < 1) {
    movioRespond(422, ['error' => 'route_id must be a positive integer.']);
}
if ($orderId === false || ($orderId !== null && $orderId < 1)) {
    movioRespond(422, ['error' => 'order_id must be a positive integer.']);
}

try {
    $pdo = movioDatabase();
    $service = new CourierRouteLifecycleService(
        new CourierRouteLifecycleRepository($pdo),
        new EpodStorage(),
        new DrivingLicenceVehicleEligibilityService(
            new DrivingLicenceVehicleEligibilityRepository($pdo)
        ),
        null,
        new CourierOrderHistoryService(new CourierOrderHistoryRepository($pdo))
    );
    $pdo->beginTransaction();
    // Apply the requested route transition inside the database transaction.
    $result = $service->transition(
        $action,
        (int) $routeId,
        $orderId === null ? null : (int) $orderId,
        $courierId,
        $atPickupLocation === true
    );
    $pdo->commit();
    // Dispatch the next proposal only after the route transition has committed.
    if ($action === 'release_order_for_reassignment') {
        try {
            \Movio\BLL\DeliveryProposalWorkflowFactory::create($pdo)->dispatchNextProposal(
                (int) $orderId
            );
        } catch (Throwable $exception) {
            error_log(
                'Order was released for reassignment but Dispatch could not create a proposal: ' .
                $exception->getMessage()
            );
        }
    }
    movioRespond(200, $result);
} catch (InvalidArgumentException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (\OutOfBoundsException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(404, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (OverflowException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not update Courier route progress.']);
} catch (\Movio\Services\EpodStorageException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not validate the stored delivery proof.']);
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(409, ['error' => $exception->getMessage()]);
}
