<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierInitialLocation;

require_once dirname(__DIR__, 2) . '/src/BLL/CourierInitialLocation.php';

// Read and update only the signed-in user's editable profile fields.
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or PUT.']);
}

$userId = movioRequireAuthenticated()['user_id'];

try {
    $pdo = movioDatabase();
    $profileStatement = $pdo->prepare(
        'SELECT username, email, name, phone, nif, role,
                initial_latitude, initial_longitude
         FROM users
         WHERE user_id = :user_id'
    );
    $profileStatement->execute(['user_id' => $userId]);
    $currentProfile = $profileStatement->fetch();
    if ($currentProfile === false) {
        movioRespond(404, ['error' => 'The account could not be found.']);
    }

    if ($method === 'GET') {
        movioRespond(200, ['user' => $currentProfile]);
    }

    $request = movioReadJsonRequest();
    $allowedFields = ['name', 'username', 'phone', 'nif'];
    if ($currentProfile['role'] === 'courier') {
        $allowedFields[] = 'initial_latitude';
        $allowedFields[] = 'initial_longitude';
    }
    $unexpectedFields = array_diff(array_keys($request), $allowedFields);
    if ($unexpectedFields) {
        movioRespond(422, ['error' => 'The request contains fields that cannot be changed here.']);
    }

    $name = $request['name'] ?? null;
    $username = $request['username'] ?? null;
    $phone = $request['phone'] ?? '';
    $nif = $request['nif'] ?? '';
    if (
        !is_string($name) || !is_string($username) ||
        !is_string($phone) || !is_string($nif)
    ) {
        movioRespond(422, ['error' => 'Profile fields have an invalid format.']);
    }

    $name = trim($name);
    $username = strtolower(trim($username));
    $phone = trim($phone);
    $nif = trim($nif);

    $validNameLength = preg_match('/^.{1,120}$/us', $name) === 1;
    $hasNameControlCharacter = preg_match('/[\x00-\x1F\x7F]/u', $name) === 1;
    if (!$validNameLength || $hasNameControlCharacter) {
        movioRespond(422, ['error' => 'Enter a name of 1 to 120 characters.']);
    }
    if (!preg_match('/^[a-z0-9._-]{3,80}$/D', $username)) {
        movioRespond(422, [
            'error' => 'Username must be 3 to 80 letters, numbers, dots, underscores or hyphens.',
        ]);
    }

    $currentPhone = $currentProfile['phone'] ?? '';
    if (
        $phone !== '' &&
        !preg_match('/^[0-9]{9,15}$/D', $phone) &&
        $phone !== $currentPhone
    ) {
        movioRespond(422, ['error' => 'A new phone number must contain 9 to 15 digits.']);
    }
    if ($nif !== '' && !movioIsValidPortugueseNif($nif)) {
        movioRespond(422, ['error' => 'Enter a valid 9-digit Portuguese NIF or leave it blank.']);
    }

    $hasInitialLatitude = array_key_exists('initial_latitude', $request);
    $hasInitialLongitude = array_key_exists('initial_longitude', $request);
    if ($hasInitialLatitude !== $hasInitialLongitude) {
        movioRespond(422, ['error' => 'Enter both starting-location coordinates or leave both blank.']);
    }

    $initialLocation = null;
    if ($hasInitialLatitude) {
        try {
            $initialLocation = CourierInitialLocation::fromInput(
                $request['initial_latitude'],
                $request['initial_longitude']
            );
        } catch (InvalidArgumentException $exception) {
            movioRespond(422, ['error' => $exception->getMessage()]);
        }
    }
    if ($currentProfile['role'] === 'courier' && $hasInitialLatitude) {
        $activeRouteStatement = $pdo->prepare(
            'SELECT 1
             FROM routes
             WHERE courier_id = :courier_id
               AND status = :status
             LIMIT 1'
        );
        $activeRouteStatement->execute([
            'courier_id' => $userId,
            'status' => 'active',
        ]);
        if ($activeRouteStatement->fetchColumn() !== false) {
            $currentLocation = [
                'latitude' => $currentProfile['initial_latitude'] === null
                    ? null
                    : (float) $currentProfile['initial_latitude'],
                'longitude' => $currentProfile['initial_longitude'] === null
                    ? null
                    : (float) $currentProfile['initial_longitude'],
            ];
            $requestedLocation = $initialLocation ?? ['latitude' => null, 'longitude' => null];
            if ($currentLocation !== $requestedLocation) {
                movioRespond(409, [
                    'error' => 'Starting-location coordinates cannot be changed while a route is active.',
                ]);
            }
        }
    }

    $updateSql = 'UPDATE users
         SET username = :username, name = :name, phone = :phone, nif = :nif';
    $updateParameters = [
        'username' => $username,
        'name' => $name,
        'phone' => $phone === '' ? null : $phone,
        'nif' => $nif === '' ? null : $nif,
    ];
    if ($hasInitialLatitude) {
        $updateSql .= ', initial_latitude = :initial_latitude, initial_longitude = :initial_longitude';
        $updateParameters['initial_latitude'] = $initialLocation['latitude'] ?? null;
        $updateParameters['initial_longitude'] = $initialLocation['longitude'] ?? null;
    }
    $updateSql .= ' WHERE user_id = :user_id';
    $updateParameters['user_id'] = $userId;
    $updateStatement = $pdo->prepare($updateSql);
    $updateStatement->execute($updateParameters);

    $_SESSION['name'] = $name;
    $profileStatement->execute(['user_id' => $userId]);
    movioRespond(200, ['user' => $profileStatement->fetch()]);
} catch (PDOException $exception) {
    if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
        movioRespond(409, ['error' => 'That username is already in use.']);
    }

    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load or update your profile.']);
}
