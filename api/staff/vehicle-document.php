<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\StaffVehicleReviewService;
use Movio\DAL\StaffVehicleReviewRepository;
use Movio\Services\VehicleDocumentStorage;

require_once dirname(__DIR__, 2) . '/src/DAL/StaffVehicleReviewRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/StaffVehicleReviewService.php';
require_once dirname(__DIR__, 2) . '/src/BLL/VehicleDocumentPolicy.php';
require_once dirname(__DIR__, 2) . '/src/Services/VehicleDocumentStorage.php';

// Download a stored vehicle document for an authenticated Staff reviewer.
movioRequireRole('staff');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

$vehicleId = filter_var($_GET['vehicle_id'] ?? null, FILTER_VALIDATE_INT);
$documentType = $_GET['type'] ?? null;
if ($vehicleId === false || $vehicleId === null || $vehicleId < 1 ||
    !is_string($documentType) || !in_array($documentType, ['insurance', 'inspection'], true)) {
    movioRespond(422, ['error' => 'A valid vehicle ID and document type are required.']);
}

try {
    $service = new StaffVehicleReviewService(
        new StaffVehicleReviewRepository(movioDatabase()),
        new VehicleDocumentStorage()
    );
    // Resolve the document reference and inspect the stored file before download.
    $filename = $service->getDocumentReference((int) $vehicleId, $documentType);
    $document = (new VehicleDocumentStorage())->inspectStoredDocument($filename);
    if ($document === false) {
        movioRespond(404, ['error' => 'The stored vehicle document is unavailable.']);
    }
    if (!is_readable($document['path'])) {
        movioRespond(500, ['error' => 'The stored vehicle document cannot be read.']);
    }

    $downloadName = 'vehicle-' . (int) $vehicleId . '-' . $documentType . '.' . $document['extension'];
    header('Content-Type: ' . $document['mime_type']);
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . (string) filesize($document['path']));
    header('X-Content-Type-Options: nosniff');
    readfile($document['path']);
    exit;
} catch (InvalidArgumentException $exception) {
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (OutOfBoundsException $exception) {
    movioRespond(404, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not access the vehicle document.']);
} catch (RuntimeException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not access the vehicle document.']);
}
