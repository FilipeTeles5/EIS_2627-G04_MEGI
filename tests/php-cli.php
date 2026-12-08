<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/DAL/RoutePoolRepository.php';
require_once dirname(__DIR__) . '/src/BLL/RoutePoolService.php';
require_once dirname(__DIR__) . '/src/DAL/AuthRepository.php';
require_once dirname(__DIR__) . '/src/BLL/AuthService.php';
require_once dirname(__DIR__) . '/src/DAL/CourierOrderHistoryRepository.php';
require_once dirname(__DIR__) . '/src/BLL/CourierOrderHistoryService.php';
require_once dirname(__DIR__) . '/src/Services/EpodStorageException.php';
require_once dirname(__DIR__) . '/src/Services/EpodStorage.php';
require_once dirname(__DIR__) . '/src/Services/VehicleDocumentStorage.php';
require_once dirname(__DIR__) . '/src/Services/ProductCategory.php';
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

    public function findById(int $userId): array|false
    {
        if ($this->account === false || (int) ($this->account['user_id'] ?? 0) !== $userId) {
            return false;
        }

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
$test('active sessions revalidate current account role and approval status', static function () use (
    $authRepository,
    $authService
): void {
    $authRepository->account = [
        'user_id' => 42,
        'role' => 'Courier',
        'approved_status' => 'approved',
    ];
    if ($authService->findActiveSession(42, 'courier') !== ['user_id' => 42, 'role' => 'courier']) {
        throw new RuntimeException('An approved account did not retain its validated session.');
    }

    $authRepository->account['approved_status'] = 'rejected';
    if ($authService->findActiveSession(42, 'courier') !== false) {
        throw new RuntimeException('A revoked account retained its session.');
    }

    $authRepository->account['approved_status'] = 'approved';
    $authRepository->account['role'] = 'staff';
    if ($authService->findActiveSession(42, 'courier') !== false) {
        throw new RuntimeException('An account with a changed role retained its session.');
    }
});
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

class MovioTestCourierOrderHistoryStatement extends PDOStatement
{
    private array $rows;
    public ?array $parameters = null;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function execute(?array $params = null): bool
    {
        $this->parameters = $params;
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

class MovioTestCourierOrderHistoryPDO extends PDO
{
    private array $rows;
    public ?MovioTestCourierOrderHistoryStatement $statement = null;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (strpos($query, 'assigned_route.courier_id = :courier_id') === false) {
            throw new RuntimeException('Completed history must be scoped to the Courier route owner.');
        }

        $this->statement = new MovioTestCourierOrderHistoryStatement($this->rows);
        return $this->statement;
    }
}

$historyRows = [
    [
        'order_id' => 77,
        'origin' => '41.100000, -8.600000',
        'destination' => '41.200000, -8.700000',
        'origin_lat' => '41.100000',
        'origin_long' => '-8.600000',
        'dest_lat' => '41.200000',
        'dest_long' => '-8.700000',
        'completed_at' => '2026-12-01 10:30:00',
        'route_id' => 12,
        'route_status' => 'completed',
        'route_created_at' => '2026-12-01 09:00:00',
        'vehicle_id' => 4,
        'vehicle_model' => 'Test van',
        'license_plate' => 'AA-00-AA',
        'vehicle_type' => 'Van',
        'proof_type' => 'photo',
        'proof_submitted_at' => '2026-12-01 10:30:00',
        'proof_available' => 1,
        'product_id' => 100,
        'description' => 'First parcel',
        'category' => 'Books',
        'weight_kg' => '2.400',
        'volume_m3' => '0.030',
    ],
    [
        'order_id' => 77,
        'origin' => '41.100000, -8.600000',
        'destination' => '41.200000, -8.700000',
        'origin_lat' => '41.100000',
        'origin_long' => '-8.600000',
        'dest_lat' => '41.200000',
        'dest_long' => '-8.700000',
        'completed_at' => '2026-12-01 10:30:00',
        'route_id' => 12,
        'route_status' => 'completed',
        'route_created_at' => '2026-12-01 09:00:00',
        'vehicle_id' => 4,
        'vehicle_model' => 'Test van',
        'license_plate' => 'AA-00-AA',
        'vehicle_type' => 'Van',
        'proof_type' => 'photo',
        'proof_submitted_at' => '2026-12-01 10:30:00',
        'proof_available' => 1,
        'product_id' => 101,
        'description' => 'Second parcel',
        'category' => 'Documents',
        'weight_kg' => '0.600',
        'volume_m3' => '0.004',
    ],
];
$historyPdo = new MovioTestCourierOrderHistoryPDO($historyRows);
$historyService = new \Movio\BLL\CourierOrderHistoryService(
    new \Movio\DAL\CourierOrderHistoryRepository($historyPdo)
);
$test('completed Courier history includes order details and scopes by session Courier', static function () use (
    $historyService,
    $historyPdo
): void {
    $deliveries = $historyService->getCompletedDeliveries(3);
    $delivery = $deliveries[0] ?? null;
    if (
        count($deliveries) !== 1 ||
        $delivery['origin'] !== '41.100000, -8.600000' ||
        $delivery['destination'] !== '41.200000, -8.700000' ||
        $delivery['completed_at'] !== '2026-12-01 10:30:00' ||
        $delivery['product_count'] !== 2 ||
        abs($delivery['weight_kg'] - 3.0) > 0.0001 ||
        abs($delivery['volume_m3'] - 0.034) > 0.0001 ||
        $delivery['route']['id'] !== 12 ||
        $delivery['vehicle']['license_plate'] !== 'AA-00-AA' ||
        $delivery['proof_type'] !== 'photo' ||
        $historyPdo->statement?->parameters !== [
            'courier_id' => 3,
            'status' => 'completed',
        ]
    ) {
        throw new RuntimeException('The completed-delivery history omitted required data or ignored Courier scope.');
    }
});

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
$previousEpodStorageDir = getenv('EPOD_STORAGE_DIR');
$epodStorageDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR .
    'movio-epod-test-' . bin2hex(random_bytes(8));
if (!@mkdir($epodStorageDirectory, 0700, true)) {
    throw new RuntimeException('Could not create temporary proof storage.');
}
$temporaryDirectories[] = $epodStorageDirectory;
$storedProofFilename = hash('sha256', 'movio-test-proof') . '.png';
$storedProofPath = $epodStorageDirectory . DIRECTORY_SEPARATOR . $storedProofFilename;
if (!copy($validPhotoPath, $storedProofPath)) {
    throw new RuntimeException('Could not create a temporary stored proof.');
}
$temporaryFiles[] = $storedProofPath;
putenv('EPOD_STORAGE_DIR=' . $epodStorageDirectory);
$test('stored proof lookup validates private file references', static function () use (
    $storage,
    $storedProofFilename,
    $storedProofPath
): void {
    if (
        $storage->getStoredProofPath($storedProofFilename, 'photo') !== realpath($storedProofPath) ||
        $storage->getStoredProofPath('../../outside.png', 'photo') !== false
    ) {
        throw new RuntimeException('Stored proof lookup accepted an unsafe reference or rejected a valid proof.');
    }
});
if ($previousEpodStorageDir === false) {
    putenv('EPOD_STORAGE_DIR');
} else {
    putenv('EPOD_STORAGE_DIR=' . $previousEpodStorageDir);
}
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

$test('product category validation accepts every database enum value', static function (): void {
    foreach (\Movio\Services\ProductCategory::VALUES as $category) {
        if (!\Movio\Services\ProductCategory::isValid($category)) {
            throw new RuntimeException('A supported category was rejected: ' . $category);
        }
    }
});
$test('product category validation rejects legacy and unknown values', static function (): void {
    foreach (['', 'Clothes', 'General', 'Test', 'test', 'electronics', 'Unknown'] as $category) {
        if (\Movio\Services\ProductCategory::isValid($category)) {
            throw new RuntimeException('An unsupported category was accepted: ' . $category);
        }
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
