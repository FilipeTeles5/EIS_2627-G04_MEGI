<?php
declare(strict_types=1);

namespace Movio\Services;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class OsrmRouteDistance
{
    private string $baseUrl;

    public function __construct(?string $baseUrl = null)
    {
        // Allow a local/test router while defaulting to the public OSRM endpoint.
        $environmentUrl = getenv('OSRM_BASE_URL');
        $this->baseUrl = rtrim(
            $baseUrl ?? ($environmentUrl !== false && $environmentUrl !== ''
                ? $environmentUrl
                : 'https://router.project-osrm.org'),
            '/'
        );
    }

    public function distanceKm(
        float $originLat,
        float $originLong,
        float $destinationLat,
        float $destinationLong
    ): float {
        // OSRM expects longitude,latitude pairs and returns route distance in metres.
        $this->validateCoordinate($originLat, -90.0, 90.0, 'origin latitude');
        $this->validateCoordinate($destinationLat, -90.0, 90.0, 'destination latitude');
        $this->validateCoordinate($originLong, -180.0, 180.0, 'origin longitude');
        $this->validateCoordinate($destinationLong, -180.0, 180.0, 'destination longitude');

        $coordinates = implode(';', [
            number_format($originLong, 6, '.', '') . ',' . number_format($originLat, 6, '.', ''),
            number_format($destinationLong, 6, '.', '') . ',' . number_format($destinationLat, 6, '.', ''),
        ]);
        $route = $this->requestRoute($coordinates, 'overview=false&alternatives=false&steps=false');

        return (float) $route['distance'] / 1000;
    }

    /**
     * Request a road route through latitude/longitude pairs and return OSRM GeoJSON.
     *
     * @param array<int, array{0: int|float|string, 1: int|float|string}> $coordinates
     * @return array{geometry: array, distance_km: float, duration_seconds: float}
     */
    public function route(array $coordinates): array
    {
        if (count($coordinates) < 2) {
            throw new InvalidArgumentException('A road route requires at least two coordinates.');
        }

        $osrmCoordinates = [];
        foreach ($coordinates as $coordinate) {
            if (
                !is_array($coordinate)
                || count($coordinate) !== 2
                || !array_key_exists(0, $coordinate)
                || !array_key_exists(1, $coordinate)
                || (!is_int($coordinate[0]) && !is_float($coordinate[0]) && !is_string($coordinate[0]))
                || (!is_int($coordinate[1]) && !is_float($coordinate[1]) && !is_string($coordinate[1]))
                || !is_numeric($coordinate[0])
                || !is_numeric($coordinate[1])
            ) {
                throw new InvalidArgumentException('Every route coordinate must contain latitude and longitude.');
            }

            $latitude = (float) $coordinate[0];
            $longitude = (float) $coordinate[1];
            $this->validateCoordinate($latitude, -90.0, 90.0, 'latitude');
            $this->validateCoordinate($longitude, -180.0, 180.0, 'longitude');
            $osrmCoordinates[] = number_format($longitude, 6, '.', '') . ','
                . number_format($latitude, 6, '.', '');
        }

        $route = $this->requestRoute(
            implode(';', $osrmCoordinates),
            'overview=full&geometries=geojson&alternatives=false&steps=false'
        );
        $geometry = $route['geometry'] ?? null;
        if (
            !is_array($geometry)
            || ($geometry['type'] ?? null) !== 'LineString'
            || !is_array($geometry['coordinates'] ?? null)
            || count($geometry['coordinates']) < 2
        ) {
            throw new OsrmRouteDistanceException('OSRM did not return a complete GeoJSON route geometry.');
        }

        foreach ($geometry['coordinates'] as $point) {
            if (
                !is_array($point)
                || count($point) !== 2
                || !is_numeric($point[0] ?? null)
                || !is_numeric($point[1] ?? null)
                || !is_finite((float) $point[0])
                || !is_finite((float) $point[1])
                || (float) $point[0] < -180.0
                || (float) $point[0] > 180.0
                || (float) $point[1] < -90.0
                || (float) $point[1] > 90.0
            ) {
                throw new OsrmRouteDistanceException('OSRM returned invalid GeoJSON route coordinates.');
            }
        }

        if (
            !isset($route['distance'], $route['duration'])
            || !is_numeric($route['distance'])
            || !is_numeric($route['duration'])
            || !is_finite((float) $route['distance'])
            || !is_finite((float) $route['duration'])
            || (float) $route['distance'] < 0
            || (float) $route['duration'] < 0
        ) {
            throw new OsrmRouteDistanceException('OSRM did not return valid route distance and duration.');
        }

        return [
            'geometry' => $geometry,
            'distance_km' => (float) $route['distance'] / 1000,
            'duration_seconds' => (float) $route['duration'],
        ];
    }

    private function requestRoute(string $coordinates, string $options): array
    {
        if (!function_exists('curl_init')) {
            throw new OsrmRouteDistanceException('The PHP cURL extension is not available.');
        }

        $url = $this->baseUrl . '/route/v1/driving/' . $coordinates . '?' . $options;
        $handle = curl_init($url);
        if ($handle === false) {
            throw new OsrmRouteDistanceException('Could not initialize the OSRM request.');
        }

        if (!curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'Movio/1.0',
        ])) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new OsrmRouteDistanceException('Could not configure the OSRM request: ' . $error);
        }

        $response = curl_exec($handle);
        $curlError = curl_error($handle);
        $httpStatus = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($response === false) {
            throw new OsrmRouteDistanceException('OSRM request failed: ' . $curlError);
        }
        if ($httpStatus < 200 || $httpStatus >= 300) {
            throw new OsrmRouteDistanceException('OSRM returned HTTP status ' . $httpStatus . '.');
        }

        try {
            $payload = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new OsrmRouteDistanceException('OSRM returned invalid JSON.', 0, $exception);
        }

        $route = is_array($payload) ? ($payload['routes'][0] ?? null) : null;
        if (!is_array($payload) || ($payload['code'] ?? null) !== 'Ok' || !is_array($route)) {
            $code = is_array($payload) ? (string) ($payload['code'] ?? 'unknown response') : 'unknown response';
            throw new OsrmRouteDistanceException('OSRM did not return a valid route: ' . $code);
        }

        if (
            !isset($route['distance'])
            || !is_numeric($route['distance'])
            || !is_finite((float) $route['distance'])
            || (float) $route['distance'] < 0
        ) {
            throw new OsrmRouteDistanceException('OSRM did not return a valid route distance.');
        }

        return $route;
    }

    private function validateCoordinate(float $coordinate, float $minimum, float $maximum, string $name): void
    {
        if (!is_finite($coordinate) || $coordinate < $minimum || $coordinate > $maximum) {
            throw new InvalidArgumentException($name . ' is outside its valid range.');
        }
    }
}

final class OsrmRouteDistanceException extends RuntimeException
{
}
