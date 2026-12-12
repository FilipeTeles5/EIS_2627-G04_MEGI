<?php
declare(strict_types=1);

use Movio\BLL\AuthService;
use Movio\DAL\AuthRepository;

require_once dirname(__DIR__) . '/src/DAL/AuthRepository.php';
require_once dirname(__DIR__) . '/src/BLL/AuthService.php';

$pdo = require dirname(__DIR__) . '/config/database.php';
if (!$pdo instanceof PDO) {
    throw new RuntimeException('The database configuration did not return a PDO connection.');
}

// Use existing staff and courier accounts to verify current authorization state.
$staffId = (int) $pdo->query(
    "SELECT user_id FROM users WHERE role = 'staff' ORDER BY user_id LIMIT 1"
)->fetchColumn();
$courierId = (int) $pdo->query(
    "SELECT user_id FROM users WHERE role = 'courier' ORDER BY user_id LIMIT 1"
)->fetchColumn();
if ($staffId < 1 || $courierId < 1) {
    throw new RuntimeException('The test requires at least one Staff and one Courier account.');
}

$authService = new AuthService(new AuthRepository($pdo));
// Apply temporary approval and role changes transactionally, then roll them back.
$pdo->beginTransaction();
try {
    $updateApproval = $pdo->prepare(
        'UPDATE users SET approved_status = :status WHERE user_id = :user_id'
    );

    foreach ([[$staffId, 'staff'], [$courierId, 'courier']] as [$userId, $role]) {
        $updateApproval->execute(['status' => 'approved', 'user_id' => $userId]);
        $activeSession = $authService->findActiveSession($userId, $role);
        if ($activeSession === false || $activeSession['role'] !== $role) {
            throw new RuntimeException('An approved ' . $role . ' session was not recognized.');
        }

        foreach (['pending', 'rejected'] as $status) {
            $updateApproval->execute(['status' => $status, 'user_id' => $userId]);
            if ($authService->findActiveSession($userId, $role) !== false) {
                throw new RuntimeException('A ' . $status . ' ' . $role . ' session remained authorized.');
            }
        }

        $updateApproval->execute(['status' => 'approved', 'user_id' => $userId]);
        if ($authService->findActiveSession($userId, 'client') !== false) {
            throw new RuntimeException('A session with a stale role remained authorized.');
        }
    }

    echo "PASS: Existing Staff and Courier sessions are invalidated after revocation or role change.\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
