<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\StaffVehicleReviewService;
use Movio\DAL\StaffVehicleReviewRepository;
use Movio\Services\VehicleDocumentStorage;

require_once dirname(__DIR__, 2) . '/src/DAL/StaffVehicleReviewRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/StaffVehicleReviewService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/VehicleDocumentPolicy.php';
require_once dirname(__DIR__, 2) . '/src/Services/VehicleDocumentStorage.php';

// List vehicle applications or record the Staff review decision and comment.
$staffId = movioRequireRole('staff');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or PUT.']);
}

try {
    $pdo = movioDatabase();
    $service = new StaffVehicleReviewService(
        new StaffVehicleReviewRepository($pdo),
        new VehicleDocumentStorage()
    );

    if ($method === 'GET') {
        movioRespond(200, $service->getReviewData());
    }

    $request = movioReadJsonRequest();
    $unexpectedFields = array_diff(
        array_keys($request),
        ['vehicle_id', 'decision', 'review_comment']
    );
    if ($unexpectedFields !== []) {
        movioRespond(422, ['error' => 'Only vehicle_id, decision and review_comment are accepted.']);
    }
    $vehicleId = filter_var($request['vehicle_id'] ?? null, FILTER_VALIDATE_INT);
    if ($vehicleId === false || $vehicleId === null || $vehicleId < 1) {
        movioRespond(422, ['error' => 'A valid vehicle ID is required.']);
    }

    if (!$pdo->beginTransaction()) {
        throw new PDOException('Could not start the vehicle review transaction.');
    }
    // Save the review decision and related status changes as one transaction.
    $result = $service->decide(
        $staffId,
        (int) $vehicleId,
        $request['decision'] ?? null,
        $request['review_comment'] ?? ''
    );
    if (!$pdo->commit()) {
        throw new PDOException('Could not commit the vehicle review decision.');
    }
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
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not save the vehicle review decision.']);
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not complete the vehicle review.']);
}
