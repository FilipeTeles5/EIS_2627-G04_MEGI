<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

header_remove('Content-Type');
header('Content-Type: text/html; charset=utf-8');

$page = $_GET['page'] ?? null;
$pageRoles = [
    'client.html' => 'client',
    'client-order.html' => 'client',
    'client-orders.html' => 'client',
    'courier.html' => 'courier',
    'courier-route.html' => 'courier',
    'courier-vehicles.html' => 'courier',
    'staff.html' => 'staff',
    'staff-approvals.html' => 'staff',
    'staff-notifications.html' => 'staff',
    'admin.html' => 'admin',
    'admin-users.html' => 'admin',
    'profile.html' => null,
    'workspace.html' => null,
];

if (!is_string($page) || !array_key_exists($page, $pageRoles)) {
    http_response_code(404);
    exit('Page not found.');
}

if (empty($_COOKIE[session_name()])) {
    header('Location: login.html', true, 303);
    exit;
}

movioStartSession();
$userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
$role = $_SESSION['role'] ?? null;
$validRoles = ['client', 'courier', 'staff', 'admin'];
if (
    $userId === false || $userId === null || $userId < 1 ||
    !is_string($role) || !in_array($role, $validRoles, true)
) {
    header('Location: login.html', true, 303);
    exit;
}

$requiredRole = $pageRoles[$page];
if ($requiredRole !== null && $role !== $requiredRole) {
    header('Location: login.html?access=denied', true, 303);
    exit;
}

$filePath = dirname(__DIR__) . DIRECTORY_SEPARATOR . $page;
if (!is_file($filePath) || !is_readable($filePath)) {
    http_response_code(404);
    exit('Page not found.');
}

if (readfile($filePath) === false) {
    error_log('Could not serve protected page: ' . $page);
    http_response_code(500);
    exit('Could not load this page.');
}
