<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Movio\BLL\CourierOrderHistoryService;
use Movio\DAL\CourierOrderHistoryRepository;
use Movio\Services\EpodStorage;

require_once dirname(__DIR__, 2) . '/src/DAL/CourierOrderHistoryRepository.php';
require_once dirname(__DIR__, 2) . '/src/BLL/CourierOrderHistoryService.php';
require_once dirname(__DIR__, 2) . '/src/Services/EpodStorage.php';

// Serve a completed proof image only to the Courier who owns the order.
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, private');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    movioRespond(405, ['error' => 'Method not allowed. Use GET.']);
}

$courierId = movioRequireRole('courier');
$orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT);
if ($orderId === false || $orderId === null || $orderId < 1) {
    movioRespond(422, ['error' => 'order_id must be a positive integer.']);
}

try {
    $pdo = movioDatabase();
    $proof = (new CourierOrderHistoryService(
        new CourierOrderHistoryRepository($pdo)
    ))->getCompletedProofFile($courierId, (int) $orderId);
    if ($proof === false) {
        movioRespond(404, ['error' => 'Proof not found for this Courier order.']);
    }

    $storage = new EpodStorage();
    $path = $storage->getStoredProofPath($proof['file_path'], $proof['proof_type']);
    if ($path === false) {
        movioRespond(404, ['error' => 'The stored proof is unavailable.']);
    }

    // Check the stored file's actual MIME type before serving it as an image.
    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($path);
    if (!in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
        error_log('A validated proof image could not be served with a supported MIME type.');
        movioRespond(500, ['error' => 'Could not load the stored proof.']);
    }

    $fileSize = filesize($path);
    if ($fileSize === false) {
        error_log('A validated proof image could not be measured before serving.');
        movioRespond(500, ['error' => 'Could not load the stored proof.']);
    }

    $extension = $mimeType === 'image/png' ? 'png' : 'jpg';
    header_remove('Content-Type');
    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: inline; filename="order-' . (int) $orderId . '-proof.' . $extension . '"');
    header('Content-Length: ' . $fileSize);
    if (readfile($path) === false) {
        error_log('A validated proof image could not be read while serving.');
        http_response_code(500);
    }
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load the stored proof.']);
} catch (RuntimeException $exception) {
    error_log($exception->getMessage());
    movioRespond(500, ['error' => 'Could not load the stored proof.']);
}
