<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\CourierRouteLifecycleRepository;
use RuntimeException;

final class CourierRouteLifecycleService
{
    private CourierRouteLifecycleRepository $repository;
    private RoutePoolService $routePool;

    public function __construct(
        CourierRouteLifecycleRepository $repository,
        RoutePoolService $routePool
    ) {
        $this->repository = $repository;
        $this->routePool = $routePool;
    }

    public function transition(string $action, int $routeId, ?int $orderId, int $courierId): array
    {
        if ($routeId < 1 || $courierId < 1 || ($orderId !== null && $orderId < 1)) {
            throw new InvalidArgumentException('Route and order identifiers must be positive integers.');
        }
        if (!$this->repository->lockApprovedCourier($courierId)) {
            throw new DomainException('An approved Courier account is required.');
        }

        $route = $this->repository->getOwnedRouteForUpdate($routeId, $courierId);
        if ($route === false) {
            throw new \OutOfBoundsException('Route not found.');
        }

        if ($action === 'start_route') {
            return $this->startRoute($route, $routeId, $courierId);
        }
        if ($action === 'finish_route') {
            return $this->finishRoute($route, $routeId);
        }
        if (!in_array($action, ['confirm_pickup', 'prepare_delivery_completion', 'complete_delivery'], true)) {
            throw new InvalidArgumentException('Unsupported route lifecycle action.');
        }
        if ($orderId === null) {
            throw new InvalidArgumentException('order_id is required for this action.');
        }

        return $this->transitionOrder($action, $route, $routeId, $orderId, $courierId);
    }

    private function startRoute(array $route, int $routeId, int $courierId): array
    {
        if ($route['status'] !== 'planning') {
            throw new DomainException('Only a planning route can be started.');
        }
        if ($route['vehicle_approval_status'] !== 'approved') {
            throw new DomainException('The route vehicle must be approved.');
        }
        if ($this->repository->getOtherActiveRoutesForUpdate($courierId, $routeId) !== []) {
            throw new DomainException('Finish the other active route before starting this route.');
        }

        $orders = $this->repository->getRouteOrdersForUpdate($routeId);
        if ($orders === []) {
            throw new DomainException('A route must contain at least one order before it can start.');
        }
        foreach ($orders as $order) {
            if ($order['status'] !== 'initiated') {
                throw new DomainException('Every route order must be initiated before the route can start.');
            }
        }

        $payments = $this->repository->getPaymentStatesForUpdate(
            array_map(static fn(array $order): int => (int) $order['order_id'], $orders)
        );
        foreach ($payments as $payment) {
            if (!$payment['confirmed'] || $payment['pending']) {
                throw new DomainException('Every route order must have a confirmed payment and no pending payment.');
            }
        }

        $capacity = $this->repository->getRouteCapacityForUpdate($routeId);
        $this->routePool->assertCapacityWithinVehicle(
            $route,
            $capacity['weight_kg'],
            $capacity['volume_m3']
        );

        if (!$this->repository->setRouteStatus($routeId, 'planning', 'active')) {
            throw new RuntimeException('The route changed while it was being started. Refresh and try again.');
        }
        return [
            'route_id' => $routeId,
            'status' => 'active',
            'vehicle_id' => (int) $route['vehicle_id'],
            'order_count' => count($orders),
        ];
    }

    private function transitionOrder(
        string $action,
        array $route,
        int $routeId,
        int $orderId,
        int $courierId
    ): array {
        if ($route['status'] !== 'active') {
            throw new DomainException('Order progress can only be updated on an active route.');
        }
        $order = $this->repository->getRouteOrderForUpdate($routeId, $orderId);
        if ($order === false) {
            throw new \OutOfBoundsException('The order is not assigned to this Courier route.');
        }

        if ($action === 'confirm_pickup') {
            if ($order['status'] !== 'initiated') {
                throw new DomainException('Only an order awaiting pickup can be picked up.');
            }
            $this->assertNextStop($routeId, $orderId, 'pickup');
            $this->assertPaymentAndCapacity($routeId, $route, $orderId);
            $this->changeOrderStatus($orderId, 'initiated', 'in_progress', false, $courierId);
            return ['route_id' => $routeId, 'order_id' => $orderId, 'status' => 'in_progress'];
        }

        if ($order['status'] !== 'in_progress') {
            throw new DomainException('Only a previously picked-up order can be completed.');
        }
        $this->assertNextStop($routeId, $orderId, 'delivery');

        $validEpod = $this->repository->hasValidEpodForUpdate($orderId);
        $payments = $this->repository->getPaymentStatesForUpdate([$orderId]);
        $payment = $payments[$orderId] ?? ['confirmed' => false, 'pending' => false];
        $blockers = [];
        if (!$validEpod) {
            $blockers[] = 'A valid photo or signature e-POD is required.';
        }
        if (!$payment['confirmed'] || $payment['pending']) {
            $blockers[] = 'The order must have a confirmed payment and no pending payment.';
        }
        if ($action === 'prepare_delivery_completion') {
            return [
                'route_id' => $routeId,
                'order_id' => $orderId,
                'status' => 'in_progress',
                'can_complete' => $blockers === [],
                'blockers' => $blockers,
            ];
        }
        if ($blockers !== []) {
            throw new DomainException(implode(' ', $blockers));
        }
        $this->changeOrderStatus($orderId, 'in_progress', 'completed', true, $courierId);
        return ['route_id' => $routeId, 'order_id' => $orderId, 'status' => 'completed'];
    }

    private function finishRoute(array $route, int $routeId): array
    {
        if ($route['status'] !== 'active') {
            throw new DomainException('Only an active route can be finished.');
        }
        $orders = $this->repository->getRouteOrdersForUpdate($routeId);
        if ($orders === []) {
            throw new DomainException('An empty route cannot be finished.');
        }
        foreach ($orders as $order) {
            if ($order['status'] !== 'completed' || $order['completed_at'] === null) {
                throw new DomainException(
                    'Every route order must be delivered successfully with a completion time; cancelled or unresolved orders block route completion.'
                );
            }
        }
        $payments = $this->repository->getPaymentStatesForUpdate(
            array_map(static fn(array $order): int => (int) $order['order_id'], $orders)
        );
        foreach ($payments as $payment) {
            if (!$payment['confirmed'] || $payment['pending']) {
                throw new DomainException('Resolve every payment before finishing the route.');
            }
        }
        foreach ($orders as $order) {
            if (!$this->repository->hasValidEpodForUpdate((int) $order['order_id'])) {
                throw new DomainException('Every completed delivery must have a valid e-POD.');
            }
        }
        if (!$this->repository->setRouteStatus($routeId, 'active', 'completed')) {
            throw new RuntimeException('The route changed while it was being finished. Refresh and try again.');
        }
        return ['route_id' => $routeId, 'status' => 'completed'];
    }

    private function assertPaymentAndCapacity(int $routeId, array $route, int $orderId): void
    {
        $payments = $this->repository->getPaymentStatesForUpdate([$orderId]);
        $payment = $payments[$orderId] ?? ['confirmed' => false, 'pending' => false];
        if (!$payment['confirmed'] || $payment['pending']) {
            throw new DomainException('The order must have a confirmed payment and no pending payment.');
        }
        $capacity = $this->repository->getRouteCapacityForUpdate($routeId);
        $this->routePool->assertCapacityWithinVehicle(
            $route,
            $capacity['weight_kg'],
            $capacity['volume_m3']
        );
    }

    private function assertNextStop(int $routeId, int $orderId, string $type): void
    {
        $orders = $this->repository->getRouteOrdersForUpdate($routeId);
        $stops = CourierRouteMapService::buildStopSequence($orders);
        foreach ($stops as $stop) {
            $order = null;
            foreach ($orders as $candidate) {
                if ((int) $candidate['order_id'] === (int) $stop['order_id']) {
                    $order = $candidate;
                    break;
                }
            }
            if ($order === null || $order['status'] === 'cancelled') {
                throw new DomainException('A cancelled order blocks route progress until its return is resolved.');
            }
            $completed = $stop['type'] === 'pickup'
                ? in_array($order['status'], ['in_progress', 'completed'], true)
                : $order['status'] === 'completed';
            if ($completed) {
                continue;
            }
            if ((int) $stop['order_id'] !== $orderId || $stop['type'] !== $type) {
                throw new DomainException('Complete the next route stop in the displayed sequence first.');
            }
            return;
        }
        throw new DomainException('There are no remaining route stops for this action.');
    }

    private function changeOrderStatus(
        int $orderId,
        string $from,
        string $to,
        bool $complete,
        int $courierId
    ): void {
        if (!$this->repository->setOrderStatus($orderId, $from, $to, $complete)) {
            throw new RuntimeException('The order changed while it was being updated. Refresh and try again.');
        }
        $this->repository->logOrderStatus($orderId, $courierId, $to);
    }
}
