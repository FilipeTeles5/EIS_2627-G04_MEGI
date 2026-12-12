<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

movioRequireRole('staff');

use Movio\BLL\StaffDrivingLicenceReviewService;
use Movio\DAL\StaffDrivingLicenceReviewRepository;

require_once dirname(__DIR__, 2) . '/src/DAL/StaffDrivingLicenceReviewRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/StaffDrivingLicenceReviewService.php';

// List submitted Courier licences or save a Staff review decision.
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or PUT.']);
}

$pdo = null;
try {
    $pdo = movioDatabase();
    $service = new StaffDrivingLicenceReviewService(
        new StaffDrivingLicenceReviewRepository($pdo)
    );

    if ($method === 'GET') {
        movioRespond(200, $service->getCourierReviews());
    }

    $request = movioReadJsonRequest();
    if (array_diff(array_keys($request), ['user_id', 'decision']) !== []) {
        movioRespond(422, ['error' => 'Only user_id and decision are accepted.']);
    }
    $courierId = filter_var($request['user_id'] ?? null, FILTER_VALIDATE_INT);
    if ($courierId === false || $courierId === null || $courierId < 1) {
        movioRespond(422, ['error' => 'A valid Courier user ID is required.']);
    }

    if (!$pdo->beginTransaction()) {
        throw new PDOException('Could not start the driving licence review transaction.');
    }
    // Persist the review decision within the active database transaction.
    $result = $service->decide((int) $courierId, $request['decision'] ?? null);
    if (!$pdo->commit()) {
        throw new PDOException('Could not commit the driving licence review decision.');
    }
    movioRespond(200, $result);
} catch (InvalidArgumentException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (OutOfBoundsException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(404, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not save the driving licence decision.']);
} catch (RuntimeException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not complete the driving licence review.']);
}
