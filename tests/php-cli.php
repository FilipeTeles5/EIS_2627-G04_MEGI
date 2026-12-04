<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/DAL/RoutePoolRepository.php';
require_once dirname(__DIR__) . '/src/BLL/RoutePoolService.php';
require_once dirname(__DIR__) . '/src/DAL/AuthRepository.php';
require_once dirname(__DIR__) . '/src/BLL/AuthService.php';
require_once dirname(__DIR__) . '/src/Services/EpodStorageException.php';
require_once dirname(__DIR__) . '/src/Services/EpodStorage.php';
require_once dirname(__DIR__) . '/src/Services/VehicleDocumentStorage.php';
require_once dirname(__DIR__) . '/src/BLL/CourierRouteMapService.php';
require_once dirname(__DIR__) . '/api/bootstrap.php';

if (!extension_loaded('fileinfo') || !extension_loaded('zlib')) {
    fwrite(STDERR, "Tests require the PHP fileinfo and zlib extensions.\n");
    exit(1);
}

$passed = 0;
$failures = [];
$temporaryFiles = [];
$temporaryDirectories = [];
$test = static function (string $name, callable $assertion) use (&$passed, &$failures): void {
    try {
        $assertion();
        $passed++;
        echo "PASS: {$name}\n";
    } catch (Throwable $exception) {
        $failures[] = $name . ': ' . $exception->getMessage();
        fwrite(STDERR, "FAIL: {$name}: {$exception->getMessage()}\n");
    }
};

$test('authenticated session exposes only its validated identity', static function (): void {
    if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
        throw new RuntimeException('Could not start a test session.');
    }

    $_SESSION = ['user_id' => 42, 'role' => 'Courier'];
    $user = movioCurrentUser();
    if (
        $user !== ['user_id' => 42, 'role' => 'courier'] ||
        movioRequireAuthenticated() !== $user ||
        movioRequireRole('courier') !== 42
    ) {
        throw new RuntimeException('The authenticated identity or role was not validated correctly.');
    }
});
$test('session identity rejects invalid roles and user IDs', static function (): void {
    $_SESSION = ['user_id' => 42, 'role' => 'dispatcher'];
    if (movioCurrentUser() !== null) {
        throw new RuntimeException('An unsupported role was accepted.');
    }

    $_SESSION = ['user_id' => 0, 'role' => 'client'];
    if (movioCurrentUser() !== null) {
        throw new RuntimeException('An invalid user ID was accepted.');
    }
});

class MovioTestAuthRepository extends \Movio\DAL\AuthRepository
{
    public array|false $account = false;
    public string $savedPasswordHash = '';

    public function __construct()
    {
    }

    public function findByEmail(string $email): array|false
    {
        return $this->account;
    }

    public function createAccount(array $account, string $passwordHash): int
    {
        $this->savedPasswordHash = $passwordHash;
        $this->account = $account + [
            'user_id' => 42,
            'password_hash' => $passwordHash,
        ];
        return 42;
    }
}

$authRepository = new MovioTestAuthRepository();
$authService = new \Movio\BLL\AuthService($authRepository);
$test('registration stores a password hash and returns no password', static function () use (
    $authRepository,
    $authService
): void {
    $user = $authService->register([
        'username' => 'cms-test',
        'email' => 'cms-test@example.test',
        'name' => 'CMS Test',
        'phone' => '123456789',
        'nif' => '245118321',
        'role' => 'client',
        'approved_status' => 'approved',
        'review_comment' => null,
    ], 'TestPassword123');
    if (
        $authRepository->savedPasswordHash === 'TestPassword123' ||
        !password_verify('TestPassword123', $authRepository->savedPasswordHash) ||
        ($authRepository->account['approved_status'] ?? null) !== 'approved' ||
        array_key_exists('password_hash', $user)
    ) {
        throw new RuntimeException('Registration did not safely hash or omit the password.');
    }
});
$test('login verifies the password hash', static function () use ($authRepository, $authService): void {
    $user = $authService->authenticate('cms-test@example.test', 'TestPassword123');
    if ($user === false || $user['user_id'] !== 42 || array_key_exists('password_hash', $user)) {
        throw new RuntimeException('Valid credentials did not return a safe account.');
    }
});
$test('login rejects an incorrect password', static function () use ($authService): void {
    if ($authService->authenticate('cms-test@example.test', 'incorrect') !== false) {
        throw new RuntimeException('An incorrect password was accepted.');
    }
});
$test('registration approval is selected by account role', static function () use (
    $authRepository,
    $authService
): void {
    $cases = [
        'client' => ['approved', null],
        'courier' => ['pending', 'Application awaiting Staff approval.'],
        'staff' => ['pending', 'Application awaiting Admin approval.'],
    ];
    foreach ($cases as $role => [$expectedStatus, $expectedComment]) {
        $authService->register([
            'username' => 'cms-test',
            'email' => 'cms-test@example.test',
            'name' => 'CMS Test',
            'phone' => '123456789',
            'nif' => '245118321',
            'role' => $role,
            'approved_status' => 'rejected',
            'review_comment' => 'Untrusted status supplied by the caller.',
        ], 'TestPassword123');
        if (
            $authRepository->account['approved_status'] !== $expectedStatus ||
            $authRepository->account['review_comment'] !== $expectedComment
        ) {
            throw new RuntimeException('Registration stored an incorrect approval state for ' . $role . '.');
        }
    }
});
$assertThrows = static function (string $expectedClass, callable $operation): void {
    try {
        $operation();
    } catch (Throwable $exception) {
        if ($exception instanceof $expectedClass) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException('Expected ' . $expectedClass . ' to be thrown.');
};
$test('registration rejects unsupported self-registration roles', static function () use (
    $authService,
    $assertThrows
): void {
    $assertThrows(InvalidArgumentException::class, static function () use ($authService): void {
        $authService->register([
            'username' => 'cms-test',
            'email' => 'cms-test@example.test',
            'name' => 'CMS Test',
            'phone' => '123456789',
            'nif' => '245118321',
            'role' => 'admin',
        ], 'TestPassword123');
    });
});
$makePng = static function (int $width, int $height, callable $pixel): string {
    $scanlines = '';
    for ($y = 0; $y < $height; $y++) {
        $scanlines .= "\0";
        for ($x = 0; $x < $width; $x++) {
            $scanlines .= pack('C4', ...$pixel($x, $y));
        }
    }

    $chunk = static function (string $type, string $data): string {
        return pack('N', strlen($data)) . $type . $data .
            pack('H*', hash('crc32b', $type . $data));
    };

    return "\x89PNG\r\n\x1A\n" .
        $chunk('IHDR', pack('NNC5', $width, $height, 8, 6, 0, 0, 0)) .
        $chunk('IDAT', gzcompress($scanlines)) .
        $chunk('IEND', '');
};
$writeTemporaryFile = static function (string $bytes) use (&$temporaryFiles): string {
    $path = tempnam(sys_get_temp_dir(), 'movio-wp2-');
    if ($path === false || file_put_contents($path, $bytes) === false) {
        throw new RuntimeException('Could not create temporary test image.');
    }
    $temporaryFiles[] = $path;
    return $path;
};

$vehicle = ['max_weight_kg' => 100, 'max_vol_m3' => 0.5];
$test('weight capacity accepts values within the limit', static function () use ($vehicle): void {
    \Movio\BLL\RoutePoolService::assertCapacityWithinVehicle($vehicle, 99.9, 0.4);
});
$test('weight and volume capacities accept their exact limits', static function () use ($vehicle): void {
    \Movio\BLL\RoutePoolService::assertCapacityWithinVehicle($vehicle, 100, 0.5);
});
$test('weight capacity rejects values above the limit', static function () use ($assertThrows, $vehicle): void {
    $assertThrows(OverflowException::class, static function () use ($vehicle): void {
        \Movio\BLL\RoutePoolService::assertCapacityWithinVehicle($vehicle, 100.001, 0.4);
    });
});
$test('volume capacity rejects values above the limit', static function () use ($assertThrows, $vehicle): void {
    $assertThrows(OverflowException::class, static function () use ($vehicle): void {
        \Movio\BLL\RoutePoolService::assertCapacityWithinVehicle($vehicle, 100, 0.501);
    });
});
$orders = [
    ['order_id' => 12, 'origin_lat' => 41.01, 'origin_long' => -8.61, 'dest_lat' => 41.04, 'dest_long' => -8.60],
    ['order_id' => 10, 'origin_lat' => 41.00, 'origin_long' => -8.60, 'dest_lat' => 41.03, 'dest_long' => -8.59],
    ['order_id' => 11, 'origin_lat' => 41.02, 'origin_long' => -8.62, 'dest_lat' => 41.05, 'dest_long' => -8.58],
];
$test('stop sequence is stable regardless of input order', static function () use ($orders): void {
    $sequence = \Movio\BLL\CourierRouteMapService::buildStopSequence($orders);
    $reversedSequence = \Movio\BLL\CourierRouteMapService::buildStopSequence(array_reverse($orders));
    if ($sequence !== $reversedSequence) {
        throw new RuntimeException('Equivalent route memberships produced different sequences.');
    }
});
$test('every order pickup precedes its delivery', static function () use ($orders): void {
    $sequence = \Movio\BLL\CourierRouteMapService::buildStopSequence($orders);
    foreach ($orders as $order) {
        $pickup = null;
        $delivery = null;
        foreach ($sequence as $index => $stop) {
            if ($stop['order_id'] === $order['order_id'] && $stop['type'] === 'pickup') {
                $pickup = $index;
            }
            if ($stop['order_id'] === $order['order_id'] && $stop['type'] === 'delivery') {
                $delivery = $index;
            }
        }
        if ($pickup === null || $delivery === null || $pickup >= $delivery) {
            throw new RuntimeException('An order delivery was sequenced before its pickup.');
        }
    }
});

$storage = new \Movio\Services\EpodStorage();
$opaquePixel = static fn(int $x, int $y): array => [255, 255, 255, 255];
$inkPixel = static fn(int $x, int $y): array =>
    abs($x - $y) <= 1 ? [0, 0, 0, 255] : [255, 255, 255, 255];
$validPhotoPath = $writeTemporaryFile($makePng(2, 2, $opaquePixel));
$validSignaturePath = $writeTemporaryFile($makePng(16, 16, $inkPixel));
$blankSignaturePath = $writeTemporaryFile($makePng(16, 16, $opaquePixel));
$test('valid PNG photo passes e-POD validation', static function () use ($storage, $validPhotoPath): void {
    $image = $storage->validateImageFile($validPhotoPath, 'photo');
    if ($image['mime_type'] !== 'image/png' || $image['extension'] !== 'png') {
        throw new RuntimeException('The validated image metadata is incorrect.');
    }
});
$test('non-empty PNG signature passes e-POD validation', static function () use ($storage, $validSignaturePath): void {
    $storage->validateImageFile($validSignaturePath, 'signature');
});
$test('blank signature is rejected', static function () use ($assertThrows, $storage, $blankSignaturePath): void {
    $assertThrows(InvalidArgumentException::class, static function () use ($storage, $blankSignaturePath): void {
        $storage->validateImageFile($blankSignaturePath, 'signature');
    });
});
$test('truncated PNG is rejected', static function () use (
    $assertThrows,
    $storage,
    $validPhotoPath,
    $writeTemporaryFile
): void {
    $truncatedPath = $writeTemporaryFile(substr((string) file_get_contents($validPhotoPath), 0, 20));
    $assertThrows(InvalidArgumentException::class, static function () use ($storage, $truncatedPath): void {
        $storage->validateImageFile($truncatedPath, 'photo');
    });
});
$test('image larger than 5 MB is rejected before decoding', static function () use ($assertThrows, $storage, $writeTemporaryFile): void {
    $oversizedPath = $writeTemporaryFile(str_repeat('x', 5 * 1024 * 1024 + 1));
    $assertThrows(InvalidArgumentException::class, static function () use ($storage, $oversizedPath): void {
        $storage->validateImageFile($oversizedPath, 'photo');
    });
});

$previousVehicleDocumentsDir = getenv('VEHICLE_DOCUMENTS_DIR');
$vehicleDocumentDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR .
    'movio-vehicle-doc-test-' . bin2hex(random_bytes(8));
if (!@mkdir($vehicleDocumentDirectory, 0700, true)) {
    throw new RuntimeException('Could not create temporary vehicle-document storage.');
}
$temporaryDirectories[] = $vehicleDocumentDirectory;
$vehicleDocumentFilename = str_repeat('a', 64) . '.pdf';
$vehicleDocumentPath = $vehicleDocumentDirectory . DIRECTORY_SEPARATOR . $vehicleDocumentFilename;
if (file_put_contents(
    $vehicleDocumentPath,
    "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n"
) === false) {
    throw new RuntimeException('Could not create the temporary PDF vehicle document.');
}
$temporaryFiles[] = $vehicleDocumentPath;
putenv('VEHICLE_DOCUMENTS_DIR=' . $vehicleDocumentDirectory);
$vehicleDocumentStorage = new \Movio\Services\VehicleDocumentStorage();
$vehicleDocumentExpiry = (new DateTimeImmutable('today'))->modify('+90 days')->format('Y-m-d');
$test('valid private PDF vehicle documents are eligible', static function () use (
    $vehicleDocumentStorage,
    $vehicleDocumentFilename,
    $vehicleDocumentExpiry
): void {
    if (!$vehicleDocumentStorage->isDocumentEligible($vehicleDocumentExpiry, $vehicleDocumentFilename) ||
        $vehicleDocumentStorage->documentStatus($vehicleDocumentExpiry, $vehicleDocumentFilename) !== 'valid') {
        throw new RuntimeException('A valid stored vehicle document was not accepted.');
    }
});
$test('expired vehicle documents are not eligible', static function () use (
    $vehicleDocumentStorage,
    $vehicleDocumentFilename
): void {
    $expiredDate = (new DateTimeImmutable('yesterday'))->format('Y-m-d');
    if ($vehicleDocumentStorage->isDocumentEligible($expiredDate, $vehicleDocumentFilename) ||
        $vehicleDocumentStorage->documentStatus($expiredDate, $vehicleDocumentFilename) !== 'expired') {
        throw new RuntimeException('An expired vehicle document remained eligible.');
    }
});
$test('vehicle document references cannot escape private storage', static function () use (
    $vehicleDocumentStorage
): void {
    if ($vehicleDocumentStorage->inspectStoredDocument('../../outside.pdf') !== false) {
        throw new RuntimeException('An unsafe vehicle document reference was accepted.');
    }
});

if ($previousVehicleDocumentsDir === false) {
    putenv('VEHICLE_DOCUMENTS_DIR');
} else {
    putenv('VEHICLE_DOCUMENTS_DIR=' . $previousVehicleDocumentsDir);
}
foreach ($temporaryFiles as $temporaryFile) {
    if (is_file($temporaryFile) && !@unlink($temporaryFile)) {
        $message = 'Could not remove temporary test file: ' . $temporaryFile;
        $failures[] = $message;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
}
foreach ($temporaryDirectories as $temporaryDirectory) {
    if (is_dir($temporaryDirectory) && !@rmdir($temporaryDirectory)) {
        $message = 'Could not remove temporary test directory: ' . $temporaryDirectory;
        $failures[] = $message;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
}

if (session_status() === PHP_SESSION_ACTIVE && !session_destroy()) {
    $message = 'Could not destroy the test session.';
    $failures[] = $message;
    fwrite(STDERR, "FAIL: {$message}\n");
}

echo sprintf("\n%d tests passed; %d failed.\n", $passed, count($failures));
if ($failures !== []) {
    exit(1);
}
