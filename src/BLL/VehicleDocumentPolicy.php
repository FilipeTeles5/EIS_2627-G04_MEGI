<?php
declare(strict_types=1);

namespace Movio\BLL;

// Defines which vehicle types require registration plates and supporting documents.
final class VehicleDocumentPolicy
{
    public static function requiresLicensePlate(string $vehicleType): bool
    {
        return $vehicleType !== 'Bike';
    }

    public static function requiresDocuments(string $vehicleType): bool
    {
        return self::requiresLicensePlate($vehicleType);
    }
}
