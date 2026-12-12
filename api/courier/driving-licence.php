<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierDrivingLicenceService;
use Movio\BLL\DrivingLicenceVehicleEligibilityService;
use Movio\DAL\CourierDrivingLicenceRepository;
use Movio\DAL\DrivingLicenceVehicleEligibilityRepository;

require_once dirname(__DIR__, 2) . '/src/DAL/CourierDrivingLicenceRepository.php';
require_once dirname(__DIR__, 2) . '/src/DAL/DrivingLicenceVehicleEligibilityRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DrivingLicenceDataValidator.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DrivingLicenceVehicleEligibilityService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierDrivingLicenceService.php';

// Read or submit the signed-in Courier's driving licence details.
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or PUT.']);
}

$courierId = movioRequireRole('courier');

try {
    $pdo = movioDatabase();
    $service = new CourierDrivingLicenceService(
        $pdo,
        new CourierDrivingLicenceRepository($pdo),
        new DrivingLicenceVehicleEligibilityService(
            new DrivingLicenceVehicleEligibilityRepository($pdo)
        )
    );

    if ($method === 'GET') {
        movioRespond(200, $service->getOwnLicence($courierId));
    }

    $request = movioReadJsonRequest();
    // Restrict updates to fields supported by the Courier licence service.
    if (array_diff(array_keys($request), ['licence_number', 'categories', 'expiry_date']) !== []) {
        movioRespond(422, ['error' => 'Only licence number, categories and expiry date can be changed.']);
    }

    $result = $service->saveOwnLicence($courierId, $request);
    movioRespond(200, array_merge($result, [
        'submission_message' => $result['changed']
            ? 'Driving licence submitted for Staff approval.'
            : 'No driving licence details changed; the existing approval status was preserved.',
    ]));
} catch (InvalidArgumentException $exception) {
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load or update your driving licence.']);
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not complete the driving licence update.']);
}
