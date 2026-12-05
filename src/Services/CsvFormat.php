<?php
declare(strict_types=1);

namespace Movio\Services;

use InvalidArgumentException;
use RuntimeException;

// Reads and writes CSV files. Kept separate from business rules so both import and export reuse it.
final class CsvFormat
{
    public const MAX_ROWS = 1000;
    private const BOM = "\xEF\xBB\xBF";

    // Returns ['header' => [...], 'rows' => [['line' => 2, 'values' => [...]], ...]].
    // Accepts comma or semicolon as separator (Excel in Portuguese saves with ';').
    public static function read(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Could not open the uploaded file.');
        }
        try {
            $firstLine = fgets($handle);
            if ($firstLine === false || trim($firstLine) === '') {
                throw new InvalidArgumentException('The file is empty.');
            }
            if (str_starts_with($firstLine, self::BOM)) {
                $firstLine = substr($firstLine, strlen(self::BOM));
            }
            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
            $header = array_map(
                static fn(?string $name): string => strtolower(trim((string) $name)),
                str_getcsv(trim($firstLine), $delimiter, '"', '\\')
            );

            $rows = [];
            $line = 1;
            while (($fields = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
                $line++;
                // fgetcsv returns [null] for an empty line: skip it.
                if ($fields === [null] || (count($fields) === 1 && trim((string) $fields[0]) === '')) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw new InvalidArgumentException('The file has more than ' . self::MAX_ROWS . ' data rows.');
                }
                $rows[] = [
                    'line' => $line,
                    'values' => array_map(static fn(?string $value): string => trim((string) $value), $fields),
                ];
            }
            return ['header' => $header, 'rows' => $rows];
        } finally {
            fclose($handle);
        }
    }

    // Writes a UTF-8 CSV (with BOM so Excel shows accents correctly).
    public static function write($output, array $header, array $rows): void
    {
        fwrite($output, self::BOM);
        fputcsv($output, $header, ',', '"', '\\');
        foreach ($rows as $row) {
            $values = [];
            foreach ($header as $column) {
                $values[] = self::safeCell($row[$column] ?? null);
            }
            fputcsv($output, $values, ',', '"', '\\');
        }
    }

    // CSV injection protection: a text cell starting with = + - @ could run as a formula in Excel,
    // so it is prefixed with an apostrophe. Numbers (e.g. -8.61) are kept as they are.
    private static function safeCell(mixed $value): string
    {
        $text = $value === null ? '' : (string) $value;
        if ($text !== '' && !is_numeric($text) && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $text;
        }
        return $text;
    }
}
