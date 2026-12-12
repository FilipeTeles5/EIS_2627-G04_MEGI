<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\CourierRouteMapRepository;
use Movio\Services\EpodStorage;
use Movio\Services\OsrmRouteDistance;
use RuntimeException;

// Builds a courier's ordered route itinerary and progress from assigned stops.
final class CourierRouteMapService
{
    private CourierRouteMapRepository $repository;
    private OsrmRouteDistance $osrm;
    private EpodStorage $epodStorage;
    private ?CourierOrderHistoryService $orderHistory;

    public function __construct(
        CourierRouteMapRepository $repository,
        OsrmRouteDistance $osrm,
        EpodStorage $epodStorage,
        ?CourierOrderHistoryService $orderHistory = null
    ) {
        $this->repository = $repository;
        $this->osrm = $osrm;
        $this->epodStorage = $epodStorage;
        $this->orderHistory = $orderHistory;
    }

    // Combine route progress with road geometry and distance for the ordered stops.
    public function getItinerary(int $routeId, int $courierId): array
    {
        $progress = $this->getProgress($routeId, $courierId);
        if ($progress['stops'] === []) {
            return $progress + [
                'geometry' => null,
                'distance_km' => 0.0,
                'duration_seconds' => 0.0,
            ];
        }

        $coordinates = array_map(
            static fn(array $stop): array => [$stop['latitude'], $stop['longitude']],
            $progress['stops']
        );
        $roadRoute = $this->osrm->route($coordinates);
        return $progress + [
            'geometry' => $roadRoute['geometry'],
            'distance_km' => $roadRoute['distance_km'],
            'duration_seconds' => $roadRoute['duration_seconds'],
        ];
    }

    // Validate proof files and derive stop states, the next stop, and route-completion eligibility.
    public function getProgress(int $routeId, int $courierId): array
    {
        if ($routeId < 1 || $courierId < 1) {
            throw new InvalidArgumentException('Route identifiers must be positive integers.');
        }
        $route = $this->repository->getOwnedRoute($routeId, $courierId);
        if ($route === false) {
            throw new DomainException('Route not found.');
        }

        // Validate stored proof references before exposing route completion progress.
        foreach ($route['orders'] as &$order) {
            $order['proof_valid'] = in_array($order['proof_type'], ['photo', 'signature'], true) &&
                is_string($order['proof_file_path']) &&
                trim($order['proof_file_path']) !== '' &&
                $order['proof_submitted_at'] !== null &&
                $this->epodStorage->isValidStoredProof(
                    $order['proof_file_path'],
                    $order['proof_type']
                );
        }
        unset($order);

        $startingLocation = $this->orderHistory === null
            ? null
            : $this->orderHistory->getLastKnownLocation($courierId, $routeId);
        $stops = self::buildStopSequence($route['orders'], $startingLocation);
        $ordersById = [];
        foreach ($route['orders'] as $order) {
            $ordersById[(int) $order['order_id']] = $order;
        }
        // Translate each planned stop into its current pickup or delivery status.
        foreach ($stops as &$stop) {
            $order = $ordersById[$stop['order_id']];
            // WP4: a returned order (RTO resolved by returning it) has no remaining stops.
            if ($stop['type'] === 'pickup') {
                $stop['status'] = in_array($order['status'], ['in_progress', 'completed', 'returned'], true)
                    ? 'completed'
                    : ($order['status'] === 'cancelled' ? 'cancelled' : 'pending');
            } else {
                $stop['status'] = in_array($order['status'], ['completed', 'returned'], true)
                    ? 'completed'
                    : ($order['status'] === 'cancelled'
                        ? 'cancelled'
                        : ($order['status'] === 'initiated' ? 'awaiting_pickup' : 'pending'));
            }
        }
        unset($stop);

        $nextStopIndex = null;
        foreach ($stops as $index => $stop) {
            if ($stop['status'] === 'cancelled') {
                break;
            }
            if ($stop['status'] !== 'completed') {
                $nextStopIndex = $index;
                break;
            }
        }
        foreach ($stops as $index => &$stop) {
            $stop['is_next'] = $index === $nextStopIndex;
        }
        unset($stop);

        // A route can finish only when orders, payments, and required proofs are all resolved.
        $allOrdersCompleted = $route['orders'] !== [];
        $hasPaymentBlocker = false;
        $lastCompletedDelivery = null;
        foreach ($route['orders'] as $order) {
            $allOrdersCompleted = $allOrdersCompleted
                && ($order['status'] === 'returned'
                    || ($order['status'] === 'completed' && $order['completed_at'] !== null));
            $hasPaymentBlocker = $hasPaymentBlocker
                || !$order['payment_confirmed']
                || $order['payment_pending'];
            if (
                $order['status'] === 'completed'
                && $order['completed_at'] !== null
                && ($lastCompletedDelivery === null
                    || strcmp($order['completed_at'], $lastCompletedDelivery['completed_at']) > 0)
            ) {
                $lastCompletedDelivery = [
                    'order_id' => $order['order_id'],
                    'latitude' => (float) $order['dest_lat'],
                    'longitude' => (float) $order['dest_long'],
                    'completed_at' => $order['completed_at'],
                ];
            }
        }
        $canFinish = $route['status'] === 'active'
            && $allOrdersCompleted
            && !$hasPaymentBlocker
            && !array_filter(
                $route['orders'],
                static fn(array $order): bool => !$order['proof_valid'] && $order['status'] !== 'returned'
            );

        return [
            'route_id' => $route['route_id'],
            'status' => $route['status'],
            'vehicle' => $route['vehicle'],
            'orders' => array_map(
                static fn(array $order): array => [
                    'order_id' => $order['order_id'],
                    'status' => $order['status'],
                    'completed_at' => $order['completed_at'],
                    'proof_valid' => $order['proof_valid'],
                ],
                $route['orders']
            ),
            'stops' => $stops,
            'last_completed_delivery' => $lastCompletedDelivery,
            'progress' => [
                'completed_stops' => count(array_filter(
                    $stops,
                    static fn(array $stop): bool => $stop['status'] === 'completed'
                )),
                'total_stops' => count($stops),
                'next_stop' => $nextStopIndex === null ? null : $stops[$nextStopIndex],
                'can_finish' => $canFinish,
            ],
        ];
    }

    // Create a stable nearest-stop itinerary while ensuring each pickup precedes its delivery.
    public static function buildStopSequence(array $orders, ?array $startingLocation = null): array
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
                    self::readCoordinate($order['origin_lat'], -90.0, 90.0, 'pickup latitude'),
                    self::readCoordinate($order['origin_long'], -180.0, 180.0, 'pickup longitude'),
                ],
                'delivery' => [
                    self::readCoordinate($order['dest_lat'], -90.0, 90.0, 'delivery latitude'),
                    self::readCoordinate($order['dest_long'], -180.0, 180.0, 'delivery longitude'),
                ],
                'picked_up' => false,
                'delivered' => false,
            ];
        }

        $firstOrderId = (int) array_key_first($pending);
        if ($startingLocation !== null) {
            $start = [
                self::readCoordinate($startingLocation['latitude'] ?? null, -90.0, 90.0, 'starting latitude'),
                self::readCoordinate($startingLocation['longitude'] ?? null, -180.0, 180.0, 'starting longitude'),
            ];
            $closestDistance = INF;
            foreach ($pending as $orderId => $order) {
                $distance = self::greatCircleDistance($start, $order['pickup']);
                if ($distance < $closestDistance) {
                    $closestDistance = $distance;
                    $firstOrderId = $orderId;
                }
            }
        }
        $pending[$firstOrderId]['picked_up'] = true;
        $stops = [];
        $current = self::appendStop($stops, $pending[$firstOrderId], 'pickup');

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

                $distance = self::greatCircleDistance($current, $candidate);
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

            $current = self::appendStop($stops, $pending[$nearestOrderId], $nearestType);
        }

        return $stops;
    }

    // Append a numbered stop and return its coordinates as the next route origin.
    private static function appendStop(array &$stops, array $order, string $type): array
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

    // Reject nonnumeric or out-of-range coordinates before distance calculations.
    private static function readCoordinate(mixed $value, float $minimum, float $maximum, string $name): float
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

    // Calculate the spherical great-circle distance between two latitude/longitude pairs.
    public static function greatCircleDistance(array $from, array $to): float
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
