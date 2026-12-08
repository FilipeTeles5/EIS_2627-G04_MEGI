<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;

final class DrivingLicenceDataValidator
{
    private const ALLOWED_CATEGORIES = ['AM', 'A1', 'A2', 'A', 'B1', 'B', 'BE', 'C1', 'C1E', 'C', 'CE'];

    public static function validate(array $licence): array
    {
        $number = $licence['number'] ?? null;
        if (!is_string($number) || trim($number) === '' || strlen(trim($number)) > 100) {
            throw new InvalidArgumentException('Enter a driving licence number within 100 characters.');
        }

        $categories = $licence['categories'] ?? null;
        if (!is_array($categories) || $categories === []) {
            throw new InvalidArgumentException('Select at least one driving licence category.');
        }
        if (!array_is_list($categories)) {
            throw new InvalidArgumentException('Driving licence categories must be a list.');
        }
        $seenCategories = [];
        foreach ($categories as $category) {
            if (!is_string($category) || !in_array($category, self::ALLOWED_CATEGORIES, true)) {
                throw new InvalidArgumentException('Select only valid driving licence categories.');
            }
            if (in_array($category, $seenCategories, true)) {
                throw new InvalidArgumentException('Driving licence categories must not be duplicated.');
            }
            $seenCategories[] = $category;
        }

        $expiryDate = $licence['expiry_date'] ?? null;
        if (
            !is_string($expiryDate) ||
            !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $expiryDate)
        ) {
            throw new InvalidArgumentException('Enter a valid driving licence expiry date.');
        }
        $expiry = \DateTimeImmutable::createFromFormat('!Y-m-d', $expiryDate);
        $dateErrors = \DateTimeImmutable::getLastErrors();
        if (
            !$expiry ||
            ($dateErrors !== false &&
                ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) ||
            $expiry->format('Y-m-d') !== $expiryDate
        ) {
            throw new InvalidArgumentException('Enter a valid driving licence expiry date.');
        }
        if ($expiryDate < (new \DateTimeImmutable('today'))->format('Y-m-d')) {
            throw new InvalidArgumentException('The driving licence must not be expired.');
        }

        return [
            'number' => trim($number),
            'expiry_date' => $expiryDate,
            'categories' => $seenCategories,
        ];
    }
}
