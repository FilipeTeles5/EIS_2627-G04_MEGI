<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\CourierRouteMapRepository;
use Movio\Services\OsrmRouteDistance;
use RuntimeException;

final class CourierRouteMapService
{
    private CourierRouteMapRepository $repository;
    private OsrmRouteDistance $osrm;

    public function __construct(CourierRouteMapRepository $repository, OsrmRouteDistance $osrm)
    {
        $this->repository = $repository;
        $this->osrm = $osrm;
    }

    public function getItinerary(int $routeId, int $courierId): array
    {
        if ($routeId < 1 || $courierId < 1) {
            throw new InvalidArgumentException('Route identifiers must be positive integers.');
        }

        $route = $this->repository->getOwnedRoute($routeId, $courierId);
        if ($route === false) {
            throw new DomainException('Route not found.');
        }

        $stops = $this->orderStops($route['orders']);
        if ($stops === []) {
            return [
                'route_id' => $route['route_id'],
                'status' => $route['status'],
                'vehicle' => $route['vehicle'],
                'orders' => [],
                'stops' => [],
                'geometry' => null,
                'distance_km' => 0.0,
                'duration_seconds' => 0.0,
            ];
        }

        $coordinates = array_map(
            static fn(array $stop): array => [$stop['latitude'], $stop['longitude']],
            $stops
        );
        $roadRoute = $this->osrm->route($coordinates);

        return [
            'route_id' => $route['route_id'],
            'status' => $route['status'],
            'vehicle' => $route['vehicle'],
            'orders' => array_map(
                static fn(array $order): array => [
                    'order_id' => $order['order_id'],
                    'status' => $order['status'],
                ],
                $route['orders']
            ),
            'stops' => $stops,
            'geometry' => $roadRoute['geometry'],
            'distance_km' => $roadRoute['distance_km'],
            'duration_seconds' => $roadRoute['duration_seconds'],
        ];
    }

    private function orderStops(array $orders): array
    {
        if ($orders === []) {
            return [];
        }

        usort(
            $orders,
            static fn(array $left, array $right): int => $left['order_id'] <=> $right['order_id']
        );

        $pending = [];
        foreach ($orders as $order) {
            $orderId = (int) $order['order_id'];
            if ($orderId < 1 || isset($pending[$orderId])) {
                throw new RuntimeException('The route contains an invalid or duplicate order.');
            }
            $pending[$orderId] = [
                'order_id' => $orderId,
                'pickup' => [
                    $this->readCoordinate($order['origin_lat'], -90.0, 90.0, 'pickup latitude'),
                    $this->readCoordinate($order['origin_long'], -180.0, 180.0, 'pickup longitude'),
                ],
                'delivery' => [
                    $this->readCoordinate($order['dest_lat'], -90.0, 90.0, 'delivery latitude'),
                    $this->readCoordinate($order['dest_long'], -180.0, 180.0, 'delivery longitude'),
                ],
                'picked_up' => false,
                'delivered' => false,
            ];
        }

        $firstOrderId = (int) array_key_first($pending);
        $pending[$firstOrderId]['picked_up'] = true;
        $stops = [];
        $current = $this->appendStop($stops, $pending[$firstOrderId], 'pickup');

        while (true) {
            $nearestOrderId = null;
            $nearestType = null;
            $nearestCoordinates = null;
            $nearestDistance = INF;

            foreach ($pending as $orderId => $order) {
                if (!$order['picked_up']) {
                    $type = 'pickup';
                    $candidate = $order['pickup'];
                } elseif (!$order['delivered']) {
                    $type = 'delivery';
                    $candidate = $order['delivery'];
                } else {
                    continue;
                }

                $distance = $this->greatCircleDistance($current, $candidate);
                if ($distance < $nearestDistance) {
                    $nearestDistance = $distance;
                    $nearestOrderId = $orderId;
                    $nearestType = $type;
                    $nearestCoordinates = $candidate;
                }
            }

            if ($nearestOrderId === null || $nearestType === null || $nearestCoordinates === null) {
                break;
            }

            if ($nearestType === 'pickup') {
                $pending[$nearestOrderId]['picked_up'] = true;
            } else {
                $pending[$nearestOrderId]['delivered'] = true;
            }

            $current = $this->appendStop($stops, $pending[$nearestOrderId], $nearestType);
        }

        return $stops;
    }

    private function appendStop(array &$stops, array $order, string $type): array
    {
        $coordinates = $order[$type];
        $stops[] = [
            'sequence' => count($stops) + 1,
            'order_id' => $order['order_id'],
            'type' => $type,
            'latitude' => $coordinates[0],
            'longitude' => $coordinates[1],
        ];
        return $coordinates;
    }

    private function readCoordinate(mixed $value, float $minimum, float $maximum, string $name): float
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            throw new InvalidArgumentException($name . ' is not numeric.');
        }

        $coordinate = (float) $value;
        if (!is_finite($coordinate) || $coordinate < $minimum || $coordinate > $maximum) {
            throw new InvalidArgumentException($name . ' is outside its valid range.');
        }
        return $coordinate;
    }

    private function greatCircleDistance(array $from, array $to): float
    {
        $earthRadiusKm = 6371.0088;
        $latitudeDelta = deg2rad($to[0] - $from[0]);
        $longitudeDelta = deg2rad($to[1] - $from[1]);
        $fromLatitude = deg2rad($from[0]);
        $toLatitude = deg2rad($to[0]);
        $a = sin($latitudeDelta / 2) ** 2
            + cos($fromLatitude) * cos($toLatitude) * sin($longitudeDelta / 2) ** 2;
        $a = min(1.0, max(0.0, $a));
        return 2 * $earthRadiusKm * atan2(sqrt($a), sqrt(1 - $a));
    }
}
