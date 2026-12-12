<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/DAL/StaffCourierAccessRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/StaffCourierAccessService.php';

use Movio\BLL\StaffCourierAccessService;
use Movio\DAL\StaffCourierAccessRepository;

// List Courier applications/details or record a Staff access decision.
movioRequireRole('staff');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or PUT.']);
}

try {
    $pdo = movioDatabase();
    $service = new StaffCourierAccessService(new StaffCourierAccessRepository($pdo));

    if ($method === 'GET') {
        if (array_key_exists('user_id', $_GET)) {
            $userId = filter_var($_GET['user_id'], FILTER_VALIDATE_INT);
            if ($userId === false || $userId === null || $userId < 1) {
                movioRespond(422, ['error' => 'A valid Courier user ID is required.']);
            }
            movioRespond(200, $service->getCourierDetails((int) $userId));
        }
        movioRespond(200, $service->getCourierAccounts());
    }

    $request = movioReadJsonRequest();
    $unexpectedFields = array_diff(
        array_keys($request),
        ['user_id', 'decision', 'review_comment']
    );
    if ($unexpectedFields !== []) {
        movioRespond(422, ['error' => 'Only user_id, decision and review_comment are accepted.']);
    }

    $userId = filter_var($request['user_id'] ?? null, FILTER_VALIDATE_INT);
    $decision = $request['decision'] ?? null;
    $reviewComment = $request['review_comment'] ?? '';
    if ($userId === false || $userId === null || $userId < 1) {
        movioRespond(422, ['error' => 'A valid Courier user ID is required.']);
    }
    if (!$pdo->beginTransaction()) {
        throw new PDOException('Could not start the Courier access update transaction.');
    }
    // Keep the access change and its related updates in one transaction.
    $result = $service->changeAccess(
        (int) $userId,
        $decision,
        $reviewComment
    );
    if (!$pdo->commit()) {
        throw new PDOException('Could not commit the Courier access update.');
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
    movioRespond(500, ['error' => 'Could not update Courier access.']);
}
