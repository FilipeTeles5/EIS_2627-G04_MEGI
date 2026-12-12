<?php
declare(strict_types=1);

namespace Movio\Services;

use InvalidArgumentException;
use Random\RandomException;

// Validates and stores private electronic proof-of-delivery files.
final class EpodStorage
{
    private const MAX_FILE_BYTES = 5242880;
    private const MAX_IMAGE_DIMENSION = 4096;
    private const MAX_IMAGE_PIXELS = 8000000;
    private const MAX_DECODED_IMAGE_BYTES = 33554432;

    // Validate and privately store an uploaded proof only after its content passes image checks.
    public function storeUploadedFile(array $upload, string $proofType): string
    {
        $this->assertProofType($proofType);
        $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('The proof image must not exceed 5 MB.');
            }
            throw new InvalidArgumentException('A proof image must be uploaded successfully.');
        }

        $temporaryPath = $upload['tmp_name'] ?? null;
        if (!is_string($temporaryPath) || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new InvalidArgumentException('The proof must be sent as a multipart file upload.');
        }
        $image = $this->validateImageFile($temporaryPath, $proofType);
        $directory = $this->storageDirectory(true);

        try {
            $filename = bin2hex(random_bytes(32)) . '.' . $image['extension'];
        } catch (RandomException $exception) {
            throw new EpodStorageException('Could not generate a secure proof filename.', 0, $exception);
        }
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($temporaryPath, $destination)) {
            throw new EpodStorageException('Could not store the delivery proof.');
        }

        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($destination, 0600)) {
            @unlink($destination);
            throw new EpodStorageException('Could not secure the stored delivery proof.');
        }
        if (!$this->isValidStoredProof($filename, $proofType)) {
            $this->deleteStoredFile($filename);
            throw new EpodStorageException('The stored delivery proof could not be verified.');
        }

        return $filename;
    }

    // Check image size, dimensions, MIME/content agreement, format completeness, and signature visibility.
    public function validateImageFile(string $path, string $proofType): array
    {
        $this->assertProofType($proofType);
        $fileSize = @filesize($path);
        if ($fileSize === false || $fileSize < 1) {
            throw new InvalidArgumentException('The proof image is empty or unreadable.');
        }
        if ($fileSize > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException('The proof image must not exceed 5 MB.');
        }

        $fileInfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo->file($path);
        $dimensions = @getimagesize($path);
        if (!is_string($mimeType) || !is_array($dimensions)) {
            throw new InvalidArgumentException('The uploaded file is not a valid image.');
        }

        $width = (int) ($dimensions[0] ?? 0);
        $height = (int) ($dimensions[1] ?? 0);
        if (
            $width < 1 || $height < 1 ||
            $width > self::MAX_IMAGE_DIMENSION ||
            $height > self::MAX_IMAGE_DIMENSION ||
            $width * $height > self::MAX_IMAGE_PIXELS
        ) {
            throw new InvalidArgumentException('The proof image dimensions exceed the allowed limit.');
        }

        if (($dimensions['mime'] ?? null) !== $mimeType) {
            throw new InvalidArgumentException('The uploaded file content does not match its image format.');
        }
        if ($proofType === 'signature' && $mimeType !== 'image/png') {
            throw new InvalidArgumentException('A digital signature must be uploaded as a PNG image.');
        }
        if (!in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
            throw new InvalidArgumentException('Only JPEG and PNG proof images are accepted.');
        }

        if ($mimeType === 'image/jpeg') {
            $this->assertCompleteJpeg($path, $fileSize);
            $extension = 'jpg';
        } else {
            $png = $this->readPng($path, $width, $height);
            if ($proofType === 'signature' && !$this->containsSignatureInk($png)) {
                throw new InvalidArgumentException('Draw a visible signature before submitting the proof.');
            }
            $extension = 'png';
        }
        $this->assertGdImageDecodes($path, $mimeType, $width, $height);

        return [
            'mime_type' => $mimeType,
            'extension' => $extension,
            'width' => $width,
            'height' => $height,
        ];
    }

    // When GD supports the format, fully decode the image and verify its dimensions.
    private function assertGdImageDecodes(string $path, string $mimeType, int $width, int $height): void
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatefromstring')) {
            return;
        }

        $gdInfo = gd_info();
        $supportsFormat = $mimeType === 'image/jpeg'
            ? ($gdInfo['JPEG Support'] ?? false)
            : ($gdInfo['PNG Support'] ?? false);
        if (!$supportsFormat) {
            return;
        }

        $bytes = @file_get_contents($path);
        if (!is_string($bytes)) {
            throw new InvalidArgumentException('The proof image could not be read for decoding.');
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new InvalidArgumentException('The proof image could not be fully decoded.');
        }

        $decodedWidth = imagesx($image);
        $decodedHeight = imagesy($image);
        imagedestroy($image);
        if ($decodedWidth !== $width || $decodedHeight !== $height) {
            throw new InvalidArgumentException('The decoded proof image dimensions do not match its header.');
        }
    }

    // Report whether the reference resolves to a private, valid proof image of the requested type.
    public function isValidStoredProof(string $relativePath, string $proofType): bool
    {
        return $this->getStoredProofPath($relativePath, $proofType) !== false;
    }

    // Constrain the filename to the private storage directory and revalidate the referenced image.
    public function getStoredProofPath(string $relativePath, string $proofType): string|false
    {
        if (
            !in_array($proofType, ['photo', 'signature'], true) ||
            !preg_match('/\A[a-f0-9]{64}\.(?:jpg|png)\z/D', $relativePath)
        ) {
            return false;
        }

        $directory = $this->storageDirectory(false);
        if ($directory === null) {
            return false;
        }
        $path = realpath($directory . DIRECTORY_SEPARATOR . $relativePath);
        if (
            $path === false ||
            dirname($path) !== $directory ||
            !is_file($path)
        ) {
            return false;
        }

        try {
            $this->validateImageFile($path, $proofType);
        } catch (InvalidArgumentException $exception) {
            return false;
        }
        return $path;
    }

    // Delete only a valid proof filename resolved directly inside the private storage directory.
    public function deleteStoredFile(string $relativePath): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\.(?:jpg|png)\z/D', $relativePath)) {
            throw new EpodStorageException('The stored proof reference is invalid.');
        }

        $directory = $this->storageDirectory(false);
        if ($directory === null) {
            return;
        }
        $path = realpath($directory . DIRECTORY_SEPARATOR . $relativePath);
        if ($path === false) {
            return;
        }
        if (dirname($path) !== $directory || !is_file($path) || !@unlink($path)) {
            throw new EpodStorageException('Could not remove the uncommitted delivery proof.');
        }
    }

    private function assertProofType(string $proofType): void
    {
        if (!in_array($proofType, ['photo', 'signature'], true)) {
            throw new InvalidArgumentException('proof_type must be photo or signature.');
        }
    }

    // Require JPEG start and end markers so truncated files are rejected.
    private function assertCompleteJpeg(string $path, int $fileSize): void
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException('The uploaded JPEG image is unreadable.');
        }

        $start = fread($handle, 2);
        $tailLength = min(65536, $fileSize);
        if (fseek($handle, -$tailLength, SEEK_END) !== 0) {
            fclose($handle);
            throw new InvalidArgumentException('The uploaded JPEG image is incomplete.');
        }
        $tail = fread($handle, $tailLength);
        fclose($handle);
        if ($start !== "\xFF\xD8" || !is_string($tail) || strpos($tail, "\xFF\xD9") === false) {
            throw new InvalidArgumentException('The uploaded JPEG image is incomplete.');
        }
    }

    // Validate PNG chunks and encoding, bound decompression size, and return checked scanline data.
    private function readPng(string $path, int $width, int $height): array
    {
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || substr($bytes, 0, 8) !== "\x89PNG\r\n\x1A\n") {
            throw new InvalidArgumentException('The uploaded PNG image is invalid.');
        }

        // Walk the PNG chunks in order and verify each chunk checksum before decoding image data.
        $offset = 8;
        $fileLength = strlen($bytes);
        $header = null;
        $compressed = '';
        $sawImageData = false;
        $imageDataEnded = false;
        $sawEnd = false;
        while ($offset + 12 <= $fileLength) {
            $length = unpack('Nlength', substr($bytes, $offset, 4))['length'];
            $chunkType = substr($bytes, $offset + 4, 4);
            $chunkEnd = $offset + 12 + $length;
            if ($chunkEnd > $fileLength) {
                throw new InvalidArgumentException('The uploaded PNG image is incomplete.');
            }
            $chunkData = substr($bytes, $offset + 8, $length);
            $storedCrc = bin2hex(substr($bytes, $offset + 8 + $length, 4));
            if (!hash_equals(hash('crc32b', $chunkType . $chunkData), $storedCrc)) {
                throw new InvalidArgumentException('The uploaded PNG image contains invalid data.');
            }

            if ($header === null && $chunkType !== 'IHDR') {
                throw new InvalidArgumentException('The uploaded PNG image is invalid.');
            }
            if ($chunkType === 'IHDR') {
                if ($header !== null || $length !== 13) {
                    throw new InvalidArgumentException('The uploaded PNG image has an invalid header.');
                }
                $header = unpack(
                    'Nwidth/Nheight/Cbit_depth/Ccolor_type/Ccompression/Cfilter/Cinterlace',
                    $chunkData
                );
                if (
                    $header['width'] !== $width ||
                    $header['height'] !== $height ||
                    $header['compression'] !== 0 ||
                    $header['filter'] !== 0
                ) {
                    throw new InvalidArgumentException('The uploaded PNG image has an invalid header.');
                }
            } elseif ($chunkType === 'IDAT') {
                if ($imageDataEnded || $sawEnd) {
                    throw new InvalidArgumentException('The uploaded PNG image has invalid chunk ordering.');
                }
                $sawImageData = true;
                $compressed .= $chunkData;
            } elseif ($chunkType === 'IEND') {
                if ($length !== 0 || !$sawImageData || $sawEnd) {
                    throw new InvalidArgumentException('The uploaded PNG image is incomplete.');
                }
                $sawEnd = true;
                $offset = $chunkEnd;
                break;
            } else {
                if ($sawImageData) {
                    $imageDataEnded = true;
                }
                if (ord($chunkType[0]) >= 65 && ord($chunkType[0]) <= 90 &&
                    !in_array($chunkType, ['PLTE'], true)) {
                    throw new InvalidArgumentException('The uploaded PNG image uses an unsupported chunk.');
                }
            }
            $offset = $chunkEnd;
        }

        if (!$sawEnd || $offset !== $fileLength || !is_array($header)) {
            throw new InvalidArgumentException('The uploaded PNG image is incomplete.');
        }

        // Validate supported PNG color encodings and calculate a bounded decoded size.
        $channels = match ($header['color_type']) {
            0 => 1,
            2 => 3,
            3 => 1,
            4 => 2,
            6 => 4,
            default => 0,
        };
        $validBitDepths = [
            0 => [1, 2, 4, 8, 16],
            2 => [8, 16],
            3 => [1, 2, 4, 8],
            4 => [8, 16],
            6 => [8, 16],
        ];
        if (
            $channels === 0 ||
            !in_array($header['bit_depth'], $validBitDepths[$header['color_type']], true) ||
            !in_array($header['interlace'], [0, 1], true)
        ) {
            throw new InvalidArgumentException('The uploaded PNG image uses an unsupported encoding.');
        }

        // Inflate only the expected scanline length, then validate its filter bytes.
        $bitsPerPixel = $channels * $header['bit_depth'];
        $expectedLength = $this->pngDecodedLength(
            $width,
            $height,
            $bitsPerPixel,
            $header['interlace']
        );
        if ($expectedLength > self::MAX_DECODED_IMAGE_BYTES) {
            throw new InvalidArgumentException('The PNG image requires too much memory to decode safely.');
        }
        $decoded = @zlib_decode($compressed, $expectedLength + 1);
        if (
            !is_string($decoded) ||
            strlen($decoded) !== $expectedLength ||
            !$this->hasValidPngFilters(
                $decoded,
                $width,
                $height,
                $bitsPerPixel,
                $header['interlace']
            )
        ) {
            throw new InvalidArgumentException('The uploaded PNG image data is invalid.');
        }

        return [
            'width' => $width,
            'height' => $height,
            'bit_depth' => $header['bit_depth'],
            'color_type' => $header['color_type'],
            'interlace' => $header['interlace'],
            'bits_per_pixel' => $bitsPerPixel,
            'decoded' => $decoded,
        ];
    }

    // Validate filter bytes and decoded row lengths for standard or Adam7-interlaced images.
    private function hasValidPngFilters(
        string $decoded,
        int $width,
        int $height,
        int $bitsPerPixel,
        int $interlace
    ): bool {
        $offset = 0;
        if ($interlace === 0) {
            $rowBytes = intdiv($width * $bitsPerPixel + 7, 8);
            return $this->hasValidPngPassFilters($decoded, $offset, $rowBytes, $height) &&
                $offset === strlen($decoded);
        }

        $passStartsX = [0, 4, 0, 2, 0, 1, 0];
        $passStartsY = [0, 0, 4, 0, 2, 0, 1];
        $passWidths = [8, 8, 4, 4, 2, 2, 1];
        $passHeights = [8, 8, 8, 4, 4, 2, 2];
        foreach ($passStartsX as $pass => $startX) {
            $passWidth = $width > $startX
                ? intdiv($width - $startX + $passWidths[$pass] - 1, $passWidths[$pass])
                : 0;
            $passHeight = $height > $passStartsY[$pass]
                ? intdiv($height - $passStartsY[$pass] + $passHeights[$pass] - 1, $passHeights[$pass])
                : 0;
            if ($passWidth === 0 || $passHeight === 0) {
                continue;
            }
            $rowBytes = intdiv($passWidth * $bitsPerPixel + 7, 8);
            if (!$this->hasValidPngPassFilters($decoded, $offset, $rowBytes, $passHeight)) {
                return false;
            }
        }
        return $offset === strlen($decoded);
    }

    // Check each decoded row’s filter byte and ensure its scanline fits the data.
    private function hasValidPngPassFilters(
        string $decoded,
        int &$offset,
        int $rowBytes,
        int $rowCount
    ): bool {
        $decodedLength = strlen($decoded);
        for ($row = 0; $row < $rowCount; $row++) {
            if ($offset >= $decodedLength || ord($decoded[$offset]) > 4) {
                return false;
            }
            $offset += $rowBytes + 1;
            if ($offset > $decodedLength) {
                return false;
            }
        }
        return true;
    }

    // Calculate the exact filtered scanline length for standard or Adam7 image data.
    private function pngDecodedLength(int $width, int $height, int $bitsPerPixel, int $interlace): int
    {
        if ($interlace === 0) {
            $rowBytes = intdiv($width * $bitsPerPixel + 7, 8);
            return ($rowBytes + 1) * $height;
        }

        $passStartsX = [0, 4, 0, 2, 0, 1, 0];
        $passStartsY = [0, 0, 4, 0, 2, 0, 1];
        $passWidths = [8, 8, 4, 4, 2, 2, 1];
        $passHeights = [8, 8, 8, 4, 4, 2, 2];
        $totalLength = 0;
        foreach ($passStartsX as $pass => $startX) {
            $passWidth = $width > $startX
                ? intdiv($width - $startX + $passWidths[$pass] - 1, $passWidths[$pass])
                : 0;
            $passHeight = $height > $passStartsY[$pass]
                ? intdiv($height - $passStartsY[$pass] + $passHeights[$pass] - 1, $passHeights[$pass])
                : 0;
            if ($passWidth > 0 && $passHeight > 0) {
                $rowBytes = intdiv($passWidth * $bitsPerPixel + 7, 8);
                $totalLength += ($rowBytes + 1) * $passHeight;
            }
        }
        return $totalLength;
    }

    // Unfilter supported PNG scanlines and require visible nonwhite marks across a minimum area.
    private function containsSignatureInk(array $png): bool
    {
        if (
            $png['interlace'] !== 0 ||
            $png['bit_depth'] !== 8 ||
            !in_array($png['color_type'], [2, 6], true)
        ) {
            throw new InvalidArgumentException('The signature PNG encoding is not supported.');
        }

        $channels = $png['color_type'] === 6 ? 4 : 3;
        $rowBytes = $png['width'] * $channels;
        $decoded = $png['decoded'];
        $offset = 0;
        $previousRow = array_fill(0, $rowBytes, 0);
        $inkCount = 0;
        $minimumX = $png['width'];
        $minimumY = $png['height'];
        $maximumX = -1;
        $maximumY = -1;

        // Undo each PNG row filter before inspecting decoded pixels.
        for ($y = 0; $y < $png['height']; $y++) {
            $filter = ord($decoded[$offset++]);
            if ($filter > 4) {
                throw new InvalidArgumentException('The signature PNG contains invalid image data.');
            }
            $row = array_fill(0, $rowBytes, 0);
            for ($index = 0; $index < $rowBytes; $index++) {
                $raw = ord($decoded[$offset++]);
                $left = $index >= $channels ? $row[$index - $channels] : 0;
                $above = $previousRow[$index];
                $upperLeft = $index >= $channels ? $previousRow[$index - $channels] : 0;
                $predictor = match ($filter) {
                    1 => $left,
                    2 => $above,
                    3 => intdiv($left + $above, 2),
                    4 => $this->paethPredictor($left, $above, $upperLeft),
                    default => 0,
                };
                $row[$index] = ($raw + $predictor) & 255;
            }

            // Count visible dark pixels and track their bounds as evidence of signature ink.
            for ($x = 0; $x < $png['width']; $x++) {
                $pixel = $x * $channels;
                $alpha = $channels === 4 ? $row[$pixel + 3] : 255;
                if (
                    $alpha > 16 &&
                    $row[$pixel] + $row[$pixel + 1] + $row[$pixel + 2] < 3 * 235
                ) {
                    $inkCount++;
                    $minimumX = min($minimumX, $x);
                    $maximumX = max($maximumX, $x);
                    $minimumY = min($minimumY, $y);
                    $maximumY = max($maximumY, $y);
                }
            }
            $previousRow = $row;
        }

        return $inkCount >= 12 &&
            $maximumX - $minimumX >= 3 &&
            $maximumY - $minimumY >= 3;
    }

    // Select the nearest PNG Paeth predictor from the left, above, and upper-left bytes.
    private function paethPredictor(int $left, int $above, int $upperLeft): int
    {
        $estimate = $left + $above - $upperLeft;
        $leftDistance = abs($estimate - $left);
        $aboveDistance = abs($estimate - $above);
        $upperLeftDistance = abs($estimate - $upperLeft);
        if ($leftDistance <= $aboveDistance && $leftDistance <= $upperLeftDistance) {
            return $left;
        }
        if ($aboveDistance <= $upperLeftDistance) {
            return $above;
        }
        return $upperLeft;
    }

    // Resolve and secure the configured private directory, keeping it outside the public web root.
    private function storageDirectory(bool $create): ?string
    {
        $configured = getenv('EPOD_STORAGE_DIR');
        if (!is_string($configured) || trim($configured) === '') {
            $configured = $_SERVER['EPOD_STORAGE_DIR'] ?? null;
        }
        if (!is_string($configured) || trim($configured) === '') {
            $configured = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR .
                'private' . DIRECTORY_SEPARATOR . 'movio-epods';
        }
        $configured = trim($configured);
        if (!$this->isAbsolutePath($configured)) {
            throw new EpodStorageException('EPOD_STORAGE_DIR must be an absolute private directory.');
        }

        if ($create && !is_dir($configured) && !@mkdir($configured, 0700, true) && !is_dir($configured)) {
            throw new EpodStorageException('Could not create the private delivery-proof directory.');
        }
        $directory = realpath($configured);
        if ($directory === false || !is_dir($directory)) {
            if (!$create) {
                return null;
            }
            throw new EpodStorageException('The private delivery-proof directory is unavailable.');
        }

        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $publicDirectory = is_string($documentRoot) && $documentRoot !== ''
            ? realpath($documentRoot)
            : false;
        if ($publicDirectory !== false && $this->isSameOrChildPath($directory, $publicDirectory)) {
            throw new EpodStorageException('EPOD_STORAGE_DIR must be outside the public web directory.');
        }
        if ($create && !is_writable($directory)) {
            throw new EpodStorageException('The private delivery-proof directory is not writable.');
        }
        if ($create && PHP_OS_FAMILY !== 'Windows' && !@chmod($directory, 0700)) {
            throw new EpodStorageException('Could not restrict access to the private proof directory.');
        }
        return $directory;
    }

    // Recognize absolute paths using the current operating system’s path rules.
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
