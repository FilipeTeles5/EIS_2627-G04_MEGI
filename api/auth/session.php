<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

// Return a minimal snapshot of the current session for frontend restoration.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

if (empty($_COOKIE[session_name()])) {
    movioRespond(200, ['user' => null]);
}

movioStartSession();
$user = movioCurrentUser();
$name = $_SESSION['name'] ?? null;
$email = $_SESSION['email'] ?? null;

if (
    $user === null ||
    !is_string($name) || !is_string($email)
) {
    movioRespond(200, ['user' => null]);
}

movioRespond(200, [
    'user' => [
        'user_id' => $user['user_id'],
        'name' => $name,
        'email' => $email,
        'role' => $user['role'],
    ],
]);
