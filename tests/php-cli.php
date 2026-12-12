<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/DAL/RoutePoolRepository.php';
require_once dirname(__DIR__) . '/src/DAL/DeliveryProposalRepository.php';
require_once dirname(__DIR__) . '/src/DAL/OrderTrackingRepository.php';
require_once dirname(__DIR__) . '/src/DAL/CourierProximityRepository.php';
require_once dirname(__DIR__) . '/src/DAL/CourierVehicleRepository.php';
require_once dirname(__DIR__) . '/src/DAL/CourierRouteLifecycleRepository.php';
require_once dirname(__DIR__) . '/src/DAL/RtoRepository.php';
require_once dirname(__DIR__) . '/src/DAL/PaymentRepository.php';
require_once dirname(__DIR__) . '/src/DAL/StaffCourierAccessRepository.php';
require_once dirname(__DIR__) . '/src/DAL/StaffVehicleReviewRepository.php';
require_once dirname(__DIR__) . '/src/DAL/CsvRepository.php';
require_once dirname(__DIR__) . '/src/BLL/RoutePoolService.php';
require_once dirname(__DIR__) . '/src/BLL/OrderTrackingService.php';
require_once dirname(__DIR__) . '/src/BLL/CsvService.php';
require_once dirname(__DIR__) . '/src/Services/CsvFormat.php';
require_once dirname(__DIR__) . '/src/BLL/RtoService.php';
require_once dirname(__DIR__) . '/src/BLL/StaffCourierAccessService.php';
require_once dirname(__DIR__) . '/src/BLL/StaffVehicleReviewService.php';
require_once dirname(__DIR__) . '/src/BLL/VehicleDocumentPolicy.php';
require_once dirname(__DIR__) . '/src/Services/OsrmRouteDistance.php';
require_once dirname(__DIR__) . '/src/Services/PriceCalculator.php';
require_once dirname(__DIR__) . '/src/Services/PricingService.php';
require_once dirname(__DIR__) . '/src/DAL/AuthRepository.php';
require_once dirname(__DIR__) . '/src/BLL/DrivingLicenceDataValidator.php';
require_once dirname(__DIR__) . '/src/BLL/AuthService.php';
require_once dirname(__DIR__) . '/src/DAL/DrivingLicenceVehicleEligibilityRepository.php';
require_once dirname(__DIR__) . '/src/BLL/DrivingLicenceVehicleEligibilityService.php';
require_once dirname(__DIR__) . '/src/BLL/CourierVehicleService.php';
require_once dirname(__DIR__) . '/src/BLL/CourierRouteLifecycleService.php';
require_once dirname(__DIR__) . '/src/DAL/CourierDrivingLicenceRepository.php';
require_once dirname(__DIR__) . '/src/BLL/CourierDrivingLicenceService.php';
require_once dirname(__DIR__) . '/src/DAL/StaffDrivingLicenceReviewRepository.php';
require_once dirname(__DIR__) . '/src/BLL/StaffDrivingLicenceReviewService.php';
require_once dirname(__DIR__) . '/src/DAL/CourierOrderHistoryRepository.php';
require_once dirname(__DIR__) . '/src/BLL/CourierOrderHistoryService.php';
require_once dirname(__DIR__) . '/src/BLL/CourierInitialLocation.php';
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
// Run each assertion independently and collect pass/fail results so later tests still execute.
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

// Check session identity and courier starting-location input.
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

$test('Courier starting coordinates must be a complete valid pair', static function (): void {
    $location = \Movio\BLL\CourierInitialLocation::fromInput('41.123456', '-8.123456');
    if ($location !== ['latitude' => 41.123456, 'longitude' => -8.123456]) {
        throw new RuntimeException('Valid starting coordinates were not normalized correctly.');
    }
    if (\Movio\BLL\CourierInitialLocation::fromInput('', null) !== null) {
        throw new RuntimeException('A blank starting location was not treated as cleared.');
    }

    foreach (
        [
            ['41.1', ''],
            ['north', '-8.1'],
            [90.000001, 0],
            [0, -180.000001],
            [INF, 0],
        ] as [$latitude, $longitude]
    ) {
        try {
            \Movio\BLL\CourierInitialLocation::fromInput($latitude, $longitude);
        } catch (InvalidArgumentException) {
            continue;
        }
        throw new RuntimeException('Invalid starting coordinates were accepted.');
    }
});

$test('Dispatch locations prefer completed deliveries and use initial coordinates otherwise', static function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec(
        'CREATE TABLE users (
            user_id INTEGER PRIMARY KEY,
            role TEXT NOT NULL,
            approved_status TEXT NOT NULL,
            initial_latitude REAL NULL,
            initial_longitude REAL NULL
        );
        CREATE TABLE routes (
            route_id INTEGER PRIMARY KEY,
            courier_id INTEGER NOT NULL
        );
        CREATE TABLE orders (
            order_id INTEGER PRIMARY KEY,
            route_id INTEGER NOT NULL,
            status TEXT NOT NULL,
            completed_at TEXT NULL,
            dest_lat REAL NOT NULL,
            dest_long REAL NOT NULL
        );
        INSERT INTO users VALUES
            (1, \'courier\', \'approved\', 41.1, -8.6),
            (2, \'courier\', \'approved\', 40.0, -8.0),
            (3, \'courier\', \'pending\', 42.0, -9.0),
            (4, \'courier\', \'approved\', NULL, NULL);
        INSERT INTO routes VALUES (20, 2);
        INSERT INTO orders VALUES
            (200, 20, \'completed\', \'2026-01-01 10:00:00\', 41.2, -8.7),
            (201, 20, \'completed\', \'2026-02-01 10:00:00\', 41.3, -8.8);'
    );

    $repository = new \Movio\DAL\CourierOrderHistoryRepository($pdo);
    $locations = $repository->getLastKnownLocationsForApprovedCouriers();
    if (
        count($locations) !== 2 ||
        (int) $locations[0]['courier_id'] !== 1 ||
        $locations[0]['location_source'] !== 'initial' ||
        $locations[0]['order_id'] !== null ||
        abs((float) $locations[0]['latitude'] - 41.1) > 0.000001 ||
        (int) $locations[1]['courier_id'] !== 2 ||
        $locations[1]['location_source'] !== 'completed_delivery' ||
        (int) $locations[1]['order_id'] !== 201 ||
        abs((float) $locations[1]['latitude'] - 41.3) > 0.000001
    ) {
        throw new RuntimeException('Dispatch locations did not apply the expected precedence and eligibility rules.');
    }

    $historicalLocations = $repository->getLastCompletedDeliveriesForApprovedCouriers();
    if (count($historicalLocations) !== 1 || (int) $historicalLocations[0]['courier_id'] !== 2) {
        throw new RuntimeException('The completed-delivery lookup included non-historical locations.');
    }

    $priorLocation = $repository->getLastKnownLocationForCourier(2, 999);
    $initialLocation = $repository->getLastKnownLocationForCourier(2, 20);
    if (
        $priorLocation === false ||
        $priorLocation['location_source'] !== 'completed_delivery' ||
        (int) $priorLocation['order_id'] !== 201 ||
        $initialLocation === false ||
        $initialLocation['location_source'] !== 'initial' ||
        abs((float) $initialLocation['latitude'] - 40.0) > 0.000001
    ) {
        throw new RuntimeException('Route start locations did not exclude the current route or fall back to profile coordinates.');
    }
    $pdo->exec(
        'INSERT INTO orders VALUES (202, 20, \'completed\', \'2026-03-01 10:00:00\', 95, -8.7)'
    );
    $priorLocation = $repository->getLastKnownLocationForCourier(2, 999);
    if ($priorLocation === false || (int) $priorLocation['order_id'] !== 201) {
        throw new RuntimeException('An invalid completed-delivery coordinate replaced the last valid route location.');
    }
});

// In-memory account repository used to isolate authentication tests from the database.
class MovioTestAuthRepository extends \Movio\DAL\AuthRepository
{
    public array|false $account = false;
    public string $savedPasswordHash = '';
    public ?array $savedDrivingLicence = null;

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

    public function createAccount(
        array $account,
        string $passwordHash,
        ?array $drivingLicence = null
    ): int
    {
        $this->savedPasswordHash = $passwordHash;
        $this->savedDrivingLicence = $drivingLicence;
        $this->account = $account + [
            'user_id' => 42,
            'password_hash' => $passwordHash,
        ];
        return 42;
    }
}

$authRepository = new MovioTestAuthRepository();
$authService = new \Movio\BLL\AuthService($authRepository);
// Verify registration, login, and current-session authorization rules.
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
        ], 'TestPassword123', $role === 'courier' ? 'no' : null);
        if (
            $authRepository->account['approved_status'] !== $expectedStatus ||
            $authRepository->account['review_comment'] !== $expectedComment
        ) {
            throw new RuntimeException('Registration stored an incorrect approval state for ' . $role . '.');
        }
    }
});
// Verify that an operation throws the expected exception type.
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
$courierRegistration = [
    'username' => 'courier-test',
    'email' => 'courier-test@example.test',
    'name' => 'Courier Test',
    'phone' => '123456789',
    'nif' => '245118321',
    'role' => 'courier',
];
$test('Courier can register without a driving licence', static function () use (
    $authRepository,
    $authService,
    $courierRegistration
): void {
    $authService->register($courierRegistration, 'TestPassword123', 'no');
    if (
        $authRepository->account['approved_status'] !== 'pending' ||
        $authRepository->savedDrivingLicence !== null
    ) {
        throw new RuntimeException('A Courier without a licence was rejected or had a licence persisted.');
    }
});
$test('Courier registration requires an explicit licence answer', static function () use (
    $assertThrows,
    $authService,
    $courierRegistration
): void {
    $assertThrows(InvalidArgumentException::class, static function () use ($authService, $courierRegistration): void {
        $authService->register($courierRegistration, 'TestPassword123');
    });
});
$validLicence = [
    'number' => 'TEST-LIC-123',
    'expiry_date' => (new DateTimeImmutable('today'))->modify('+90 days')->format('Y-m-d'),
    'categories' => ['AM', 'B'],
];
// Validate licence data and reject invalid categories, dates, and duplicates.
$test('driving licence numbers accept international formats and trim outer spaces', static function () use (
    $assertThrows,
    $validLicence
): void {
    $licence = $validLicence;
    $licence['number'] = '  Ñ-AB123  ';
    $validated = \Movio\BLL\DrivingLicenceDataValidator::validate($licence);
    if ($validated['number'] !== 'Ñ-AB123') {
        throw new RuntimeException('The driving licence number was not trimmed before saving.');
    }

    foreach (['ABCD', '123', 'AB C1', 'AB/123', 'ABCDEFGHIJKLMNOPQRSTU'] as $number) {
        $licence['number'] = $number;
        $assertThrows(
            InvalidArgumentException::class,
            static fn() => \Movio\BLL\DrivingLicenceDataValidator::validate($licence)
        );
    }
});
$test('driving licence rejects a category outside the allowed set', static function () use (
    $assertThrows,
    $authService,
    $courierRegistration,
    $validLicence
): void {
    $licence = $validLicence;
    $licence['categories'] = ['INVALID'];
    $assertThrows(InvalidArgumentException::class, static function () use ($authService, $courierRegistration, $licence): void {
        $authService->register($courierRegistration, 'TestPassword123', 'yes', $licence);
    });
});
$test('driving licence rejects duplicate categories', static function () use (
    $assertThrows,
    $authService,
    $courierRegistration,
    $validLicence
): void {
    $licence = $validLicence;
    $licence['categories'] = ['B', 'B'];
    $assertThrows(InvalidArgumentException::class, static function () use ($authService, $courierRegistration, $licence): void {
        $authService->register($courierRegistration, 'TestPassword123', 'yes', $licence);
    });
});
$test('driving licence rejects an expired date', static function () use (
    $assertThrows,
    $authService,
    $courierRegistration,
    $validLicence
): void {
    $licence = $validLicence;
    $licence['expiry_date'] = (new DateTimeImmutable('yesterday'))->format('Y-m-d');
    $assertThrows(InvalidArgumentException::class, static function () use ($authService, $courierRegistration, $licence): void {
        $authService->register($courierRegistration, 'TestPassword123', 'yes', $licence);
    });
});
$test('driving licence rejects an invalid calendar date', static function () use (
    $assertThrows,
    $authService,
    $courierRegistration,
    $validLicence
): void {
    $licence = $validLicence;
    $licence['expiry_date'] = '2027-02-31';
    $assertThrows(InvalidArgumentException::class, static function () use ($authService, $courierRegistration, $licence): void {
        $authService->register($courierRegistration, 'TestPassword123', 'yes', $licence);
    });
});
$test('driving licence requires at least one category', static function () use (
    $assertThrows,
    $authService,
    $courierRegistration,
    $validLicence
): void {
    $licence = $validLicence;
    $licence['categories'] = [];
    $assertThrows(InvalidArgumentException::class, static function () use ($authService, $courierRegistration, $licence): void {
        $authService->register($courierRegistration, 'TestPassword123', 'yes', $licence);
    });
});
$test('driving licence requires a number', static function () use (
    $assertThrows,
    $authService,
    $courierRegistration,
    $validLicence
): void {
    $licence = $validLicence;
    $licence['number'] = ' ';
    $assertThrows(InvalidArgumentException::class, static function () use ($authService, $courierRegistration, $licence): void {
        $authService->register($courierRegistration, 'TestPassword123', 'yes', $licence);
    });
});
$test('non-Courier registration cannot persist driving licence data', static function () use (
    $assertThrows,
    $authService
): void {
    $client = [
        'username' => 'client-test',
        'email' => 'client-test@example.test',
        'name' => 'Client Test',
        'phone' => '123456789',
        'nif' => '245118321',
        'role' => 'client',
    ];
    $assertThrows(InvalidArgumentException::class, static function () use ($authService, $client): void {
        $authService->register($client, 'TestPassword123', 'yes');
    });
});
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $eligibilityPdo = new PDO('sqlite::memory:', '', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $eligibilityPdo->exec(
        'CREATE TABLE driving_licences (
            licence_id INTEGER PRIMARY KEY AUTOINCREMENT,
            courier_id INTEGER NOT NULL UNIQUE,
            expiry_date TEXT NOT NULL,
            approval_status TEXT NOT NULL
        )'
    );
    $eligibilityPdo->exec(
        'CREATE TABLE driving_licence_categories (
            licence_id INTEGER NOT NULL,
            category TEXT NOT NULL,
            PRIMARY KEY (licence_id, category)
        )'
    );
    $insertEligibilityLicence = static function (
        int $courierId,
        string $status,
        string $expiryDate,
        array $categories
    ) use ($eligibilityPdo): void {
        $statement = $eligibilityPdo->prepare(
            'INSERT INTO driving_licences (courier_id, expiry_date, approval_status)
             VALUES (:courier_id, :expiry_date, :approval_status)'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'expiry_date' => $expiryDate,
            'approval_status' => $status,
        ]);
        $licenceId = (int) $eligibilityPdo->lastInsertId();
        $categoryStatement = $eligibilityPdo->prepare(
            'INSERT INTO driving_licence_categories (licence_id, category)
             VALUES (:licence_id, :category)'
        );
        foreach ($categories as $category) {
            $categoryStatement->execute([
                'licence_id' => $licenceId,
                'category' => $category,
            ]);
        }
    };
    $futureExpiry = (new DateTimeImmutable('+1 year'))->format('Y-m-d');
    $insertEligibilityLicence(2, 'approved', $futureExpiry, ['A']);
    $insertEligibilityLicence(3, 'approved', $futureExpiry, ['B']);
    $insertEligibilityLicence(4, 'approved', $futureExpiry, ['C']);
    $insertEligibilityLicence(5, 'approved', $futureExpiry, ['A', 'B']);
    $insertEligibilityLicence(6, 'pending', $futureExpiry, ['A']);
    $insertEligibilityLicence(7, 'rejected', $futureExpiry, ['B']);
    $insertEligibilityLicence(
        8,
        'approved',
        (new DateTimeImmutable('yesterday'))->format('Y-m-d'),
        ['C']
    );
    $eligibilityService = new \Movio\BLL\DrivingLicenceVehicleEligibilityService(
        new \Movio\DAL\DrivingLicenceVehicleEligibilityRepository($eligibilityPdo)
    );
    // Exercise licence-based vehicle eligibility and document requirements.
    $test('driving licence categories govern the compatible vehicle types', static function () use (
        $eligibilityService
    ): void {
        $withoutLicence = $eligibilityService->getCourierEligibility(1);
        $categoryA = $eligibilityService->getCourierEligibility(2);
        $categoryB = $eligibilityService->getCourierEligibility(3);
        $categoryC = $eligibilityService->getCourierEligibility(4);
        $multipleCategories = $eligibilityService->getCourierEligibility(5);
        if (
            !$withoutLicence['vehicle_types']['Bike']['eligible'] ||
            $withoutLicence['vehicle_types']['Moto']['eligible'] ||
            !$categoryA['vehicle_types']['Moto']['eligible'] ||
            $categoryA['vehicle_types']['Van']['eligible'] ||
            !$categoryB['vehicle_types']['Van']['eligible'] ||
            !$categoryC['vehicle_types']['Truck']['eligible'] ||
            !$multipleCategories['vehicle_types']['Moto']['eligible'] ||
            !$multipleCategories['vehicle_types']['Van']['eligible'] ||
            $multipleCategories['vehicle_types']['Truck']['eligible']
        ) {
            throw new RuntimeException('Licence categories did not produce the configured vehicle eligibility.');
        }
    });
    $test('pending, rejected and expired driving licences block motorized vehicles', static function () use (
        $assertThrows,
        $eligibilityService
    ): void {
        foreach ([6 => 'Moto', 7 => 'Van', 8 => 'Truck', 1 => 'Moto'] as $courierId => $typeName) {
            $assertThrows(DomainException::class, static function () use (
                $eligibilityService,
                $courierId,
                $typeName
            ): void {
                $eligibilityService->requireEligibleType($courierId, $typeName);
            });
        }
        $eligibilityService->requireEligibleType(1, 'Bike');
    });
    $test('an approved licence that has expired no longer permits its category', static function () use (
        $eligibilityService
    ): void {
        $expired = $eligibilityService->getCourierEligibility(8);
        if (
            !$expired['licence']['expired'] ||
            $expired['licence']['approval_status'] !== 'approved' ||
            $expired['vehicle_types']['Truck']['eligible']
        ) {
            throw new RuntimeException('An expired previously-approved licence remained eligible.');
        }
    });
    $vehiclePolicyPdo = new PDO('sqlite::memory:', '', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $vehiclePolicyPdo->exec(
        'CREATE TABLE vehicle_types (
            type_id INTEGER PRIMARY KEY,
            type_name TEXT NOT NULL,
            max_weight_kg REAL NOT NULL,
            max_vol_m3 REAL NOT NULL
        );
        CREATE TABLE vehicles (
            vehicle_id INTEGER PRIMARY KEY AUTOINCREMENT,
            courier_id INTEGER NOT NULL,
            type_id INTEGER NOT NULL,
            license_plate TEXT NULL UNIQUE,
            model TEXT NOT NULL,
            max_weight_kg REAL NOT NULL,
            max_vol_m3 REAL NOT NULL,
            insurance_expiry_date TEXT NULL,
            inspection_expiry_date TEXT NULL,
            insurance_expiry_doc TEXT NULL,
            inspection_expiry_doc TEXT NULL,
            approval_status TEXT NOT NULL,
            documents_updated_at TEXT NULL
        );
        CREATE TABLE routes (
            route_id INTEGER PRIMARY KEY,
            vehicle_id INTEGER NOT NULL,
            status TEXT NOT NULL
        );
        INSERT INTO vehicle_types VALUES
            (1, "Bike", 25, 0.2),
            (2, "Moto", 30, 0.1)'
    );
    $vehiclePolicyStorage = new \Movio\Services\VehicleDocumentStorage();
    $courierVehicleService = new \Movio\BLL\CourierVehicleService(
        new \Movio\DAL\CourierVehicleRepository($vehiclePolicyPdo),
        $eligibilityService,
        $vehiclePolicyStorage
    );
    $test('Bike registration and route eligibility do not require insurance or inspection documents', static function () use (
        $courierVehicleService,
        $eligibilityService,
        $vehiclePolicyPdo,
        $vehiclePolicyStorage,
        $assertThrows
    ): void {
        $registered = $courierVehicleService->registerVehicle(
            1,
            [
                'license_plate' => '',
                'model' => 'City Bike',
                'type_id' => '1',
            ],
            []
        );
        if ($registered['license_plate'] !== null ||
            $registered['insurance_expiry_date'] !== null ||
            $registered['inspection_expiry_date'] !== null) {
            throw new RuntimeException('Bike registration unexpectedly stored a plate or document dates.');
        }
        $secondBike = $courierVehicleService->registerVehicle(
            1,
            [
                'license_plate' => '',
                'model' => 'Second City Bike',
                'type_id' => '1',
            ],
            []
        );
        if ($secondBike['license_plate'] !== null ||
            (int) $vehiclePolicyPdo->query(
                'SELECT COUNT(*) FROM vehicles WHERE type_id = 1 AND license_plate IS NULL'
            )->fetchColumn() !== 2) {
            throw new RuntimeException('Multiple Bikes could not be registered without unique plates.');
        }

        $updatedBike = $courierVehicleService->updateVehicle(1, [
            'vehicle_id' => (string) $registered['vehicle_id'],
            'license_plate' => '',
            'model' => 'Updated City Bike',
            'type_id' => '1',
        ], []);
        if (!$updatedBike['changed'] || $updatedBike['license_plate'] !== null) {
            throw new RuntimeException('A Bike could not be edited without a plate.');
        }

        $assertThrows(InvalidArgumentException::class, static function () use (
            $courierVehicleService
        ): void {
            $courierVehicleService->registerVehicle(1, [
                'license_plate' => '',
                'model' => 'City Moto',
                'type_id' => '2',
            ], []);
        });
        $assertThrows(InvalidArgumentException::class, static function () use (
            $courierVehicleService
        ): void {
            $futureExpiry = (new DateTimeImmutable('+1 year'))->format('Y-m-d');
            $courierVehicleService->registerVehicle(2, [
                'license_plate' => '12-AB-34',
                'model' => 'City Moto',
                'type_id' => '2',
                'insurance_expiry_date' => $futureExpiry,
                'inspection_expiry_date' => $futureExpiry,
            ], []);
        });

        $vehiclePolicyPdo->exec(
            'UPDATE vehicles SET approval_status = "approved" WHERE vehicle_id = ' .
            (int) $registered['vehicle_id']
        );
        $vehicleData = array_values(array_filter(
            $courierVehicleService->getVehicleData(1)['vehicles'],
            static fn(array $vehicle): bool =>
                (int) $vehicle['vehicle_id'] === (int) $registered['vehicle_id']
        ))[0] ?? null;
        if ($vehicleData === null ||
            $vehicleData['insurance_document_status'] !== 'not_required' ||
            $vehicleData['inspection_document_status'] !== 'not_required' ||
            !$vehicleData['documents_eligible']) {
            throw new RuntimeException('Bike document status was not reported as not required.');
        }
        $bike = $courierVehicleService->getApprovedVehicle(1, (int) $registered['vehicle_id']);
        if ($bike === false || !$courierVehicleService->hasValidDocuments($bike)) {
            throw new RuntimeException('An approved Bike without vehicle documents was not eligible.');
        }

        $routePool = new \Movio\BLL\RoutePoolService(
            new \Movio\DAL\RoutePoolRepository($vehiclePolicyPdo),
            $eligibilityService,
            $vehiclePolicyStorage
        );
        $routeVehicle = $routePool->requireApprovedVehicle(1, (int) $registered['vehicle_id']);
        if ($routeVehicle['type_name'] !== 'Bike') {
            throw new RuntimeException('The Bike was not available for route assignment.');
        }

        $motorizedVehicle = [
            'type_name' => 'Moto',
            'insurance_expiry_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
            'inspection_expiry_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
            'insurance_expiry_doc' => null,
            'inspection_expiry_doc' => null,
        ];
        if ($courierVehicleService->hasValidDocuments($motorizedVehicle)) {
            throw new RuntimeException('A motorized vehicle without documents was treated as eligible.');
        }
    });
    $test('CSV vehicle import permits multiple Bikes without license plates', static function (): void {
        $pdo = new PDO('sqlite::memory:', '', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec(
            'CREATE TABLE users (user_id INTEGER PRIMARY KEY, email TEXT NOT NULL, role TEXT NOT NULL);
             CREATE TABLE vehicle_types (
                type_id INTEGER PRIMARY KEY,
                type_name TEXT NOT NULL,
                max_weight_kg REAL NOT NULL,
                max_vol_m3 REAL NOT NULL
             );
             CREATE TABLE vehicles (
                vehicle_id INTEGER PRIMARY KEY AUTOINCREMENT,
                courier_id INTEGER NOT NULL,
                type_id INTEGER NOT NULL,
                license_plate TEXT NULL UNIQUE,
                model TEXT NOT NULL,
                max_weight_kg REAL NOT NULL,
                max_vol_m3 REAL NOT NULL,
                insurance_expiry_date TEXT NULL,
                inspection_expiry_date TEXT NULL,
                approval_status TEXT NOT NULL
             );
             INSERT INTO users VALUES (1, "bike@example.test", "courier");
             INSERT INTO vehicle_types VALUES (1, "Bike", 25, 0.2)'
        );
        $path = tempnam(sys_get_temp_dir(), 'movio-bike-csv-');
        if ($path === false) {
            throw new RuntimeException('Could not create the temporary Bike CSV test file.');
        }
        try {
            if (file_put_contents(
                $path,
                "courier_email,type_name,license_plate,model,insurance_expiry_date,inspection_expiry_date\n" .
                "bike@example.test,Bike,,City Bike,,\n" .
                "bike@example.test,Bike,,Second City Bike,,\n"
            ) === false) {
                throw new RuntimeException('Could not write the temporary Bike CSV test file.');
            }
            $imported = (new \Movio\BLL\CsvService(
                new \Movio\DAL\CsvRepository($pdo)
            ))->import('vehicles', $path);
            $nullPlateCount = (int) $pdo->query(
                'SELECT COUNT(*) FROM vehicles WHERE license_plate IS NULL'
            )->fetchColumn();
            if ($imported !== 2 || $nullPlateCount !== 2) {
                throw new RuntimeException('CSV import did not preserve multiple plate-less Bikes.');
            }
        } finally {
            unlink($path);
        }
    });
    $routeStartPdo = new PDO('sqlite::memory:', '', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $routeStartPdo->exec(
        'CREATE TABLE users (
            user_id INTEGER PRIMARY KEY,
            role TEXT NOT NULL,
            approved_status TEXT NOT NULL
        );
        CREATE TABLE vehicle_types (
            type_id INTEGER PRIMARY KEY,
            type_name TEXT NOT NULL,
            max_weight_kg REAL NOT NULL,
            max_vol_m3 REAL NOT NULL
        );
        CREATE TABLE vehicles (
            vehicle_id INTEGER PRIMARY KEY,
            type_id INTEGER NOT NULL,
            approval_status TEXT NOT NULL,
            insurance_expiry_date TEXT NULL,
            inspection_expiry_date TEXT NULL,
            insurance_expiry_doc TEXT NULL,
            inspection_expiry_doc TEXT NULL
        );
        CREATE TABLE routes (
            route_id INTEGER PRIMARY KEY,
            courier_id INTEGER NOT NULL,
            vehicle_id INTEGER NOT NULL,
            status TEXT NOT NULL
        );
        CREATE TABLE orders (
            order_id INTEGER PRIMARY KEY,
            route_id INTEGER NOT NULL,
            status TEXT NOT NULL,
            completed_at TEXT NULL,
            reassignment_required INTEGER NOT NULL DEFAULT 0,
            assignment_generation INTEGER NOT NULL DEFAULT 1,
            reassignment_excluded_courier_id INTEGER NULL,
            origin_lat REAL NULL,
            origin_long REAL NULL,
            dest_lat REAL NULL,
            dest_long REAL NULL
        );
        INSERT INTO users VALUES
            (1, "courier", "approved"),
            (2, "courier", "approved");
        INSERT INTO vehicle_types VALUES
            (1, "Bike", 25, 0.2),
            (2, "Moto", 30, 0.1);
        INSERT INTO vehicles VALUES
            (1, 1, "approved", NULL, NULL, NULL, NULL),
            (2, 2, "approved", NULL, NULL, NULL, NULL);
        INSERT INTO routes VALUES
            (1, 1, 1, "planning"),
            (2, 2, 2, "planning")'
    );
    $routeLifecycle = new \Movio\BLL\CourierRouteLifecycleService(
        new \Movio\DAL\CourierRouteLifecycleRepository($routeStartPdo),
        new \Movio\Services\EpodStorage(),
        $eligibilityService,
        $vehiclePolicyStorage
    );
    $test('Bike route start passes document checks while motorized routes still require documents', static function () use (
        $routeLifecycle
    ): void {
        try {
            $routeLifecycle->transition('start_route', 1, null, 1);
            throw new RuntimeException('An empty Bike route unexpectedly started.');
        } catch (DomainException $exception) {
            if ($exception->getMessage() !== 'A route must contain at least one order before it can start.') {
                throw new RuntimeException('Bike route start was blocked before reaching the order check: ' .
                    $exception->getMessage());
            }
        }

        try {
            $routeLifecycle->transition('start_route', 2, null, 2);
            throw new RuntimeException('A motorized route without documents unexpectedly passed validation.');
        } catch (DomainException $exception) {
            if ($exception->getMessage() !==
                'The route vehicle needs valid, unexpired insurance and inspection documents.') {
                throw new RuntimeException('The motorized route failed for an unexpected reason: ' .
                    $exception->getMessage());
            }
        }
    });

    $registrationPdo = new PDO('sqlite::memory:', '', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $registrationPdo->exec(
        'CREATE TABLE users (
            user_id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            email TEXT NOT NULL,
            name TEXT NOT NULL,
            phone TEXT,
            nif TEXT,
            role TEXT NOT NULL,
            approved_status TEXT NOT NULL,
            review_comment TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );
    $registrationPdo->exec(
        'CREATE TABLE driving_licences (
            licence_id INTEGER PRIMARY KEY AUTOINCREMENT,
            courier_id INTEGER NOT NULL UNIQUE,
            licence_number TEXT NOT NULL,
            expiry_date TEXT NOT NULL,
            approval_status TEXT NOT NULL DEFAULT "pending",
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (courier_id) REFERENCES users (user_id)
        )'
    );
    $registrationPdo->exec(
        "CREATE TABLE driving_licence_categories (
            licence_id INTEGER NOT NULL,
            category TEXT NOT NULL CHECK (
                category IN ('AM', 'A1', 'A2', 'A', 'B1', 'B', 'BE', 'C1', 'C1E', 'C', 'CE')
            ),
            PRIMARY KEY (licence_id, category),
            FOREIGN KEY (licence_id) REFERENCES driving_licences (licence_id)
        )"
    );
    $registrationPdo->exec(
        'CREATE TABLE routes (
            route_id INTEGER PRIMARY KEY AUTOINCREMENT,
            courier_id INTEGER NOT NULL,
            status TEXT NOT NULL
        )'
    );
    $registrationRepository = new \Movio\DAL\AuthRepository($registrationPdo);
    // Cover licence persistence, courier updates, and staff review decisions.
    $test('database registration persists a Courier licence and multiple categories', static function () use (
        $registrationPdo,
        $registrationRepository,
        $courierRegistration,
        $validLicence
    ): void {
        $account = $courierRegistration + [
            'approved_status' => 'pending',
            'review_comment' => 'Application awaiting Staff approval.',
        ];
        $licence = $validLicence;
        $userId = $registrationRepository->createAccount($account, password_hash('TestPassword123', PASSWORD_DEFAULT), $licence);
        $savedLicence = $registrationPdo->query(
            'SELECT approval_status, licence_number FROM driving_licences WHERE courier_id = ' . $userId
        )->fetch();
        $savedCategories = $registrationPdo->query(
            'SELECT category FROM driving_licence_categories
             WHERE licence_id = (SELECT licence_id FROM driving_licences WHERE courier_id = ' . $userId . ')
             ORDER BY category'
        )->fetchAll(PDO::FETCH_COLUMN);
        if (
            $savedLicence === false ||
            $savedLicence['approval_status'] !== 'pending' ||
            $savedLicence['licence_number'] !== $validLicence['number'] ||
            $savedCategories !== ['AM', 'B']
        ) {
            throw new RuntimeException('Licence details or multiple categories were not stored correctly.');
        }
    });
    $staffLicenceRepository = new \Movio\DAL\StaffDrivingLicenceReviewRepository($registrationPdo);
    $staffLicenceService = new \Movio\BLL\StaffDrivingLicenceReviewService($staffLicenceRepository);
    $insertTestCourier = static function (string $username, string $email, string $status) use ($registrationPdo): int {
        $statement = $registrationPdo->prepare(
            'INSERT INTO users (username, password_hash, email, name, role, approved_status)
             VALUES (:username, :password_hash, :email, :name, :role, :approved_status)'
        );
        $statement->execute([
            'username' => $username,
            'password_hash' => 'test-hash',
            'email' => $email,
            'name' => $username,
            'role' => 'courier',
            'approved_status' => $status,
        ]);
        return (int) $registrationPdo->lastInsertId();
    };
    $insertLicence = static function (int $courierId, string $number, string $expiryDate) use ($registrationPdo): int {
        $statement = $registrationPdo->prepare(
            'INSERT INTO driving_licences (courier_id, licence_number, expiry_date)
             VALUES (:courier_id, :licence_number, :expiry_date)'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'licence_number' => $number,
            'expiry_date' => $expiryDate,
        ]);
        return (int) $registrationPdo->lastInsertId();
    };
    $insertLicenceCategory = static function (int $licenceId, string $category) use ($registrationPdo): void {
        $statement = $registrationPdo->prepare(
            'INSERT INTO driving_licence_categories (licence_id, category) VALUES (:licence_id, :category)'
        );
        $statement->execute(['licence_id' => $licenceId, 'category' => $category]);
    };
    $courierDrivingLicenceService = new \Movio\BLL\CourierDrivingLicenceService(
        $registrationPdo,
        new \Movio\DAL\CourierDrivingLicenceRepository($registrationPdo),
        new \Movio\BLL\DrivingLicenceVehicleEligibilityService(
            new \Movio\DAL\DrivingLicenceVehicleEligibilityRepository($registrationPdo)
        )
    );
    $test('Courier can add a licence and gets eligibility after Staff approval', static function () use (
        $registrationPdo,
        $courierDrivingLicenceService,
        $staffLicenceService,
        $insertTestCourier
    ): void {
        $courierId = $insertTestCourier('profile-licence-courier', 'profile-licence@example.test', 'approved');
        $payload = [
            'licence_number' => 'PROFILE-LICENCE-001',
            'categories' => ['A'],
            'expiry_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
        ];
        $submitted = $courierDrivingLicenceService->saveOwnLicence($courierId, $payload);
        if (
            !$submitted['changed'] ||
            $submitted['licence']['approval_status'] !== 'pending' ||
            $submitted['allowed_vehicle_types'] !== ['Bike']
        ) {
            throw new RuntimeException('A new licence was not saved pending or did not restrict motorized vehicles.');
        }
        $accountStatus = $registrationPdo->prepare(
            'SELECT approved_status FROM users WHERE user_id = :user_id'
        );
        $accountStatus->execute(['user_id' => $courierId]);
        if ($accountStatus->fetchColumn() !== 'approved') {
            throw new RuntimeException('Adding a licence changed the Courier account approval.');
        }

        $staffLicenceService->decide($courierId, 'approved');
        $afterApproval = $courierDrivingLicenceService->getOwnLicence($courierId);
        if (
            $afterApproval['licence']['approval_status'] !== 'approved' ||
            $afterApproval['allowed_vehicle_types'] !== ['Bike', 'Moto']
        ) {
            throw new RuntimeException('Staff approval did not refresh the Courier vehicle eligibility.');
        }

        $unchanged = $courierDrivingLicenceService->saveOwnLicence($courierId, $payload);
        if (
            $unchanged['changed'] ||
            $unchanged['licence']['approval_status'] !== 'approved'
        ) {
            throw new RuntimeException('An unchanged licence did not preserve its approval status.');
        }

        $changed = $courierDrivingLicenceService->saveOwnLicence($courierId, [
            'licence_number' => 'P-001-UPDATED',
            'categories' => ['B'],
            'expiry_date' => (new DateTimeImmutable('+2 years'))->format('Y-m-d'),
        ]);
        if (
            !$changed['changed'] ||
            $changed['licence']['approval_status'] !== 'pending' ||
            $changed['allowed_vehicle_types'] !== ['Bike']
        ) {
            throw new RuntimeException('Changing an approved licence did not return it to pending.');
        }
        $staffLicenceService->decide($courierId, 'approved');
        $afterUpdatedApproval = $courierDrivingLicenceService->getOwnLicence($courierId);
        if ($afterUpdatedApproval['allowed_vehicle_types'] !== ['Bike', 'Van']) {
            throw new RuntimeException('The changed approved categories did not restore Van eligibility.');
        }
    });
    $test('Changed and rejected licence details return to Staff review', static function () use (
        $registrationPdo,
        $courierDrivingLicenceService,
        $staffLicenceService,
        $insertTestCourier,
        $insertLicence,
        $insertLicenceCategory
    ): void {
        $courierId = $insertTestCourier('profile-rejected-courier', 'profile-rejected@example.test', 'approved');
        $licenceId = $insertLicence($courierId, 'PROFILE-LICENCE-002', '2099-12-31');
        $insertLicenceCategory($licenceId, 'A');
        $staffLicenceService->decide($courierId, 'rejected');

        $updated = $courierDrivingLicenceService->saveOwnLicence($courierId, [
            'licence_number' => 'P-002-CORRECTED',
            'categories' => ['B', 'C'],
            'expiry_date' => (new DateTimeImmutable('+2 years'))->format('Y-m-d'),
        ]);
        if (
            !$updated['changed'] ||
            $updated['licence']['approval_status'] !== 'pending' ||
            $updated['licence']['categories'] !== ['B', 'C'] ||
            $updated['allowed_vehicle_types'] !== ['Bike']
        ) {
            throw new RuntimeException('Corrected licence details did not return to pending Staff review.');
        }

        $review = null;
        foreach ($staffLicenceService->getCourierReviews()['couriers'] as $courier) {
            if ((int) $courier['user_id'] === $courierId) {
                $review = $courier;
                break;
            }
        }
        if (
            $review === null ||
            $review['licence_approval_status'] !== 'pending' ||
            $review['categories'] !== ['B', 'C']
        ) {
            throw new RuntimeException('Staff review did not expose the corrected pending licence.');
        }
        $staffLicenceService->decide($courierId, 'approved');
        $afterApproval = $courierDrivingLicenceService->getOwnLicence($courierId);
        if ($afterApproval['allowed_vehicle_types'] !== ['Bike', 'Van', 'Truck']) {
            throw new RuntimeException('Approving updated categories did not restore compatible vehicle types.');
        }
    });
    $test('Expired licence can be renewed and becomes pending', static function () use (
        $assertThrows,
        $courierDrivingLicenceService,
        $insertTestCourier,
        $insertLicence
    ): void {
        $courierId = $insertTestCourier('profile-expired-courier', 'profile-expired@example.test', 'approved');
        $insertLicence($courierId, 'PROFILE-LICENCE-003', '2000-01-01');
        $assertThrows(InvalidArgumentException::class, static function () use (
            $courierDrivingLicenceService,
            $courierId
        ): void {
            $courierDrivingLicenceService->saveOwnLicence($courierId, [
                'licence_number' => 'PROFILE-LICENCE-003',
                'categories' => ['C'],
                'expiry_date' => '2000-01-01',
            ]);
        });
        $renewed = $courierDrivingLicenceService->saveOwnLicence($courierId, [
            'licence_number' => 'PROFILE-LICENCE-003',
            'categories' => ['C'],
            'expiry_date' => (new DateTimeImmutable('+1 year'))->format('Y-m-d'),
        ]);
        if (
            !$renewed['changed'] ||
            $renewed['licence']['approval_status'] !== 'pending' ||
            $renewed['licence']['expired']
        ) {
            throw new RuntimeException('An expired licence was not renewed and submitted for review.');
        }
    });
    $test('Active route blocks licence changes and untrusted fields are rejected', static function () use (
        $assertThrows,
        $registrationPdo,
        $courierDrivingLicenceService,
        $insertTestCourier,
        $insertLicence,
        $insertLicenceCategory
    ): void {
        $courierId = $insertTestCourier('profile-active-route-courier', 'profile-active-route@example.test', 'approved');
        $licenceId = $insertLicence($courierId, 'PROFILE-LICENCE-004', '2099-12-31');
        $insertLicenceCategory($licenceId, 'B');
        $registrationPdo->prepare(
            'INSERT INTO routes (courier_id, status) VALUES (:courier_id, :status)'
        )->execute(['courier_id' => $courierId, 'status' => 'active']);
        if (!$courierDrivingLicenceService->getOwnLicence($courierId)['route_active']) {
            throw new RuntimeException('An active route was not reported to the Courier profile.');
        }

        $assertThrows(DomainException::class, static function () use (
            $courierDrivingLicenceService,
            $courierId
        ): void {
            $courierDrivingLicenceService->saveOwnLicence($courierId, [
                'licence_number' => 'P-004-CHANGED',
                'categories' => ['B'],
                'expiry_date' => '2099-12-31',
            ]);
        });
        $assertThrows(InvalidArgumentException::class, static function () use (
            $courierDrivingLicenceService,
            $courierId
        ): void {
            $courierDrivingLicenceService->saveOwnLicence($courierId, [
                'licence_number' => 'P-004-CHANGED',
                'categories' => ['B'],
                'expiry_date' => '2099-12-31',
                'approval_status' => 'approved',
                'courier_id' => $courierId,
            ]);
        });
        $licence = $courierDrivingLicenceService->getOwnLicence($courierId)['licence'];
        if (
            $licence['licence_number'] !== 'PROFILE-LICENCE-004' ||
            $licence['approval_status'] !== 'pending'
        ) {
            throw new RuntimeException('A blocked or untrusted licence update changed stored data.');
        }
    });
    $test('Licence and category updates roll back together on persistence failure', static function () use (
        $assertThrows,
        $registrationPdo,
        $courierDrivingLicenceService,
        $insertTestCourier,
        $insertLicence,
        $insertLicenceCategory
    ): void {
        $courierId = $insertTestCourier('profile-rollback-courier', 'profile-rollback@example.test', 'approved');
        $licenceId = $insertLicence($courierId, 'PROFILE-LICENCE-005', '2099-12-31');
        $insertLicenceCategory($licenceId, 'B');
        $registrationPdo->exec(
            "CREATE TRIGGER reject_test_category
             BEFORE INSERT ON driving_licence_categories
             WHEN NEW.category = 'CE'
             BEGIN
                 SELECT RAISE(ABORT, 'simulated category insert failure');
             END"
        );
        try {
            $assertThrows(PDOException::class, static function () use (
                $courierDrivingLicenceService,
                $courierId
            ): void {
                $courierDrivingLicenceService->saveOwnLicence($courierId, [
                    'licence_number' => 'P-005-UPDATED',
                    'categories' => ['CE'],
                    'expiry_date' => '2099-12-31',
                ]);
            });
        } finally {
            $registrationPdo->exec('DROP TRIGGER reject_test_category');
        }

        $storedLicence = $registrationPdo->prepare(
            'SELECT licence_number, approval_status FROM driving_licences WHERE courier_id = :courier_id'
        );
        $storedLicence->execute(['courier_id' => $courierId]);
        $storedCategories = $registrationPdo->prepare(
            'SELECT category FROM driving_licence_categories WHERE licence_id = :licence_id'
        );
        $storedCategories->execute(['licence_id' => $licenceId]);
        if (
            $storedLicence->fetch() !== [
                'licence_number' => 'PROFILE-LICENCE-005',
                'approval_status' => 'pending',
            ] ||
            $storedCategories->fetchAll(PDO::FETCH_COLUMN) !== ['B']
        ) {
            throw new RuntimeException('A failed update left partially updated licence data.');
        }
    });
    $test('Staff licence list includes Couriers without a licence and declared categories', static function () use (
        $registrationPdo,
        $staffLicenceService,
        $insertTestCourier
    ): void {
        $noLicenceId = $insertTestCourier(
            'approved-no-licence-courier',
            'approved-no-licence@example.test',
            'approved'
        );
        $result = $staffLicenceService->getCourierReviews();
        $noLicence = null;
        $registeredLicence = null;
        foreach ($result['couriers'] as $courier) {
            if ((int) $courier['user_id'] === $noLicenceId) {
                $noLicence = $courier;
            }
            if ($courier['email'] === 'courier-test@example.test') {
                $registeredLicence = $courier;
            }
        }
        if (
            $noLicence === null ||
            $noLicence['has_driving_licence'] !== false ||
            $noLicence['account_approval_status'] !== 'approved' ||
            $registeredLicence === null ||
            $registeredLicence['categories'] !== ['AM', 'B'] ||
            $registeredLicence['licence_approval_status'] !== 'pending'
        ) {
            throw new RuntimeException('Staff review did not expose a licence-less Courier and a pending licence.');
        }
    });
    $test('Staff licence approval persists independently from Courier account approval', static function () use (
        $registrationPdo,
        $staffLicenceService
    ): void {
        $courierId = (int) $registrationPdo->query(
            "SELECT user_id FROM users WHERE email = 'courier-test@example.test'"
        )->fetchColumn();
        $staffLicenceService->decide($courierId, 'approved');
        $courier = $registrationPdo->query(
            'SELECT users.approved_status AS account_status, driving_licences.approval_status AS licence_status
             FROM users INNER JOIN driving_licences ON driving_licences.courier_id = users.user_id
             WHERE users.user_id = ' . $courierId
        )->fetch();
        if (
            $courier === false ||
            $courier['account_status'] !== 'pending' ||
            $courier['licence_status'] !== 'approved'
        ) {
            throw new RuntimeException('Approving a licence changed the account status or was not persisted.');
        }
        $refreshed = $staffLicenceService->getCourierReviews();
        foreach ($refreshed['couriers'] as $review) {
            if ((int) $review['user_id'] === $courierId && $review['licence_approval_status'] === 'approved') {
                return;
            }
        }
        throw new RuntimeException('The saved licence decision did not persist across a subsequent read.');
    });
    $test('Staff can reject a pending driving licence', static function () use (
        $registrationPdo,
        $staffLicenceService,
        $insertTestCourier,
        $insertLicence
    ): void {
        $courierId = $insertTestCourier('reject-licence-courier', 'reject-licence@example.test', 'approved');
        $insertLicence($courierId, 'REJECT-LICENCE-123', '2099-12-31');
        $staffLicenceService->decide($courierId, 'rejected');
        $status = $registrationPdo->query(
            'SELECT approval_status FROM driving_licences WHERE courier_id = ' . $courierId
        )->fetchColumn();
        if ($status !== 'rejected') {
            throw new RuntimeException('The rejected licence status was not persisted.');
        }
    });
    $test('Staff licence decisions are limited to registered Couriers and valid decisions', static function () use (
        $assertThrows,
        $registrationPdo,
        $staffLicenceService
    ): void {
        $statement = $registrationPdo->prepare(
            'INSERT INTO users (username, password_hash, email, name, role, approved_status)
             VALUES (:username, :password_hash, :email, :name, :role, :approved_status)'
        );
        $statement->execute([
            'username' => 'client-with-invalid-licence',
            'password_hash' => 'test-hash',
            'email' => 'client-with-invalid-licence@example.test',
            'name' => 'Client With Invalid Licence',
            'role' => 'client',
            'approved_status' => 'approved',
        ]);
        $clientId = (int) $registrationPdo->lastInsertId();
        $licenceId = $registrationPdo->prepare(
            'INSERT INTO driving_licences (courier_id, licence_number, expiry_date)
             VALUES (:courier_id, :licence_number, :expiry_date)'
        );
        $licenceId->execute([
            'courier_id' => $clientId,
            'licence_number' => 'CLIENT-INVALID-LICENCE',
            'expiry_date' => '2099-12-31',
        ]);
        $assertThrows(OutOfBoundsException::class, static function () use ($staffLicenceService, $clientId): void {
            $staffLicenceService->decide($clientId, 'approved');
        });
        $assertThrows(InvalidArgumentException::class, static function () use ($staffLicenceService, $clientId): void {
            $staffLicenceService->decide($clientId, 'pending');
        });
        $status = $registrationPdo->query(
            "SELECT approval_status FROM driving_licences WHERE licence_number = 'CLIENT-INVALID-LICENCE'"
        )->fetchColumn();
        if ($status !== 'pending') {
            throw new RuntimeException('A non-Courier licence or invalid decision changed approval state.');
        }
    });
    $test('Staff cannot approve an expired driving licence', static function () use (
        $assertThrows,
        $staffLicenceService,
        $registrationPdo,
        $insertTestCourier,
        $insertLicence
    ): void {
        $courierId = $insertTestCourier('expired-licence-courier', 'expired-licence@example.test', 'approved');
        $insertLicence($courierId, 'EXPIRED-LICENCE-123', '2000-01-01');
        $assertThrows(DomainException::class, static function () use ($staffLicenceService, $courierId): void {
            $staffLicenceService->decide($courierId, 'approved');
        });
        $status = $registrationPdo->query(
            'SELECT approval_status FROM driving_licences WHERE courier_id = ' . $courierId
        )->fetchColumn();
        if ($status !== 'pending') {
            throw new RuntimeException('An expired licence was changed despite a rejected approval attempt.');
        }
    });
    $test('database registration rolls back the account and licence on category failure', static function () use (
        $assertThrows,
        $registrationPdo,
        $registrationRepository,
        $courierRegistration,
        $validLicence
    ): void {
        $account = array_merge($courierRegistration, [
            'username' => 'rollback-courier',
            'email' => 'rollback-courier@example.test',
            'approved_status' => 'pending',
            'review_comment' => null,
        ]);
        $licence = $validLicence;
        $licence['number'] = 'ROLLBACK-LICENCE-NUMBER';
        $licence['categories'] = ['INVALID'];
        $assertThrows(PDOException::class, static function () use ($registrationRepository, $account, $licence): void {
            $registrationRepository->createAccount($account, password_hash('TestPassword123', PASSWORD_DEFAULT), $licence);
        });
        $remainingAccounts = (int) $registrationPdo->query(
            "SELECT COUNT(*) FROM users WHERE username = 'rollback-courier'"
        )->fetchColumn();
        $remainingLicences = (int) $registrationPdo->query(
            "SELECT COUNT(*) FROM driving_licences WHERE licence_number = 'ROLLBACK-LICENCE-NUMBER'"
        )->fetchColumn();
        if ($remainingAccounts !== 0 || $remainingLicences !== 0) {
            throw new RuntimeException('A failed licence/category insert left partial registration data.');
        }
    });
}

// PDO statement test double that returns configured courier-history rows.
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

// PDO test double that verifies courier-history queries are scoped to the route owner.
class MovioTestCourierOrderHistoryPDO extends PDO
{
    private array $rows;
    public ?MovioTestCourierOrderHistoryStatement $statement = null;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    // Reject history queries that omit courier ownership before returning fixture rows.
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (strpos($query, 'assigned_route.courier_id = :courier_id') === false) {
            throw new RuntimeException('Completed history must be scoped to the Courier route owner.');
        }

        $this->statement = new MovioTestCourierOrderHistoryStatement($this->rows);
        return $this->statement;
    }
}

// PDO statement test double for configured RTO order, load, and update results.
class MovioTestRtoStatement extends PDOStatement
{
    private array|false $order;
    private array $rows;
    private int $affectedRows;

    public function __construct(array|false $order, array $rows = [], int $affectedRows = 0)
    {
        $this->order = $order;
        $this->rows = $rows;
        $this->affectedRows = $affectedRows;
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->order;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }

    public function rowCount(): int
    {
        return $this->affectedRows;
    }
}

// PDO test double that records RTO weight updates and reassignment markers.
class MovioTestRtoPDO extends PDO
{
    private array|false $order;
    private array $declaredLoad;
    private array $routeCapacityRows;
    public int $weightUpdates = 0;
    public bool $reassignmentMarked = false;

    public function __construct(
        array|false $order,
        array $declaredLoad = ['weight_kg' => 10.0, 'volume_m3' => 0.1],
        array $routeCapacityRows = []
    )
    {
        $this->order = $order;
        $this->declaredLoad = $declaredLoad;
        $this->routeCapacityRows = $routeCapacityRows;
    }

    // Route RTO repository query patterns to the corresponding in-memory fixture result.
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (strpos($query, 'assigned.status NOT IN') !== false) {
            return new MovioTestRtoStatement(false, $this->routeCapacityRows);
        }
        if (strpos($query, 'SET reassignment_required = 1') !== false) {
            $this->reassignmentMarked = true;
            return new MovioTestRtoStatement(false, [], 1);
        }
        if (
            strpos($query, 'assigned.actual_weight_kg') === false ||
            strpos($query, 'assigned.weighed_at') === false
        ) {
            if (strpos($query, 'COALESCE(SUM(weight_kg), 0)') !== false) {
                return new MovioTestRtoStatement($this->declaredLoad);
            }
            if (strpos($query, 'SET actual_weight_kg') !== false) {
                $this->weightUpdates++;
                return new MovioTestRtoStatement(false);
            }
            throw new RuntimeException('The RTO service made an unexpected repository query.');
        }

        return new MovioTestRtoStatement($this->order);
    }
}

// PDO statement test double that forwards RTO resolution operations to its fixture.
class MovioTestRtoResolutionStatement extends PDOStatement
{
    private MovioTestRtoResolutionPDO $pdo;
    private string $query;
    private array|false $result = false;
    private int $affectedRows = 0;

    public function __construct(MovioTestRtoResolutionPDO $pdo, string $query)
    {
        $this->pdo = $pdo;
        $this->query = $query;
    }

    public function execute(?array $params = null): bool
    {
        [$this->result, $this->affectedRows] = $this->pdo->executeStatement($this->query, $params ?? []);
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->result;
    }

    public function rowCount(): int
    {
        return $this->affectedRows;
    }
}

// In-memory PDO fixture for testing incident and order-status resolution together.
class MovioTestRtoResolutionPDO extends PDO
{
    public array $incident;
    public string $orderStatus = 'rto_hold';
    public array $statusLog = [];

    public function __construct(string $previousOrderStatus)
    {
        $this->incident = [
            'incident_id' => 5,
            'order_id' => 17,
            'status' => 'awaiting_payment',
            'resolution' => 'return',
            'previous_order_status' => $previousOrderStatus,
            'order_status' => 'rto_hold',
        ];
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new MovioTestRtoResolutionStatement($this, $query);
    }

    // Apply supported RTO update statements to the in-memory fixture state.
    public function executeStatement(string $query, array $params): array
    {
        if (strpos($query, 'SELECT incident.incident_id, incident.order_id, incident.status') !== false) {
            return [$this->incident, 0];
        }
        if (strpos($query, 'UPDATE orders') !== false) {
            if ($this->orderStatus !== $params['old_status']) {
                return [false, 0];
            }
            $this->orderStatus = $params['new_status'];
            return [false, 1];
        }
        if (strpos($query, 'UPDATE rto_incidents') !== false) {
            if ($this->incident['status'] !== $params['awaiting_status']) {
                return [false, 0];
            }
            $this->incident['status'] = $params['resolved_status'];
            $this->incident['resolution'] = $params['resolution'];
            return [false, 1];
        }
        if (strpos($query, 'INSERT INTO order_status_log') !== false) {
            $this->statusLog[] = $params['status_name'];
            return [false, 1];
        }
        throw new RuntimeException('The RTO resolution made an unexpected repository query.');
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
    [
        'order_id' => 78,
        'origin' => '41.300000, -8.800000',
        'destination' => '41.400000, -8.900000',
        'origin_lat' => '41.300000',
        'origin_long' => '-8.800000',
        'dest_lat' => '41.400000',
        'dest_long' => '-8.900000',
        'completed_at' => '2026-12-02 10:30:00',
        'route_id' => 13,
        'route_status' => 'completed',
        'route_created_at' => '2026-12-02 09:00:00',
        'vehicle_id' => 9,
        'vehicle_model' => 'City Bike',
        'license_plate' => null,
        'vehicle_type' => 'Bike',
        'proof_type' => null,
        'proof_submitted_at' => null,
        'proof_available' => 0,
        'product_id' => null,
        'description' => null,
        'category' => null,
        'weight_kg' => null,
        'volume_m3' => null,
    ],
];
$historyPdo = new MovioTestCourierOrderHistoryPDO($historyRows);
$historyService = new \Movio\BLL\CourierOrderHistoryService(
    new \Movio\DAL\CourierOrderHistoryRepository($historyPdo)
);
// Confirm courier history and client tracking remain owner-scoped.
$test('completed Courier history includes order details and scopes by session Courier', static function () use (
    $historyService,
    $historyPdo
): void {
    $deliveries = $historyService->getCompletedDeliveries(3);
    $delivery = $deliveries[0] ?? null;
    $bikeDelivery = $deliveries[1] ?? null;
    if (
        count($deliveries) !== 2 ||
        $delivery['origin'] !== '41.100000, -8.600000' ||
        $delivery['destination'] !== '41.200000, -8.700000' ||
        $delivery['completed_at'] !== '2026-12-01 10:30:00' ||
        $delivery['product_count'] !== 2 ||
        abs($delivery['weight_kg'] - 3.0) > 0.0001 ||
        abs($delivery['volume_m3'] - 0.034) > 0.0001 ||
        $delivery['route']['id'] !== 12 ||
        $delivery['vehicle']['license_plate'] !== 'AA-00-AA' ||
        $bikeDelivery['vehicle']['license_plate'] !== null ||
        $bikeDelivery['vehicle']['type_name'] !== 'Bike' ||
        $delivery['proof_type'] !== 'photo' ||
        $historyPdo->statement?->parameters !== [
            'courier_id' => 3,
            'status' => 'completed',
        ]
    ) {
        throw new RuntimeException('The completed-delivery history omitted required data or ignored Courier scope.');
    }
});

$test('Client tracking returns owned order data, logged statuses and proof without private paths', static function () use (
    $assertThrows
): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec(
        'CREATE TABLE orders (
            order_id INTEGER PRIMARY KEY,
            client_id INTEGER NOT NULL,
            route_id INTEGER NULL,
            origin_lat REAL NOT NULL,
            origin_long REAL NOT NULL,
            dest_lat REAL NOT NULL,
            dest_long REAL NOT NULL,
            status TEXT NOT NULL,
            attempt INTEGER NOT NULL
        );
        CREATE TABLE products (
            product_id INTEGER PRIMARY KEY,
            order_id INTEGER NOT NULL,
            description TEXT NOT NULL,
            category TEXT NOT NULL,
            weight_kg REAL NOT NULL,
            volume_m3 REAL NOT NULL
        );
        CREATE TABLE order_status_log (
            log_id INTEGER PRIMARY KEY,
            order_id INTEGER NOT NULL,
            status_name TEXT NOT NULL,
            changed_at TEXT NOT NULL
        );
        CREATE TABLE epods (
            epod_id INTEGER PRIMARY KEY,
            order_id INTEGER NOT NULL,
            proof_type TEXT NOT NULL,
            file_path TEXT NOT NULL,
            submitted_at TEXT NOT NULL
        );
        INSERT INTO orders VALUES
            (41, 7, 12, 41.123456, -8.654321, 41.234567, -8.765432, "rto_hold", 2),
            (42, 8, NULL, 41.1, -8.6, 41.2, -8.7, "pending", 0);
        INSERT INTO products VALUES
            (1, 41, "Parcel", "Other", 2.5, 0.02),
            (2, 41, "Documents", "Documents", 0.1, 0.001);
        INSERT INTO order_status_log VALUES
            (1, 41, "pending", "2026-12-01 09:00:00"),
            (2, 41, "initiated", "2026-12-01 09:10:00"),
            (3, 41, "rto_hold", "2026-12-01 09:20:00");
        INSERT INTO epods VALUES
            (1, 41, "photo", "private/delivery-proof/secret-path.jpg", "2026-12-01 10:00:00")'
    );
    $service = new \Movio\BLL\OrderTrackingService(
        new \Movio\DAL\OrderTrackingRepository($pdo)
    );

    $tracking = $service->getOrderForClient(7, 41);
    if (
        $tracking === false ||
        $tracking['order']['status'] !== 'rto_hold' ||
        $tracking['order']['route_id'] !== 12 ||
        $tracking['order']['attempt'] !== 2 ||
        $tracking['order']['pickup'] !== '41.123456, -8.654321' ||
        $tracking['order']['destination'] !== '41.234567, -8.765432' ||
        count($tracking['products']) !== 2 ||
        array_column($tracking['status_history'], 'status') !== ['pending', 'initiated', 'rto_hold'] ||
        !$tracking['proof']['available'] ||
        $tracking['proof']['type'] !== 'photo' ||
        array_key_exists('file_path', $tracking['proof']) ||
        str_contains(json_encode($tracking, JSON_THROW_ON_ERROR), 'secret-path')
    ) {
        throw new RuntimeException('Tracking details omitted real data or exposed a private proof path.');
    }

    if ($service->getOrderForClient(8, 41) !== false) {
        throw new RuntimeException('A Client could access another Client\'s order by number.');
    }
    foreach (
        ['pending', 'initiated', 'in_progress', 'completed', 'cancelled', 'rto_hold', 'returned']
        as $status
    ) {
        $update = $pdo->prepare('UPDATE orders SET status = :status WHERE order_id = :order_id');
        $update->execute(['status' => $status, 'order_id' => 41]);
        $result = $service->getOrderForClient(7, 41);
        $expectedStatus = $status === 'in_progress' ? 'in-progress' : $status;
        if ($result === false || $result['order']['status'] !== $expectedStatus) {
            throw new RuntimeException('Tracking did not preserve current order status ' . $status . '.');
        }
    }
    $assertThrows(InvalidArgumentException::class, static function () use ($service): void {
        $service->getOrderForClient(0, 41);
    });
});

// Check registration-role restrictions before capacity and payment scenarios.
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
// Build a small PNG test image from pixel data supplied by the test.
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
// Create a fixture file and register it for cleanup at the end of the test run.
$writeTemporaryFile = static function (string $bytes) use (&$temporaryFiles): string {
    $path = tempnam(sys_get_temp_dir(), 'movio-wp2-');
    if ($path === false || file_put_contents($path, $bytes) === false) {
        throw new RuntimeException('Could not create temporary test image.');
    }
    $temporaryFiles[] = $path;
    return $path;
};

$vehicle = ['max_weight_kg' => 100, 'max_vol_m3' => 0.5];
// Test route capacity, reweighing, and RTO payment/status transitions.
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
$test('an order can only be weighed once, including after a saved measurement', static function (): void {
    foreach ([
        ['actual_weight_kg' => 12.5, 'weighed_at' => '2026-12-08 12:00:00'],
        ['actual_weight_kg' => 12.5, 'weighed_at' => null],
        ['actual_weight_kg' => null, 'weighed_at' => '2026-12-08 12:00:00'],
    ] as $measurement) {
        $order = $measurement + [
            'route_status' => 'active',
            'status' => 'in_progress',
        ];
        $repository = new \Movio\DAL\RtoRepository(new MovioTestRtoPDO($order));
        $service = new \Movio\BLL\RtoService(
            $repository,
            new \Movio\Services\PricingService(new PDO('sqlite::memory:'))
        );

        $rejected = false;
        try {
            $service->reweigh(1, 2, 15.0);
        } catch (DomainException) {
            $rejected = true;
        }

        if (!$rejected) {
            throw new RuntimeException('A repeated weighing was not rejected before any changes or pricing.');
        }
    }
});
$test('an order without a saved measurement can be weighed normally', static function (): void {
    $pdo = new MovioTestRtoPDO([
        'route_status' => 'active',
        'route_id' => 5,
        'status' => 'in_progress',
        'actual_weight_kg' => null,
        'weighed_at' => null,
        'max_weight_kg' => 100.0,
        'total_price' => '10.00',
        'origin_lat' => '41.1',
        'origin_long' => '-8.6',
        'dest_lat' => '41.2',
        'dest_long' => '-8.7',
    ], ['weight_kg' => 10.0, 'volume_m3' => 0.1], [
        ['order_id' => 1, 'actual_weight_kg' => 9.0, 'weight_kg' => 10.0, 'volume_m3' => 0.1],
    ]);
    $service = new \Movio\BLL\RtoService(
        new \Movio\DAL\RtoRepository($pdo),
        new \Movio\Services\PricingService(new PDO('sqlite::memory:'))
    );
    $result = $service->reweigh(1, 2, 9.0);

    if (
        $result['rto'] !== false ||
        $result['reassignment_required'] !== false ||
        $result['actual_weight_kg'] !== 9.0 ||
        $pdo->weightUpdates !== 1
    ) {
        throw new RuntimeException('The first weighing was not recorded as expected.');
    }
});
$test('route capacity excess marks an order for reassignment without changing normal RTO pricing', static function (): void {
    $pdo = new MovioTestRtoPDO([
        'route_status' => 'active',
        'route_id' => 5,
        'status' => 'in_progress',
        'actual_weight_kg' => null,
        'weighed_at' => null,
        'max_weight_kg' => 50.0,
        'total_price' => '10.00',
        'origin_lat' => '41.1',
        'origin_long' => '-8.6',
        'dest_lat' => '41.2',
        'dest_long' => '-8.7',
    ], ['weight_kg' => 10.0, 'volume_m3' => 0.1], [
        ['order_id' => 1, 'actual_weight_kg' => 9.0, 'weight_kg' => 10.0, 'volume_m3' => 0.1],
        ['order_id' => 2, 'actual_weight_kg' => 45.0, 'weight_kg' => 45.0, 'volume_m3' => 0.1],
    ]);
    $service = new \Movio\BLL\RtoService(
        new \Movio\DAL\RtoRepository($pdo),
        new \Movio\Services\PricingService(new PDO('sqlite::memory:'))
    );
    $result = $service->reweigh(1, 2, 9.0);
    if (
        !$result['reassignment_required'] ||
        $result['rto'] ||
        !$pdo->reassignmentMarked ||
        $result['status'] !== 'in_progress'
    ) {
        throw new RuntimeException('A cumulative route-capacity excess was not isolated from RTO payment handling.');
    }
});
$test('an RTO payment resumes an order even when its historical resolution was return', static function (): void {
    foreach (['initiated', 'in_progress'] as $previousStatus) {
        $pdo = new MovioTestRtoResolutionPDO($previousStatus);
        $service = new \Movio\BLL\RtoService(
            new \Movio\DAL\RtoRepository($pdo),
            new \Movio\Services\PricingService(new PDO('sqlite::memory:'))
        );
        $service->resolvePaidIncident(5, 23);

        if (
            $pdo->orderStatus !== $previousStatus ||
            $pdo->incident['status'] !== 'resolved' ||
            $pdo->incident['resolution'] !== 'resume' ||
            $pdo->statusLog !== [$previousStatus]
        ) {
            throw new RuntimeException('A paid RTO hold did not resume and log the order status correctly.');
        }
    }
});
$test('payment return uses the persisted status and only the first confirmation transitions', static function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec(
        'CREATE TABLE payments (
            payment_id INTEGER PRIMARY KEY,
            status TEXT NOT NULL,
            completed_at TEXT NULL
        );
        INSERT INTO payments (payment_id, status) VALUES (1, "pending")'
    );
    $repository = new \Movio\DAL\PaymentRepository($pdo);

    $firstConfirmation = $repository->updatePendingPaymentStatus(
        1,
        'confirmed',
        '2026-12-08 15:00:00'
    );
    $staleFailure = $repository->updatePendingPaymentStatus(
        1,
        'failed',
        '2026-12-08 15:01:00'
    );

    if (
        $firstConfirmation !== ['status' => 'confirmed', 'transitioned' => true] ||
        $staleFailure !== ['status' => 'confirmed', 'transitioned' => false]
    ) {
        throw new RuntimeException('A stale gateway response overrode or misreported the persisted payment status.');
    }
});
// Check staff access controls and vehicle-review restrictions.
$test('Staff Courier access transitions are controlled and active routes block suspension', static function () use (
    $assertThrows
): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec(
        'CREATE TABLE users (
            user_id INTEGER PRIMARY KEY,
            role TEXT NOT NULL,
            name TEXT NOT NULL,
            email TEXT NOT NULL,
            nif TEXT NULL,
            approved_status TEXT NOT NULL,
            review_comment TEXT NULL,
            created_at TEXT NOT NULL
        );
        CREATE TABLE routes (
            route_id INTEGER PRIMARY KEY,
            courier_id INTEGER NOT NULL,
            status TEXT NOT NULL
        );
        INSERT INTO users VALUES
            (1, "courier", "Pending", "pending@example.test", NULL, "pending", NULL, "2026-01-01"),
            (2, "courier", "Approved", "approved@example.test", NULL, "approved", NULL, "2026-01-02"),
            (3, "courier", "Rejected", "rejected@example.test", NULL, "rejected", NULL, "2026-01-03");
        INSERT INTO routes VALUES (10, 2, "active")'
    );
    $service = new \Movio\BLL\StaffCourierAccessService(
        new \Movio\DAL\StaffCourierAccessRepository($pdo)
    );

    $accounts = $service->getCourierAccounts()['couriers'];
    if (count($accounts) !== 3 || (int) $accounts[1]['has_active_route'] !== 1) {
        throw new RuntimeException('The Staff view did not include all Courier statuses and route activity.');
    }

    $pdo->beginTransaction();
    $service->changeAccess(1, 'approved', '');
    $pdo->commit();
    $assertThrows(DomainException::class, static function () use ($pdo, $service): void {
        $pdo->beginTransaction();
        try {
            $service->changeAccess(2, 'rejected', 'Suspended after staff review.');
            $pdo->commit();
        } catch (Throwable $exception) {
            $pdo->rollBack();
            throw $exception;
        }
    });

    $pdo->exec('UPDATE routes SET status = "completed" WHERE route_id = 10');
    $pdo->beginTransaction();
    $service->changeAccess(2, 'rejected', 'Suspended after staff review.');
    $pdo->commit();
    $pdo->beginTransaction();
    $service->changeAccess(2, 'pending', '');
    $pdo->commit();

    $status = $pdo->query('SELECT approved_status FROM users WHERE user_id = 2')->fetchColumn();
    if ($status !== 'pending') {
        throw new RuntimeException('A rejected Courier was not returned to pending review.');
    }
    $assertThrows(DomainException::class, static function () use ($service): void {
        $service->changeAccess(3, 'approved', '');
    });
});
$test('Staff Courier details are complete, scoped to Couriers and exclude secrets', static function () use (
    $assertThrows
): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec(
        'CREATE TABLE users (
            user_id INTEGER PRIMARY KEY,
            role TEXT NOT NULL,
            name TEXT NOT NULL,
            username TEXT NOT NULL,
            email TEXT NOT NULL,
            phone TEXT NULL,
            nif TEXT NULL,
            approved_status TEXT NOT NULL,
            created_at TEXT NOT NULL,
            password_hash TEXT NOT NULL
        );
        CREATE TABLE driving_licences (
            licence_id INTEGER PRIMARY KEY,
            courier_id INTEGER NOT NULL,
            licence_number TEXT NOT NULL,
            expiry_date TEXT NOT NULL,
            approval_status TEXT NOT NULL
        );
        CREATE TABLE driving_licence_categories (
            licence_id INTEGER NOT NULL,
            category TEXT NOT NULL
        );
        CREATE TABLE vehicle_types (
            type_id INTEGER PRIMARY KEY,
            type_name TEXT NOT NULL
        );
        CREATE TABLE vehicles (
            vehicle_id INTEGER PRIMARY KEY,
            courier_id INTEGER NOT NULL,
            type_id INTEGER NOT NULL,
            model TEXT NOT NULL,
            license_plate TEXT NULL,
            approval_status TEXT NOT NULL,
            created_at TEXT NOT NULL
        );
        INSERT INTO users VALUES
            (1, "courier", "Alex Example", "alex", "alex@example.test", "+351900000000",
             "123456789", "approved", "2025-04-04 10:00:00", "private-password-hash"),
            (2, "courier", "No Vehicle", "no-vehicle", "none@example.test", NULL,
             NULL, "pending", "2025-04-05 10:00:00", "another-private-hash"),
            (3, "staff", "Staff User", "staff", "staff@example.test", NULL,
             NULL, "approved", "2025-04-06 10:00:00", "staff-private-hash");
        INSERT INTO driving_licences VALUES (10, 1, "LIC-100", "2030-05-01", "approved");
        INSERT INTO driving_licence_categories VALUES (10, "A"), (10, "B");
        INSERT INTO vehicle_types VALUES (1, "Bike"), (2, "Moto");
        INSERT INTO vehicles VALUES
            (20, 1, 1, "City Bike", NULL, "approved", "2025-04-07"),
            (21, 1, 2, "City Moto", "AA-00-BB", "pending", "2025-04-08")'
    );
    $service = new \Movio\BLL\StaffCourierAccessService(
        new \Movio\DAL\StaffCourierAccessRepository($pdo)
    );

    $details = $service->getCourierDetails(1);
    if (
        $details['courier']['username'] !== 'alex' ||
        $details['courier']['phone'] !== '+351900000000' ||
        $details['courier']['nif'] !== '123456789' ||
        $details['courier']['approved_status'] !== 'approved' ||
        array_key_exists('password_hash', $details['courier']) ||
        array_key_exists('password', $details['courier']) ||
        $details['driving_licence']['licence_number'] !== 'LIC-100' ||
        $details['driving_licence']['categories'] !== ['A', 'B'] ||
        $details['driving_licence']['expiry_date'] !== '2030-05-01' ||
        $details['driving_licence']['approval_status'] !== 'approved' ||
        count($details['vehicles']) !== 2 ||
        $details['vehicles'][0]['license_plate'] !== null ||
        $details['vehicles'][0]['type_name'] !== 'Bike' ||
        $details['vehicles'][1]['license_plate'] !== 'AA-00-BB'
    ) {
        throw new RuntimeException('Staff Courier details omitted required fields or included unsafe data.');
    }

    $emptyDetails = $service->getCourierDetails(2);
    if ($emptyDetails['driving_licence'] !== null || $emptyDetails['vehicles'] !== []) {
        throw new RuntimeException('Missing licence or vehicles were not represented as empty.');
    }
    $assertThrows(OutOfBoundsException::class, static function () use ($service): void {
        $service->getCourierDetails(3);
    });
});
$test('Staff exempts Bikes from document review while protecting motorized vehicle approval and active routes', static function () use (
    $assertThrows
): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec(
        'CREATE TABLE users (
            user_id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            email TEXT NOT NULL
        );
        CREATE TABLE vehicles (
            vehicle_id INTEGER PRIMARY KEY,
            courier_id INTEGER NOT NULL,
            type_id INTEGER NOT NULL,
            license_plate TEXT NULL,
            model TEXT NOT NULL,
            approval_status TEXT NOT NULL,
            insurance_expiry_date TEXT NULL,
            inspection_expiry_date TEXT NULL,
            insurance_expiry_doc TEXT NULL,
            inspection_expiry_doc TEXT NULL,
            documents_updated_at TEXT NULL,
            created_at TEXT NOT NULL
        );
        CREATE TABLE vehicle_types (
            type_id INTEGER PRIMARY KEY,
            type_name TEXT NOT NULL
        );
        CREATE TABLE routes (
            route_id INTEGER PRIMARY KEY,
            vehicle_id INTEGER NOT NULL,
            status TEXT NOT NULL
        );
        CREATE TABLE vehicle_audit (
            audit_id INTEGER PRIMARY KEY AUTOINCREMENT,
            vehicle_id INTEGER NOT NULL,
            staff_id INTEGER NOT NULL,
            decision TEXT NOT NULL,
            comments TEXT NOT NULL,
            audit_date TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        INSERT INTO users VALUES (1, "Courier", "courier@example.test");
        INSERT INTO vehicle_types VALUES (1, "Bike"), (2, "Moto");
        INSERT INTO vehicles VALUES
            (7, 1, 1, NULL, "City Bike", "approved", NULL, NULL, NULL, NULL, NULL, "2026-01-01"),
            (8, 1, 2, "BB-00-BB", "City Moto", "pending", NULL, NULL, NULL, NULL, NULL, "2026-01-02");
        INSERT INTO routes VALUES (11, 7, "active")'
    );
    $service = new \Movio\BLL\StaffVehicleReviewService(
        new \Movio\DAL\StaffVehicleReviewRepository($pdo),
        new \Movio\Services\VehicleDocumentStorage()
    );
    $reviewData = $service->getReviewData();
    $bikeReview = array_values(array_filter(
        $reviewData['vehicles'],
        static fn(array $vehicle): bool => (int) $vehicle['vehicle_id'] === 7
    ))[0] ?? null;
    if ($bikeReview === null ||
        $bikeReview['insurance_document_status'] !== 'not_required' ||
        $bikeReview['inspection_document_status'] !== 'not_required' ||
        !$bikeReview['documents_eligible'] ||
        $bikeReview['needs_review']) {
        throw new RuntimeException('Staff review did not recognize the Bike document exemption.');
    }

    $assertThrows(DomainException::class, static function () use ($pdo, $service): void {
        $pdo->beginTransaction();
        try {
            $service->decide(99, 7, 'rejected', 'Vehicle suspended after review.');
            $pdo->commit();
        } catch (Throwable $exception) {
            $pdo->rollBack();
            throw $exception;
        }
    });
    $pdo->exec('UPDATE routes SET status = "completed" WHERE route_id = 11');
    $pdo->beginTransaction();
    $service->decide(99, 7, 'rejected', 'Vehicle suspended after review.');
    $pdo->commit();
    $pdo->beginTransaction();
    $service->decide(99, 7, 'pending', '');
    $pdo->commit();
    $pdo->beginTransaction();
    $service->decide(99, 7, 'approved', '');
    $pdo->commit();

    $status = $pdo->query('SELECT approval_status FROM vehicles WHERE vehicle_id = 7')->fetchColumn();
    $auditCount = (int) $pdo->query('SELECT COUNT(*) FROM vehicle_audit')->fetchColumn();
    if ($status !== 'approved' || $auditCount !== 2) {
        throw new RuntimeException('Bike approval or its decision audit was not saved correctly.');
    }
    $assertThrows(DomainException::class, static function () use ($service): void {
        $service->decide(99, 8, 'approved', '');
    });
});
$loadPdo = new PDO('sqlite::memory:');
$loadPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$loadPdo->exec(
    'CREATE TABLE routes (route_id INTEGER PRIMARY KEY, courier_id INTEGER, status TEXT);
     CREATE TABLE orders (
         order_id INTEGER PRIMARY KEY,
         route_id INTEGER NULL,
         actual_weight_kg REAL NULL,
         status TEXT NOT NULL
     );
     CREATE TABLE products (
         product_id INTEGER PRIMARY KEY,
         order_id INTEGER NOT NULL,
         weight_kg REAL NOT NULL,
         volume_m3 REAL NOT NULL
     );
     INSERT INTO routes (route_id, courier_id, status)
     VALUES (7, 42, "planning"), (8, 42, "planning");
     INSERT INTO orders (order_id, route_id, actual_weight_kg, status)
     VALUES
         (1, 7, 12.0, "initiated"),
         (2, 7, NULL, "initiated"),
         (3, NULL, 9.0, "pending"),
         (4, 7, 50.0, "completed"),
         (5, 7, 15.0, "returned");
     INSERT INTO products (product_id, order_id, weight_kg, volume_m3)
     VALUES
         (1, 1, 5.0, 0.1),
         (2, 1, 3.0, 0.2),
         (3, 2, 7.0, 0.1),
         (4, 3, 4.0, 0.05),
         (5, 4, 50.0, 0.2),
         (6, 5, 15.0, 0.1)'
);
$routePoolRepository = new \Movio\DAL\RoutePoolRepository($loadPdo);
$proximityRepository = new \Movio\DAL\CourierProximityRepository($loadPdo);
// Compare calculated route load with expected weight and volume within the test tolerance.
$assertLoad = static function (array $load, float $weight, float $volume): void {
    if (
        abs((float) $load['weight_kg'] - $weight) > 0.0001 ||
        abs((float) $load['volume_m3'] - $volume) > 0.0001
    ) {
        throw new RuntimeException('Unexpected vehicle load: ' . json_encode($load));
    }
};
// Cover measured loads, proposal cycles, and reassignment release.
$test('measured weight replaces declared weight when calculating route capacity', static function () use (
    $assertLoad,
    $routePoolRepository,
    $proximityRepository
): void {
    $assertLoad($routePoolRepository->sumRouteProducts(7), 19.0, 0.4);
    $assertLoad($proximityRepository->getOrderLoad(1), 12.0, 0.3);
    $routes = $proximityRepository->getOpenRoutes(42);
    if (count($routes) !== 2) {
        throw new RuntimeException('Expected both open routes in the vehicle-load lookup.');
    }
    $assertLoad($routes[0], 19.0, 0.4);
    $assertLoad($routes[1], 0.0, 0.0);
});
$test('unweighed and new orders fall back to declared weight without losing volume', static function () use (
    $assertLoad,
    $routePoolRepository
): void {
    $assertLoad($routePoolRepository->sumOrderProducts([1, 2, 3]), 28.0, 0.45);
});
$test('completed and returned orders are excluded from remaining vehicle load', static function () use (
    $assertLoad,
    $routePoolRepository,
    $proximityRepository
): void {
    $assertLoad($routePoolRepository->sumRouteProducts(7), 19.0, 0.4);
    $routes = $proximityRepository->getOpenRoutes(42);
    $assertLoad($routes[0], 19.0, 0.4);
});
$test('proposal cycles remain independent from assignment generations', static function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec(
        'CREATE TABLE orders (
             order_id INTEGER PRIMARY KEY,
             assignment_generation INTEGER NOT NULL,
             dispatch_cycle INTEGER NOT NULL,
             dispatch_cycle_exhausted_at TEXT NULL,
             dispatch_available_to_all INTEGER NOT NULL DEFAULT 0
         );
         CREATE TABLE delivery_proposals (
             proposal_id INTEGER PRIMARY KEY AUTOINCREMENT,
             order_id INTEGER NOT NULL,
             courier_id INTEGER NOT NULL,
             assignment_generation INTEGER NOT NULL,
             dispatch_cycle INTEGER NOT NULL,
             created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
             expires_at TEXT NOT NULL DEFAULT "2099-01-01 00:00:00",
             status TEXT NOT NULL
         );
         INSERT INTO orders VALUES (12, 2, 2, NULL, 0);
         INSERT INTO delivery_proposals
             (order_id, courier_id, assignment_generation, dispatch_cycle, status)
         VALUES (12, 7, 1, 1, "accepted"), (12, 8, 2, 1, "rejected")'
    );
    $repository = new \Movio\DAL\DeliveryProposalRepository($pdo);
    if (
        $repository->hasAcceptedProposalForOrder(12) ||
        $repository->getCourierIdsAlreadyProposed(12) !== []
    ) {
        throw new RuntimeException('An accepted proposal from the previous generation blocked redispatch.');
    }

    $proposalId = $repository->createPendingProposal(12, 7);
    $currentDispatch = $pdo->query(
        'SELECT assignment_generation, dispatch_cycle
         FROM delivery_proposals
         WHERE proposal_id = ' . $proposalId
    )->fetch();
    $states = $repository->getCourierIdsAlreadyProposed(12);
    if (
        (int) $currentDispatch['assignment_generation'] !== 2 ||
        (int) $currentDispatch['dispatch_cycle'] !== 2 ||
        $states !== [7]
    ) {
        throw new RuntimeException('Proposal history was not scoped to the current assignment generation and cycle.');
    }
});
$test('reassignment release clears route ownership, preserves measurement and closes empty routes', static function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec(
        'CREATE TABLE routes (route_id INTEGER PRIMARY KEY, status TEXT NOT NULL);
         CREATE TABLE orders (
             order_id INTEGER PRIMARY KEY,
             route_id INTEGER NULL,
             status TEXT NOT NULL,
             reassignment_required INTEGER NOT NULL,
             assignment_generation INTEGER NOT NULL,
             reassignment_excluded_courier_id INTEGER NULL,
             dispatch_cycle INTEGER NOT NULL,
             dispatch_cycle_exhausted_at TEXT NULL,
             dispatch_available_to_all INTEGER NOT NULL,
             actual_weight_kg REAL NULL,
             weighed_at TEXT NULL
         );
         CREATE TABLE delivery_proposals (
             proposal_id INTEGER PRIMARY KEY AUTOINCREMENT,
             order_id INTEGER NOT NULL,
             status TEXT NOT NULL
         );
         CREATE TABLE order_status_log (
             order_id INTEGER NOT NULL,
             changed_by_user_id INTEGER NOT NULL,
             status_name TEXT NOT NULL
         );
         INSERT INTO routes VALUES (3, "active"), (4, "active");
         INSERT INTO orders VALUES
             (20, 3, "rto_hold", 1, 1, NULL, 2, "2026-12-01 10:00:00", 1, 80.5, "2026-12-01 10:00:00"),
             (21, 3, "in_progress", 0, 1, NULL, 1, NULL, 0, 5.0, "2026-12-01 10:05:00"),
             (22, 4, "initiated", 1, 1, NULL, 1, NULL, 0, 55.0, "2026-12-01 10:10:00");
         INSERT INTO delivery_proposals (order_id, status) VALUES (20, "pending")'
    );
    $repository = new \Movio\DAL\CourierRouteLifecycleRepository($pdo);
    $pdo->beginTransaction();
    if (!$repository->releaseOrderForReassignment(3, 20, 9)) {
        throw new RuntimeException('The flagged order could not be released.');
    }
    $repository->expirePendingProposalsForReassignment(20);
    $repository->logOrderStatus(20, 9, 'pending');
    if ($repository->closeRouteIfEmpty(3)) {
        throw new RuntimeException('A route with another order was incorrectly closed.');
    }
    if (
        !$repository->releaseOrderForReassignment(4, 22, 8) ||
        !$repository->closeRouteIfEmpty(4)
    ) {
        throw new RuntimeException('An empty route was not closed after releasing its only order.');
    }

    $released = $pdo->query('SELECT * FROM orders WHERE order_id = 20')->fetch(PDO::FETCH_ASSOC);
    $proposalStatus = $pdo->query('SELECT status FROM delivery_proposals WHERE order_id = 20')->fetchColumn();
    $routeStatus = $pdo->query('SELECT status FROM routes WHERE route_id = 4')->fetchColumn();
    $historyStatus = $pdo->query('SELECT status_name FROM order_status_log WHERE order_id = 20')->fetchColumn();
    if (
        $released['route_id'] !== null ||
        $released['status'] !== 'pending' ||
        (int) $released['assignment_generation'] !== 2 ||
        (int) $released['reassignment_required'] !== 1 ||
        (int) $released['reassignment_excluded_courier_id'] !== 9 ||
        (int) $released['dispatch_cycle'] !== 1 ||
        $released['dispatch_cycle_exhausted_at'] !== null ||
        (int) $released['dispatch_available_to_all'] !== 0 ||
        (float) $released['actual_weight_kg'] !== 80.5 ||
        $released['weighed_at'] !== '2026-12-01 10:00:00' ||
        $proposalStatus !== 'expired' ||
        $routeStatus !== 'completed' ||
        $historyStatus !== 'pending'
    ) {
        throw new RuntimeException('Releasing the order lost its measurement/history or failed to close the route.');
    }
    $pdo->rollBack();
});
$test('Courier release requires pickup confirmation and a settled extra payment', static function () use (
    $assertThrows
): void {
    $pdo = new PDO('sqlite::memory:', '', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec(
        'CREATE TABLE users (user_id INTEGER PRIMARY KEY, role TEXT, approved_status TEXT);
         CREATE TABLE vehicle_types (
             type_id INTEGER PRIMARY KEY, type_name TEXT, max_weight_kg REAL, max_vol_m3 REAL
         );
         CREATE TABLE vehicles (
             vehicle_id INTEGER PRIMARY KEY, type_id INTEGER, approval_status TEXT,
             insurance_expiry_date TEXT, inspection_expiry_date TEXT,
             insurance_expiry_doc TEXT, inspection_expiry_doc TEXT
         );
         CREATE TABLE routes (
             route_id INTEGER PRIMARY KEY, courier_id INTEGER, vehicle_id INTEGER, status TEXT
         );
         CREATE TABLE orders (
             order_id INTEGER PRIMARY KEY, route_id INTEGER NULL, status TEXT, completed_at TEXT,
             reassignment_required INTEGER, assignment_generation INTEGER,
             reassignment_excluded_courier_id INTEGER NULL,
             dispatch_cycle INTEGER, dispatch_cycle_exhausted_at TEXT NULL,
             dispatch_available_to_all INTEGER,
             origin_lat REAL, origin_long REAL, dest_lat REAL, dest_long REAL,
             actual_weight_kg REAL, weighed_at TEXT
         );
         CREATE TABLE rto_incidents (incident_id INTEGER PRIMARY KEY, order_id INTEGER, status TEXT);
         CREATE TABLE payments (
             payment_id INTEGER PRIMARY KEY, order_id INTEGER, rto_incident_id INTEGER NULL, status TEXT
         );
         CREATE TABLE delivery_proposals (
             proposal_id INTEGER PRIMARY KEY, order_id INTEGER, status TEXT
         );
         CREATE TABLE order_status_log (
             order_id INTEGER, changed_by_user_id INTEGER, status_name TEXT
         );
         INSERT INTO users VALUES (9, "courier", "approved");
         INSERT INTO vehicle_types VALUES (1, "Van", 650, 3.3);
         INSERT INTO vehicles VALUES (5, 1, "approved", NULL, NULL, NULL, NULL);
         INSERT INTO routes VALUES (3, 9, 5, "active"), (4, 9, 5, "active");
         INSERT INTO orders VALUES
             (20, 3, "rto_hold", NULL, 1, 1, NULL, 1, NULL, 0, 41.1, -8.6, 41.2, -8.7, 80.5, "2026-12-01 10:00:00"),
             (22, 4, "initiated", NULL, 1, 1, NULL, 1, NULL, 0, 41.1, -8.6, 41.2, -8.7, 55.0, "2026-12-01 10:10:00");
         INSERT INTO rto_incidents VALUES (6, 20, "awaiting_payment");
         INSERT INTO payments VALUES
             (1, 20, NULL, "confirmed"),
             (2, 20, 6, "pending"),
             (3, 22, NULL, "confirmed")'
    );
    $service = new \Movio\BLL\CourierRouteLifecycleService(
        new \Movio\DAL\CourierRouteLifecycleRepository($pdo),
        new \Movio\Services\EpodStorage(),
        new \Movio\BLL\DrivingLicenceVehicleEligibilityService(
            new \Movio\DAL\DrivingLicenceVehicleEligibilityRepository($pdo)
        )
    );

    $pdo->beginTransaction();
    $assertThrows(DomainException::class, static function () use ($service): void {
        $service->transition('release_order_for_reassignment', 3, 20, 9, false);
    });
    $assertThrows(DomainException::class, static function () use ($service): void {
        $service->transition('release_order_for_reassignment', 3, 20, 9, true);
    });
    $pdo->exec(
        'UPDATE rto_incidents SET status = "resolved" WHERE incident_id = 6;
         UPDATE payments SET status = "confirmed" WHERE payment_id = 2'
    );
    $released = $service->transition('release_order_for_reassignment', 3, 20, 9, true);
    $noFeeReleased = $service->transition('release_order_for_reassignment', 4, 22, 9, true);
    $pdo->commit();

    $order = $pdo->query('SELECT * FROM orders WHERE order_id = 20')->fetch();
    $route = $pdo->query('SELECT status FROM routes WHERE route_id = 3')->fetchColumn();
    if (
        $released['status'] !== 'pending' ||
        $order['route_id'] !== null ||
        $order['status'] !== 'pending' ||
        (int) $order['assignment_generation'] !== 2 ||
        (int) $order['reassignment_excluded_courier_id'] !== 9 ||
        (float) $order['actual_weight_kg'] !== 80.5 ||
        $route !== 'completed' ||
        $noFeeReleased['status'] !== 'pending'
    ) {
        throw new RuntimeException('A paid or fee-free order did not satisfy the reassignment release rules.');
    }
});
$orders = [
    ['order_id' => 12, 'origin_lat' => 41.01, 'origin_long' => -8.61, 'dest_lat' => 41.04, 'dest_long' => -8.60],
    ['order_id' => 10, 'origin_lat' => 41.00, 'origin_long' => -8.60, 'dest_lat' => 41.03, 'dest_long' => -8.59],
    ['order_id' => 11, 'origin_lat' => 41.02, 'origin_long' => -8.62, 'dest_lat' => 41.05, 'dest_long' => -8.58],
];
// Verify route-stop ordering and private delivery-proof validation.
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
$test('first pickup uses the Courier start location and falls back without coordinates', static function (): void {
    $orders = [
        ['order_id' => 10, 'origin_lat' => 41.15, 'origin_long' => -8.61, 'dest_lat' => 41.16, 'dest_long' => -8.60],
        ['order_id' => 12, 'origin_lat' => 40.42, 'origin_long' => -3.70, 'dest_lat' => 40.43, 'dest_long' => -3.69],
    ];
    $fromMadrid = \Movio\BLL\CourierRouteMapService::buildStopSequence(
        $orders,
        ['latitude' => 40.4168, 'longitude' => -3.7038]
    );
    $fallback = \Movio\BLL\CourierRouteMapService::buildStopSequence($orders);
    if (
        $fromMadrid[0]['order_id'] !== 12 ||
        $fromMadrid[0]['type'] !== 'pickup' ||
        $fallback[0]['order_id'] !== 10
    ) {
        throw new RuntimeException('The first pickup did not use courier proximity or preserve the fallback order.');
    }
    foreach ($orders as $order) {
        $pickupIndex = null;
        $deliveryIndex = null;
        foreach ($fromMadrid as $index => $stop) {
            if ($stop['order_id'] === $order['order_id'] && $stop['type'] === 'pickup') {
                $pickupIndex = $index;
            }
            if ($stop['order_id'] === $order['order_id'] && $stop['type'] === 'delivery') {
                $deliveryIndex = $index;
            }
        }
        if ($pickupIndex === null || $deliveryIndex === null || $pickupIndex >= $deliveryIndex) {
            throw new RuntimeException('The location-based sequence placed a delivery before its pickup.');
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
// Check supported product categories and rejection of unknown values.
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
