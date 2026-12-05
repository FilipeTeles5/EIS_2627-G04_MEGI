<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Services/CsvFormat.php';
require_once dirname(__DIR__, 2) . '/src/DAL/CsvRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CsvService.php';

use Movio\BLL\CsvService;
use Movio\BLL\CsvValidationException;
use Movio\DAL\CsvRepository;

// Admin only. POST multipart/form-data with fields "type" and "file" (.csv, up to 1 MB).
// Either every row is imported or none is (one transaction).
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    movioRespond(405, ['error' => 'Method not allowed. Use POST.']);
}

movioRequireRole('admin');

$type = $_POST['type'] ?? '';
if (!is_string($type) || !in_array($type, CsvService::TYPES, true)) {
    movioRespond(422, ['error' => 'type must be users, staff, vehicles or orders.']);
}
$file = $_FILES['file'] ?? null;
if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    || !is_uploaded_file($file['tmp_name'])) {
    movioRespond(422, ['error' => 'Choose a CSV file to import.']);
}
if ((int) $file['size'] > 1024 * 1024) {
    movioRespond(422, ['error' => 'The CSV file must be 1 MB or smaller.']);
}
if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'csv') {
    movioRespond(422, ['error' => 'The file must have the .csv extension.']);
}

try {
    $pdo = movioDatabase();
    $service = new CsvService(new CsvRepository($pdo));
    $pdo->beginTransaction();
    $imported = $service->import($type, $file['tmp_name']);
    $pdo->commit();
    movioRespond(200, ['type' => $type, 'imported' => $imported]);
} catch (CsvValidationException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(422, ['error' => $exception->getMessage(), 'errors' => $exception->getErrors()]);
} catch (InvalidArgumentException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    movioRespond(422, ['error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not import the file. Nothing was imported.']);
} catch (RuntimeException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not read the uploaded file.']);
}
