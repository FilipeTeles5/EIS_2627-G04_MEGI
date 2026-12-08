<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\AuthService;
use Movio\DAL\AuthRepository;

require_once dirname(__DIR__, 2) . '/src/DAL/AuthRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DrivingLicenceDataValidator.php';
require_once dirname(__DIR__, 2) . '/src/BLL/AuthService.php';

// Validate and create an immediately available Client account or a pending application.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    movioRespond(405, ['error' => 'Method not allowed. Use POST.']);
}

$request = movioReadJsonRequest();
$name = $request['name'] ?? null;
$username = $request['username'] ?? null;
$email = $request['email'] ?? null;
$phone = $request['phone'] ?? null;
$nif = $request['nif'] ?? null;
$role = $request['role'] ?? null;
$password = $request['password'] ?? null;

if (
    !is_string($name) || !is_string($username) || !is_string($email) ||
    !is_string($phone) || !is_string($nif) || !is_string($role) ||
    !is_string($password)
) {
    movioRespond(422, ['error' => 'Complete all required registration fields.']);
}

$name = trim($name);
$username = strtolower(trim($username));
$email = strtolower(trim($email));
$phone = trim($phone);
$nif = trim($nif);
$role = strtolower(trim($role));

if ($name === '' || strlen($name) > 480) {
    movioRespond(422, ['error' => 'Enter a name within the allowed length.']);
}
if (!preg_match('/^[a-z0-9._-]{3,80}$/D', $username)) {
    movioRespond(422, ['error' => 'Username must be 3 to 80 letters, numbers, dots, underscores or hyphens.']);
}
if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    movioRespond(422, ['error' => 'Enter a valid email address.']);
}
if (!preg_match('/^[0-9]{9,15}$/D', $phone)) {
    movioRespond(422, ['error' => 'Phone must contain 9 to 15 digits.']);
}
if (!movioIsValidPortugueseNif($nif)) {
    movioRespond(422, ['error' => 'Enter a valid 9-digit Portuguese NIF.']);
}
if (!in_array($role, ['client', 'courier', 'staff'], true)) {
    movioRespond(422, ['error' => 'Choose a supported account type.']);
}
if (array_key_exists('approval_status', $request) || array_key_exists('licence_approval_status', $request)) {
    movioRespond(422, ['error' => 'Driving licence approval status is assigned by Movio Staff.']);
}
if ($role !== 'courier' && (
    array_key_exists('has_driving_licence', $request) ||
    array_key_exists('driving_licence_number', $request) ||
    array_key_exists('driving_licence_expiry', $request) ||
    array_key_exists('driving_licence_categories', $request) ||
    array_key_exists('driving_licence_categories[]', $request)
)) {
    movioRespond(422, ['error' => 'Driving licence details are only accepted for Courier accounts.']);
}
if (strlen($password) < 6 || strlen($password) > 72) {
    movioRespond(422, ['error' => 'Password must be between 6 and 72 characters.']);
}
if (str_contains($password, "\0")) {
    movioRespond(422, ['error' => 'Password contains an unsupported character.']);
}

try {
    $drivingLicenceAnswer = null;
    $drivingLicence = null;
    if ($role === 'courier') {
        $answer = $request['has_driving_licence'] ?? null;
        if (!is_string($answer)) {
            movioRespond(422, ['error' => 'Select whether you have a driving licence.']);
        }
        $drivingLicenceAnswer = strtolower(trim($answer));
        if ($drivingLicenceAnswer === 'yes') {
            $licenceNumber = $request['driving_licence_number'] ?? null;
            $licenceExpiry = $request['driving_licence_expiry'] ?? null;
            $licenceCategories = $request['driving_licence_categories'] ??
                $request['driving_licence_categories[]'] ?? null;
            if (!is_string($licenceNumber) || !is_string($licenceExpiry) || !is_array($licenceCategories)) {
                movioRespond(422, ['error' => 'Complete all required driving licence fields.']);
            }
            $drivingLicence = [
                'number' => $licenceNumber,
                'expiry_date' => $licenceExpiry,
                'categories' => $licenceCategories,
            ];
        } elseif ($drivingLicenceAnswer !== 'no') {
            movioRespond(422, ['error' => 'Select whether you have a driving licence.']);
        }
    }

    $pdo = movioDatabase();
    $user = (new AuthService(new AuthRepository($pdo)))->register([
        'username' => $username,
        'email' => $email,
        'name' => $name,
        'phone' => $phone,
        'nif' => $nif,
        'role' => $role,
    ], $password, $drivingLicenceAnswer, $drivingLicence);

    if ($role !== 'client') {
        $approver = $role === 'courier' ? 'Staff' : 'Admin';
        $applicationType = $role === 'courier' ? 'Courier' : 'Staff';
        movioRespond(202, [
            'pending' => true,
            'message' => $applicationType . ' application submitted. It is awaiting ' .
                $approver . ' approval before sign-in.',
        ]);
    }

    movioSetAuthenticatedSession($user['user_id'], $role, $name, $email);
    movioRespond(201, ['user' => $user]);
} catch (PDOException $exception) {
    if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
        movioRespond(409, ['error' => 'That username or email is already registered.']);
    }

    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not create the account.']);
} catch (InvalidArgumentException $exception) {
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (RuntimeException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not secure the account password.']);
}
