<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierVehicleService;
use Movio\BLL\DrivingLicenceVehicleEligibilityService;
use Movio\BLL\VehicleDocumentPolicy;
use Movio\DAL\CourierVehicleRepository;
use Movio\DAL\DrivingLicenceVehicleEligibilityRepository;
use Movio\Services\VehicleDocumentStorage;

require_once dirname(__DIR__, 2) . '/src/DAL/CourierVehicleRepository.php';
require_once dirname(__DIR__, 2) . '/src/DAL/DrivingLicenceVehicleEligibilityRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierVehicleService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/DrivingLicenceVehicleEligibilityService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/VehicleDocumentPolicy.php';
require_once dirname(__DIR__, 2) . '/src/Services/VehicleDocumentStorage.php';

// List the Courier's vehicles or register/update one with its supporting documents.
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    movioRespond(405, ['error' => 'Method not allowed. Use GET or POST.']);
}

$courierId = movioRequireRole('courier');

try {
    $pdo = movioDatabase();
    $courierStatement = $pdo->prepare(
        'SELECT user_id
         FROM users
         WHERE user_id = :user_id AND role = :role AND approved_status = :approved_status'
    );
    $courierStatement->execute([
        'user_id' => $courierId,
        'role' => 'courier',
        'approved_status' => 'approved',
    ]);
    if ($courierStatement->fetchColumn() === false) {
        movioRespond(403, ['error' => 'An approved Courier account is required.']);
    }

    $documentStorage = new VehicleDocumentStorage();
    $licenceEligibility = new DrivingLicenceVehicleEligibilityService(
        new DrivingLicenceVehicleEligibilityRepository($pdo)
    );
    $service = new CourierVehicleService(
        new CourierVehicleRepository($pdo),
        $licenceEligibility,
        $documentStorage
    );

    if ($method === 'GET') {
        movioRespond(200, $service->getVehicleData($courierId));
    }

    $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
    if ($contentLength !== false && $contentLength !== null &&
        $contentLength > 0 && $_POST === [] && $_FILES === []) {
        movioRespond(413, ['error' => 'Vehicle documents exceed the upload limit.']);
    }
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!is_string($contentType) || stripos($contentType, 'multipart/form-data') !== 0) {
        movioRespond(415, ['error' => 'Send vehicle details and documents as multipart/form-data.']);
    }

    $unexpectedFiles = array_diff(array_keys($_FILES), ['insurance_document', 'inspection_document']);
    if ($unexpectedFiles !== []) {
        movioRespond(422, ['error' => 'Only insurance_document and inspection_document files are accepted.']);
    }
    $isUpdate = array_key_exists('vehicle_id', $_POST);
    $allowedFields = $isUpdate
        ? [
            'vehicle_id',
            'license_plate',
            'model',
            'type_id',
            'insurance_expiry_date',
            'inspection_expiry_date',
        ]
        : ['license_plate', 'model', 'type_id', 'insurance_expiry_date', 'inspection_expiry_date'];
    if (array_diff(array_keys($_POST), $allowedFields) !== []) {
        movioRespond(422, ['error' => 'Unexpected vehicle form fields were submitted.']);
    }

    if (!$pdo->beginTransaction()) {
        throw new PDOException('Could not start the vehicle document transaction.');
    }
    $result = null;
    try {
        // Persist vehicle details and document references together.
        if ($isUpdate) {
            $result = $service->updateVehicle($courierId, $_POST, $_FILES);
        } else {
            $result = $service->registerVehicle($courierId, $_POST, $_FILES);
        }
        if (!$pdo->commit()) {
            throw new PDOException('Could not commit the vehicle document transaction.');
        }
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_array($result)) {
            foreach ($result['_new_document_refs'] ?? [] as $filename) {
                try {
                    $documentStorage->deleteStoredDocument($filename);
                } catch (RuntimeException $cleanupException) {
                    error_log($cleanupException->getMessage());
                }
            }
        }
        movioRespond(422, ['error' => $exception->getMessage()]);
    } catch (\OutOfBoundsException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_array($result)) {
            foreach ($result['_new_document_refs'] ?? [] as $filename) {
                try {
                    $documentStorage->deleteStoredDocument($filename);
                } catch (RuntimeException $cleanupException) {
                    error_log($cleanupException->getMessage());
                }
            }
        }
        movioRespond(404, ['error' => $exception->getMessage()]);
    } catch (\DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_array($result)) {
            foreach ($result['_new_document_refs'] ?? [] as $filename) {
                try {
                    $documentStorage->deleteStoredDocument($filename);
                } catch (RuntimeException $cleanupException) {
                    error_log($cleanupException->getMessage());
                }
            }
        }
        movioRespond(409, ['error' => $exception->getMessage()]);
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_array($result)) {
            foreach ($result['_new_document_refs'] ?? [] as $filename) {
                try {
                    $documentStorage->deleteStoredDocument($filename);
                } catch (RuntimeException $cleanupException) {
                    error_log($cleanupException->getMessage());
                }
            }
        }
        throw $exception;
    }

    // Delete superseded document files only after the database commit succeeds.
    $oldDocuments = $result['_old_document_refs'] ?? [];
    unset($result['_new_document_refs'], $result['_old_document_refs']);
    foreach ($oldDocuments as $filename) {
        try {
            $documentStorage->deleteStoredDocument($filename);
        } catch (RuntimeException $exception) {
            error_log($exception->getMessage());
        }
    }
    movioRespond($isUpdate ? 200 : 201, [
        'message' => $isUpdate
            ? (($result['changed'] ?? false)
                ? 'Vehicle details updated and submitted for Staff review.'
                : 'No vehicle changes were made.')
            : (VehicleDocumentPolicy::requiresDocuments($result['type_name'])
                ? 'Vehicle and documents submitted for Staff review.'
                : 'Bike submitted for Staff review.'),
        'vehicle' => $result,
    ]);
} catch (InvalidArgumentException $exception) {
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (\OutOfBoundsException $exception) {
    movioRespond(404, ['error' => $exception->getMessage()]);
} catch (\DomainException $exception) {
    movioRespond(409, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
        movioRespond(409, ['error' => 'A vehicle with this license plate already exists.']);
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'The Courier vehicle service could not access the database.']);
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'The vehicle document service could not complete the request.']);
}
