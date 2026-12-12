<?php
declare(strict_types=1);

namespace Movio\Services;

// Validates product categories against the supported set.
final class ProductCategory
{
    public const VALUES = [
        'Electronics',
        'Food',
        'Furniture',
        'Clothing',
        'Books',
        'Documents',
        'Home appliances',
        'Home',
        'Sports',
        'Other',
    ];

    public static function isValid(string $category): bool
    {
        return in_array($category, self::VALUES, true);
    }
}
