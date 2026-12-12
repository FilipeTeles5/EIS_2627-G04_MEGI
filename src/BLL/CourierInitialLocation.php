<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;

// Normalizes an optional latitude/longitude pair for a courier starting location.
final class CourierInitialLocation
{
    // Normalize both optional coordinates, requiring either a complete valid pair or two blank values.
    public static function fromInput(mixed $latitude, mixed $longitude): ?array
    {
        $latitude = self::parseCoordinate($latitude, -90.0, 90.0, 'latitude');
        $longitude = self::parseCoordinate($longitude, -180.0, 180.0, 'longitude');

        if ($latitude === null && $longitude === null) {
            return null;
        }
        if ($latitude === null || $longitude === null) {
            throw new InvalidArgumentException('Enter both starting-location coordinates or leave both blank.');
        }

        return [
            'latitude' => round($latitude, 6),
            'longitude' => round($longitude, 6),
        ];
    }

    // Convert a nullable coordinate input to a finite number within its geographic bounds.
    private static function parseCoordinate(
        mixed $value,
        float $minimum,
        float $maximum,
        string $name
    ): ?float {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
        }
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            throw new InvalidArgumentException('The starting-location ' . $name . ' must be numeric.');
        }

        $coordinate = (float) $value;
        if (!is_finite($coordinate) || $coordinate < $minimum || $coordinate > $maximum) {
            throw new InvalidArgumentException('The starting-location ' . $name . ' is outside its valid range.');
        }

        return $coordinate;
    }
}
