<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Services/CsvFormat.php';
require_once dirname(__DIR__, 2) . '/src/DAL/CsvRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CsvService.php';

use Movio\BLL\CsvService;
use Movio\DAL\CsvRepository;
use Movio\Services\CsvFormat;

// Admin only. GET ?type=users|staff|vehicles|orders downloads the data as a .csv file.
// Add &template=1 to download an empty import template with one example row.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

movioRequireRole('admin');

$type = $_GET['type'] ?? '';
if (!is_string($type) || !in_array($type, CsvService::TYPES, true)) {
    movioRespond(422, ['error' => 'type must be users, staff, vehicles or orders.']);
}
$isTemplate = ($_GET['template'] ?? '') === '1';

try {
    $service = new CsvService(new CsvRepository(movioDatabase()));
    $data = $isTemplate ? $service->template($type) : $service->export($type);
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not export the data.']);
}

// Replace the JSON header set by bootstrap.php: this response is a file download.
$fileName = 'movio-' . $type . ($isTemplate ? '-template' : '-' . date('Y-m-d')) . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $fileName . '"');
$output = fopen('php://output', 'wb');
CsvFormat::write($output, $data['header'], $data['rows']);
fclose($output);
exit;
