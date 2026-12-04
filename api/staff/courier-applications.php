<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

movioRequireRole('staff');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or PUT.']);
}

try {
    $pdo = movioDatabase();

    if ($method === 'GET') {
        $statement = $pdo->prepare(
            'SELECT user_id, name, email, nif, created_at
             FROM users
             WHERE role = :role AND approved_status = :approved_status
             ORDER BY created_at ASC, user_id ASC'
        );
        $statement->execute([
            'role' => 'courier',
            'approved_status' => 'pending',
        ]);
        movioRespond(200, ['applications' => $statement->fetchAll()]);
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
    if (!is_string($decision) || !in_array($decision, ['approved', 'rejected'], true)) {
        movioRespond(422, ['error' => 'Decision must be approved or rejected.']);
    }
    if (!is_string($reviewComment)) {
        movioRespond(422, ['error' => 'Review comment must be text.']);
    }

    $reviewComment = trim($reviewComment);
    if ($decision === 'rejected') {
        if (preg_match('/^.{10,2000}$/us', $reviewComment) !== 1) {
            movioRespond(422, ['error' => 'A rejection reason of 10 to 2000 characters is required.']);
        }
    } elseif ($reviewComment === '') {
        $reviewComment = 'Courier application approved by Staff.';
    } elseif (strlen($reviewComment) > 2000) {
        movioRespond(422, ['error' => 'Review comment must not exceed 2000 bytes.']);
    }

    $update = $pdo->prepare(
        'UPDATE users
         SET approved_status = :approved_status, review_comment = :review_comment
         WHERE user_id = :user_id AND role = :role AND approved_status = :pending_status'
    );
    $update->execute([
        'approved_status' => $decision,
        'review_comment' => $reviewComment,
        'user_id' => $userId,
        'role' => 'courier',
        'pending_status' => 'pending',
    ]);

    if ($update->rowCount() === 0) {
        $lookup = $pdo->prepare(
            'SELECT role, approved_status FROM users WHERE user_id = :user_id'
        );
        $lookup->execute(['user_id' => $userId]);
        $current = $lookup->fetch();
        if ($current === false || $current['role'] !== 'courier') {
            movioRespond(404, ['error' => 'Courier application was not found.']);
        }
        movioRespond(409, ['error' => 'This Courier application is no longer pending.']);
    }

    movioRespond(200, ['user_id' => $userId, 'approved_status' => $decision]);
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not access Courier applications.']);
}
