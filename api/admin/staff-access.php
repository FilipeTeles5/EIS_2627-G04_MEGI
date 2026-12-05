<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/DAL/StaffAccessRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/StaffAccessService.php';

use Movio\BLL\StaffAccessService;
use Movio\DAL\StaffAccessRepository;

// Admin only. GET lists Staff accounts; PUT {"user_id": 13, "action": "revoke" | "restore"}.
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or PUT.']);
}

movioRequireRole('admin');

try {
    $pdo = movioDatabase();
    $service = new StaffAccessService(new StaffAccessRepository($pdo));

    if ($method === 'GET') {
        movioRespond(200, $service->getStaffAccounts());
    }

    $request = movioReadJsonRequest();
    $unexpectedFields = array_diff(array_keys($request), ['user_id', 'action']);
    if ($unexpectedFields !== []) {
        movioRespond(422, ['error' => 'Only user_id and action are accepted.']);
    }
    $userId = filter_var($request['user_id'] ?? null, FILTER_VALIDATE_INT);
    if ($userId === false || $userId === null || $userId < 1) {
        movioRespond(422, ['error' => 'A valid user ID is required.']);
    }
    $action = $request['action'] ?? null;
    if (!is_string($action)) {
        movioRespond(422, ['error' => 'action must be revoke or restore.']);
    }

    $pdo->beginTransaction();
    $result = $service->changeAccess((int) $userId, $action);
    $pdo->commit();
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
    movioRespond(500, ['error' => 'Could not update the Staff account.']);
}
