<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierVehicleService;
use Movio\DAL\CourierVehicleRepository;

require_once dirname(__DIR__, 2) . '/src/DAL/CourierVehicleRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierVehicleService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or POST.']);
}

$courierId = movioRequireRole('courier');

try {
    $pdo = movioDatabase();
    $courierStatement = $pdo->prepare(
        'SELECT user_id
         FROM users
         WHERE user_id = :user_id AND role = :role AND approved_status = :approved_status'
    );
    $courierStatement->execute([
        'user_id' => $courierId,
        'role' => 'courier',
        'approved_status' => 'approved',
    ]);
    if ($courierStatement->fetchColumn() === false) {
        movioRespond(403, ['error' => 'An approved Courier account is required.']);
    }

    $service = new CourierVehicleService(new CourierVehicleRepository($pdo));

    if ($method === 'GET') {
        movioRespond(200, $service->getVehicleData($courierId));
    }

    $request = movioReadJsonRequest();
    $vehicle = $service->registerVehicle($courierId, $request);
    movioRespond(201, [
        'message' => 'Vehicle submitted for review.',
        'vehicle' => $vehicle,
    ]);
} catch (InvalidArgumentException $exception) {
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'The Courier vehicle service could not access the database.']);
} catch (RuntimeException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'The vehicle could not be registered.']);
}
