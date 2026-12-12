<?php
declare(strict_types=1);

namespace Movio\Services;

use InvalidArgumentException;
use Random\RandomException;
use RuntimeException;

require_once __DIR__ . '/EpodStorage.php';

// Validates and manages private vehicle-insurance and inspection documents.
final class VehicleDocumentStorage
{
    private const MAX_FILE_BYTES = 5242880;
    private const MAX_DOCUMENT_AGE_DAYS = 30;

    private EpodStorage $imageValidator;

    public function __construct(?EpodStorage $imageValidator = null)
    {
        $this->imageValidator = $imageValidator ?? new EpodStorage();
    }

    // Validate and privately store an optional or required PDF/image upload under a random filename.
    public function storeUploadedDocument(?array $upload, bool $required = true): ?string
    {
        if ($upload === null) {
            if ($required) {
                throw new InvalidArgumentException('Both insurance and inspection documents are required.');
            }
            return null;
        }

        $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE && !$required) {
            return null;
        }
        if ($error !== UPLOAD_ERR_OK) {
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('Each vehicle document must not exceed 5 MB.');
            }
            throw new InvalidArgumentException('The vehicle document upload did not complete successfully.');
        }

        $temporaryPath = $upload['tmp_name'] ?? null;
        if (!is_string($temporaryPath) || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new InvalidArgumentException('Vehicle documents must be sent as multipart file uploads.');
        }
        $document = $this->validateDocumentFile($temporaryPath);
        $directory = $this->storageDirectory(true);

        try {
            $filename = bin2hex(random_bytes(32)) . '.' . $document['extension'];
        } catch (RandomException $exception) {
            throw new RuntimeException('Could not generate a secure vehicle document filename.', 0, $exception);
        }

        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($temporaryPath, $destination)) {
            throw new RuntimeException('Could not securely store the vehicle document.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($destination, 0600)) {
            @unlink($destination);
            throw new RuntimeException('Could not secure the stored vehicle document.');
        }
        if ($this->inspectStoredDocument($filename) === false) {
            @unlink($destination);
            throw new RuntimeException('The stored vehicle document could not be verified.');
        }

        return $filename;
    }

    // Resolve a safe filename and revalidate its actual file content and extension.
    public function inspectStoredDocument(?string $filename): array|false
    {
        if (!is_string($filename) ||
            !preg_match('/\A[a-f0-9]{64}\.(?:pdf|jpg|png)\z/D', $filename)) {
            return false;
        }

        $directory = $this->storageDirectory(false);
        if ($directory === null) {
            return false;
        }
        $path = realpath($directory . DIRECTORY_SEPARATOR . $filename);
        if ($path === false || dirname($path) !== $directory || !is_file($path)) {
            return false;
        }

        try {
            $document = $this->validateDocumentFile($path);
        } catch (InvalidArgumentException $exception) {
            return false;
        }
        if ($document['extension'] !== pathinfo($filename, PATHINFO_EXTENSION)) {
            return false;
        }

        return ['path' => $path] + $document;
    }

    // Remove a stored document only after resolving it inside the private directory.
    public function deleteStoredDocument(?string $filename): void
    {
        if ($filename === null || $filename === '') {
            return;
        }
        if (!preg_match('/\A[a-f0-9]{64}\.(?:pdf|jpg|png)\z/D', $filename)) {
            throw new RuntimeException('The stored vehicle document reference is invalid.');
        }

        $directory = $this->storageDirectory(false);
        if ($directory === null) {
            return;
        }
        $path = realpath($directory . DIRECTORY_SEPARATOR . $filename);
        if ($path === false) {
            return;
        }
        if (dirname($path) !== $directory || !is_file($path) || !@unlink($path)) {
            throw new RuntimeException('Could not remove the replaced vehicle document.');
        }
    }

    // Classify a document as missing, invalid, expired, expiring soon, or valid.
    public function documentStatus(?string $expiryDate, ?string $filename): string
    {
        if ($filename === null || $filename === '') {
            return 'missing';
        }
        if ($this->inspectStoredDocument($filename) === false) {
            return 'invalid';
        }
        if (!is_string($expiryDate) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $expiryDate)) {
            return 'missing';
        }

        $expiry = \DateTimeImmutable::createFromFormat('!Y-m-d', $expiryDate);
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$expiry || ($errors !== false &&
            ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) ||
            $expiry->format('Y-m-d') !== $expiryDate) {
            return 'invalid';
        }

        $today = new \DateTimeImmutable('today');
        if ($expiry < $today) {
            return 'expired';
        }
        if ($expiry <= $today->modify('+' . self::MAX_DOCUMENT_AGE_DAYS . ' days')) {
            return 'expiring';
        }
        return 'valid';
    }

    public function isDocumentEligible(?string $expiryDate, ?string $filename): bool
    {
        return in_array($this->documentStatus($expiryDate, $filename), ['valid', 'expiring'], true);
    }

    // Enforce size and format checks, including PDF boundary markers and image validation.
    private function validateDocumentFile(string $path): array
    {
        $size = @filesize($path);
        if ($size === false || $size < 1) {
            throw new InvalidArgumentException('The vehicle document is empty or unreadable.');
        }
        if ($size > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException('Each vehicle document must not exceed 5 MB.');
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($mimeType === 'application/pdf') {
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                throw new InvalidArgumentException('The PDF document is unreadable.');
            }
            $header = fread($handle, 8);
            $tailLength = min(4096, $size);
            if (fseek($handle, -$tailLength, SEEK_END) !== 0) {
                fclose($handle);
                throw new InvalidArgumentException('The PDF document is incomplete.');
            }
            $tail = fread($handle, $tailLength);
            fclose($handle);
            if (!is_string($header) || !str_starts_with($header, '%PDF-') ||
                !is_string($tail) || strpos($tail, '%%EOF') === false) {
                throw new InvalidArgumentException('The uploaded PDF document is invalid or incomplete.');
            }
            return ['mime_type' => $mimeType, 'extension' => 'pdf'];
        }

        if (!in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
            throw new InvalidArgumentException('Only PDF, JPEG and PNG vehicle documents are accepted.');
        }
        $image = $this->imageValidator->validateImageFile($path, 'photo');
        if ($image['mime_type'] !== $mimeType) {
            throw new InvalidArgumentException('The vehicle document content does not match its format.');
        }
        return ['mime_type' => $mimeType, 'extension' => $image['extension']];
    }

    // Resolve a writable private directory outside the web root and secure its permissions.
    private function storageDirectory(bool $create): ?string
    {
        $configured = getenv('VEHICLE_DOCUMENTS_DIR');
        if (!is_string($configured) || trim($configured) === '') {
            $configured = $_SERVER['VEHICLE_DOCUMENTS_DIR'] ?? null;
        }
        if (!is_string($configured) || trim($configured) === '') {
            $configured = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR .
                'private' . DIRECTORY_SEPARATOR . 'movio-vehicle-documents';
        }
        $configured = trim($configured);
        if (!$this->isAbsolutePath($configured)) {
            throw new RuntimeException('VEHICLE_DOCUMENTS_DIR must be an absolute private directory.');
        }

        if ($create && !is_dir($configured) &&
            !@mkdir($configured, 0700, true) && !is_dir($configured)) {
            throw new RuntimeException('Could not create the private vehicle document directory.');
        }
        $directory = realpath($configured);
        if ($directory === false || !is_dir($directory)) {
            if (!$create) {
                return null;
            }
            throw new RuntimeException('The private vehicle document directory is unavailable.');
        }

        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $publicDirectory = is_string($documentRoot) && $documentRoot !== ''
            ? realpath($documentRoot)
            : false;
        if ($publicDirectory !== false && $this->isSameOrChildPath($directory, $publicDirectory)) {
            throw new RuntimeException('VEHICLE_DOCUMENTS_DIR must be outside the public web directory.');
        }
        if ($create && !is_writable($directory)) {
            throw new RuntimeException('The private vehicle document directory is not writable.');
        }
        if ($create && PHP_OS_FAMILY !== 'Windows' && !@chmod($directory, 0700)) {
            throw new RuntimeException('Could not restrict access to the private vehicle document directory.');
        }
        return $directory;
    }

    // Recognize absolute paths according to the host operating system.
    private function isAbsolutePath(string $path): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return preg_match('/\A(?:[A-Za-z]:[\\\\\/]|\\\\\\\\)/', $path) === 1;
        }
        return str_starts_with($path, DIRECTORY_SEPARATOR);
    }

    // Compare normalized paths safely, including case-insensitive Windows paths.
    private function isSameOrChildPath(string $candidate, string $parent): bool
    {
        $candidate = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $candidate), DIRECTORY_SEPARATOR);
        $parent = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $parent), DIRECTORY_SEPARATOR);
        if (PHP_OS_FAMILY === 'Windows') {
            $candidate = strtolower($candidate);
            $parent = strtolower($parent);
        }
        return $candidate === $parent ||
            str_starts_with($candidate, $parent . DIRECTORY_SEPARATOR);
    }
}
