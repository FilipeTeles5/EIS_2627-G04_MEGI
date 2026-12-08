<?php
declare(strict_types=1);

namespace Movio\BLL;

final class VehicleDocumentPolicy
{
    public static function requiresDocuments(string $vehicleType): bool
    {
        return $vehicleType !== 'Bike';
    }
}
