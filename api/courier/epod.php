<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierRouteLifecycleService;
use Movio\BLL\CourierOrderHistoryService;
use Movio\BLL\DrivingLicenceVehicleEligibilityService;
use Movio\DAL\CourierOrderHistoryRepository;
use Movio\DAL\CourierRouteLifecycleRepository;
use Movio\DAL\DrivingLicenceVehicleEligibilityRepository;
use Movio\Services\EpodStorage;
use Movio\Services\EpodStorageException;

require_once dirname(__DIR__, 2) . '/src/DAL/CourierRouteLifecycleRepository.php';
require_once dirname(__DIR__, 2) . '/src/DAL/CourierOrderHistoryRepository.php';
require_once dirname(__DIR__, 2) . '/src/DAL/DrivingLicenceVehicleEligibilityRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/RoutePoolService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierRouteMapService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierRouteLifecycleService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierOrderHistoryService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierInitialLocation.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DrivingLicenceVehicleEligibilityService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/VehicleDocumentPolicy.php';
require_once dirname(__DIR__, 2) . '/src/Services/EpodStorageException.php';
require_once dirname(__DIR__, 2) . '/src/Services/EpodStorage.php';
require_once dirname(__DIR__, 2) . '/src/Services/VehicleDocumentStorage.php';

// Log diagnostic details privately when possible instead of returning them to the caller.
function movioLogEpodFailure(string $stage, Throwable $exception): void
{
    $driverDetails = $exception instanceof PDOException && is_array($exception->errorInfo)
        ? ' sqlstate=' . (string) ($exception->errorInfo[0] ?? '') .
            ' driver_code=' . (string) ($exception->errorInfo[1] ?? '')
        : '';
    $message = sprintf(
        '[Movio e-POD] stage=%s exception=%s code=%s file=%s line=%d%s message=%s',
        $stage,
        get_class($exception),
        (string) $exception->getCode(),
        basename($exception->getFile()),
        $exception->getLine(),
        $driverDetails,
        preg_replace('/[\r\n]+/', ' ', $exception->getMessage())
    );

    $storageDirectory = getenv('EPOD_STORAGE_DIR');
    if (!is_string($storageDirectory) || trim($storageDirectory) === '') {
        $storageDirectory = $_SERVER['EPOD_STORAGE_DIR'] ?? null;
    }
    if (!is_string($storageDirectory) || trim($storageDirectory) === '') {
        $storageDirectory = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR .
            'private' . DIRECTORY_SEPARATOR . 'movio-epods';
    }
    $privateDirectory = realpath(trim($storageDirectory));
    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
    $publicDirectory = is_string($documentRoot) && $documentRoot !== ''
        ? realpath($documentRoot)
        : false;
    $isPublicPath = false;
    if ($privateDirectory !== false && $publicDirectory !== false) {
        $normalizedPrivate = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $privateDirectory), DIRECTORY_SEPARATOR);
        $normalizedPublic = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $publicDirectory), DIRECTORY_SEPARATOR);
        if (PHP_OS_FAMILY === 'Windows') {
            $normalizedPrivate = strtolower($normalizedPrivate);
            $normalizedPublic = strtolower($normalizedPublic);
        }
        $isPublicPath = $normalizedPrivate === $normalizedPublic ||
            str_starts_with($normalizedPrivate, $normalizedPublic . DIRECTORY_SEPARATOR);
    }

    if ($privateDirectory !== false && !$isPublicPath) {
        $logPath = $privateDirectory . DIRECTORY_SEPARATOR . 'epod-errors.log';
        if (@file_put_contents($logPath, $message . PHP_EOL, FILE_APPEND | LOCK_EX) !== false) {
            return;
        }
    }
    error_log($message, 4);
}

function movioRollbackEpodTransaction(?PDO $pdo): void
{
    // Keep rollback failures from hiding the original delivery error.
    try {
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } catch (Throwable $exception) {
        movioLogEpodFailure('rollback', $exception);
    }
}

function movioRemoveUncommittedEpod(?string $filePath, EpodStorage $storage): void
{
    if ($filePath === null) {
        return;
    }
    try {
        // Remove a proof file if its database transaction did not commit.
        $storage->deleteStoredFile($filePath);
    } catch (EpodStorageException $exception) {
        movioLogEpodFailure('cleanup', $exception);
    }
}

// Validate the uploaded proof, store it, and complete the delivery transactionally.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    movioRespond(405, ['error' => 'Method not allowed. Use POST.']);
}

$courierId = movioRequireRole('courier');
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (!is_string($contentType) || stripos($contentType, 'multipart/form-data') !== 0) {
    movioRespond(415, ['error' => 'Send the proof as multipart/form-data.']);
}

$orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
$proofType = $_POST['proof_type'] ?? null;
$upload = $_FILES['proof_file'] ?? null;
if ($orderId === false || $orderId === null || $orderId < 1) {
    movioRespond(422, ['error' => 'order_id must be a positive integer.']);
}
if (!is_string($proofType) || !in_array($proofType, ['photo', 'signature'], true)) {
    movioRespond(422, ['error' => 'proof_type must be photo or signature.']);
}
if (
    !is_array($upload) ||
    !isset($upload['error'], $upload['tmp_name']) ||
    !is_int($upload['error']) ||
    !is_string($upload['tmp_name'])
) {
    movioRespond(422, ['error' => 'proof_file is required.']);
}

$storage = new EpodStorage();
$pdo = null;
$storedFilePath = null;
$stage = 'database_connection';
try {
    $pdo = movioDatabase();
    $service = new CourierRouteLifecycleService(
        new CourierRouteLifecycleRepository($pdo),
        $storage,
        new DrivingLicenceVehicleEligibilityService(
            new DrivingLicenceVehicleEligibilityRepository($pdo)
        ),
        null,
        new CourierOrderHistoryService(new CourierOrderHistoryRepository($pdo))
    );
    $stage = 'begin_transaction';
    if (!$pdo->beginTransaction()) {
        throw new PDOException('Could not start the delivery transaction.');
    }
    $stage = 'validate_and_persist_delivery';
    $result = $service->completeDeliveryWithProof(
        (int) $orderId,
        $courierId,
        $proofType,
        $upload
    );
    $storedFilePath = $result['stored_file_path'];
    unset($result['stored_file_path']);
    $stage = 'commit';
    if (!$pdo->commit()) {
        throw new PDOException('Could not commit the delivery transaction.');
    }
    movioRespond(200, $result);
} catch (InvalidArgumentException $exception) {
    movioRollbackEpodTransaction($pdo);
    movioRemoveUncommittedEpod($storedFilePath, $storage);
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (OutOfBoundsException $exception) {
    movioRollbackEpodTransaction($pdo);
    movioRemoveUncommittedEpod($storedFilePath, $storage);
    movioRespond(404, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    movioRollbackEpodTransaction($pdo);
    movioRemoveUncommittedEpod($storedFilePath, $storage);
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (EpodStorageException $exception) {
    movioRollbackEpodTransaction($pdo);
    movioRemoveUncommittedEpod($storedFilePath, $storage);
    movioLogEpodFailure($stage, $exception);
    movioRespond(500, ['error' => 'Could not securely store the delivery proof.']);
} catch (PDOException $exception) {
    movioRollbackEpodTransaction($pdo);
    movioRemoveUncommittedEpod($storedFilePath, $storage);
    movioLogEpodFailure($stage, $exception);
    movioRespond(500, ['error' => 'Could not complete the delivery.']);
} catch (RuntimeException $exception) {
    movioRollbackEpodTransaction($pdo);
    movioRemoveUncommittedEpod($storedFilePath, $storage);
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    movioRollbackEpodTransaction($pdo);
    movioRemoveUncommittedEpod($storedFilePath, $storage);
    movioLogEpodFailure($stage, $exception);
    movioRespond(500, ['error' => 'Could not complete the delivery.']);
}
