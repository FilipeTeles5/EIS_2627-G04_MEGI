<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\CourierRouteLifecycleRepository;
use Movio\Services\EpodStorage;
use Movio\Services\VehicleDocumentStorage;
use RuntimeException;

// Coordinates route starts, delivery completion, reassignment, and status transitions.
final class CourierRouteLifecycleService
{
    private CourierRouteLifecycleRepository $repository;
    private EpodStorage $epodStorage;
    private DrivingLicenceVehicleEligibilityService $drivingLicenceEligibility;
    private VehicleDocumentStorage $vehicleDocumentStorage;
    private ?CourierOrderHistoryService $orderHistory;

    public function __construct(
        CourierRouteLifecycleRepository $repository,
        EpodStorage $epodStorage,
        DrivingLicenceVehicleEligibilityService $drivingLicenceEligibility,
        ?VehicleDocumentStorage $vehicleDocumentStorage = null,
        ?CourierOrderHistoryService $orderHistory = null
    ) {
        $this->repository = $repository;
        $this->epodStorage = $epodStorage;
        $this->drivingLicenceEligibility = $drivingLicenceEligibility;
        $this->vehicleDocumentStorage = $vehicleDocumentStorage ?? new VehicleDocumentStorage();
        $this->orderHistory = $orderHistory;
    }

    // Validate the active route, stop order, and payment before storing proof; remove the file if persistence fails.
    public function completeDeliveryWithProof(
        int $orderId,
        int $courierId,
        string $proofType,
        array $upload
    ): array {
        if ($orderId < 1 || $courierId < 1) {
            throw new InvalidArgumentException('Order identifiers must be positive integers.');
        }
        if (!in_array($proofType, ['photo', 'signature'], true)) {
            throw new InvalidArgumentException('proof_type must be photo or signature.');
        }
        if (!$this->repository->lockApprovedCourier($courierId)) {
            throw new DomainException('An approved Courier account is required.');
        }

        $routeId = $this->repository->getOwnedRouteIdForOrderForUpdate($orderId, $courierId);
        if ($routeId === false) {
            throw new \OutOfBoundsException('The order is not assigned to this Courier.');
        }
        $route = $this->repository->getOwnedRouteForUpdate($routeId, $courierId);
        if ($route === false) {
            throw new \OutOfBoundsException('The active route was not found.');
        }
        if ($route['status'] !== 'active') {
            throw new DomainException('Delivery proof can only complete an order on an active route.');
        }

        $order = $this->repository->getRouteOrderForUpdate($routeId, $orderId);
        if ($order === false) {
            throw new \OutOfBoundsException('The order is not assigned to this Courier route.');
        }
        $this->assertNotOnRtoHold($order);
        $this->assertNotMarkedForReassignment($order);
        if ($order['status'] !== 'in_progress') {
            throw new DomainException('Only a previously picked-up order can be completed.');
        }
        $this->assertNextStop($routeId, $orderId, 'delivery', $courierId);

        $payments = $this->repository->getPaymentStatesForUpdate([$orderId]);
        $payment = $payments[$orderId] ?? ['confirmed' => false, 'pending' => false];
        if (!$payment['confirmed'] || $payment['pending']) {
            throw new DomainException('The order must have a confirmed payment and no pending payment.');
        }
        if ($this->repository->getEpodForUpdate($orderId) !== false) {
            throw new DomainException('An e-POD has already been registered for this order.');
        }

        $filePath = $this->epodStorage->storeUploadedFile($upload, $proofType);
        try {
            $this->repository->insertEpod($orderId, $proofType, $filePath);
            $this->changeOrderStatus($orderId, 'in_progress', 'completed', true, $courierId);
        } catch (\Throwable $exception) {
            try {
                $this->epodStorage->deleteStoredFile($filePath);
            } catch (\Movio\Services\EpodStorageException $cleanupException) {
                error_log($cleanupException->getMessage());
            }
            throw $exception;
        }
        return [
            'route_id' => $routeId,
            'order_id' => $orderId,
            'status' => 'completed',
            'proof_type' => $proofType,
            'stored_file_path' => $filePath,
        ];
    }

    // Dispatch a route action to route start, route finish, or the selected order transition.
    public function transition(
        string $action,
        int $routeId,
        ?int $orderId,
        int $courierId,
        bool $atPickupLocation = false
    ): array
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
        if (!in_array($action, [
            'confirm_pickup',
            'prepare_delivery_completion',
            'complete_delivery',
            'release_order_for_reassignment',
        ], true)) {
            throw new InvalidArgumentException('Unsupported route lifecycle action.');
        }
        if ($orderId === null) {
            throw new InvalidArgumentException('order_id is required for this action.');
        }

        return $this->transitionOrder(
            $action,
            $route,
            $routeId,
            $orderId,
            $courierId,
            $atPickupLocation
        );
    }

    // Check route, vehicle, licence, documents, orders, payments, and capacity before activating the route.
    private function startRoute(array $route, int $routeId, int $courierId): array
    {
        if ($route['status'] !== 'planning') {
            throw new DomainException('Only a planning route can be started.');
        }
        if ($route['vehicle_approval_status'] !== 'approved') {
            throw new DomainException('The route vehicle must be approved.');
        }
        $this->drivingLicenceEligibility->requireEligibleType($courierId, $route['type_name']);
        if (VehicleDocumentPolicy::requiresDocuments($route['type_name']) &&
            (!$this->vehicleDocumentStorage->isDocumentEligible(
                is_string($route['insurance_expiry_date'] ?? null)
                    ? $route['insurance_expiry_date']
                    : null,
                is_string($route['insurance_expiry_doc'] ?? null)
                    ? $route['insurance_expiry_doc']
                    : null
            ) || !$this->vehicleDocumentStorage->isDocumentEligible(
                is_string($route['inspection_expiry_date'] ?? null)
                    ? $route['inspection_expiry_date']
                    : null,
                is_string($route['inspection_expiry_doc'] ?? null)
                    ? $route['inspection_expiry_doc']
                    : null
            ))) {
            throw new DomainException('The route vehicle needs valid, unexpired insurance and inspection documents.');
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
        RoutePoolService::assertCapacityWithinVehicle(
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

    // Apply pickup, completion-readiness, delivery, or reassignment logic to an active route order.
    private function transitionOrder(
        string $action,
        array $route,
        int $routeId,
        int $orderId,
        int $courierId,
        bool $atPickupLocation
    ): array {
        if ($route['status'] !== 'active') {
            throw new DomainException('Order progress can only be updated on an active route.');
        }
        $order = $this->repository->getRouteOrderForUpdate($routeId, $orderId);
        if ($order === false) {
            throw new \OutOfBoundsException('The order is not assigned to this Courier route.');
        }
        if ($action === 'release_order_for_reassignment') {
            return $this->releaseOrderForReassignment(
                $routeId,
                $orderId,
                $courierId,
                $order,
                $atPickupLocation
            );
        }
        $this->assertNotOnRtoHold($order);
        $this->assertNotMarkedForReassignment($order);

        // Pickup actions validate the next pickup stop; delivery actions require an in-progress order.
        if ($action === 'confirm_pickup') {
            if ($order['status'] !== 'initiated') {
                throw new DomainException('Only an order awaiting pickup can be picked up.');
            }
            $this->assertNextStop($routeId, $orderId, 'pickup', $courierId);
            $this->assertPaymentAndCapacity($routeId, $route, $orderId);
            $this->changeOrderStatus($orderId, 'initiated', 'in_progress', false, $courierId);
            return ['route_id' => $routeId, 'order_id' => $orderId, 'status' => 'in_progress'];
        }

        if ($order['status'] !== 'in_progress') {
            throw new DomainException('Only a previously picked-up order can be completed.');
        }
        $this->assertNextStop($routeId, $orderId, 'delivery', $courierId);

        $validEpod = $this->hasValidEpodForUpdate($orderId);
        $payments = $this->repository->getPaymentStatesForUpdate([$orderId]);
        $payment = $payments[$orderId] ?? ['confirmed' => false, 'pending' => false];
        $blockers = [];
        if (!$validEpod) {
            $blockers[] = 'A valid photo or signature e-POD is required.';
        }
        if (!$payment['confirmed'] || $payment['pending']) {
            $blockers[] = 'The order must have a confirmed payment and no pending payment.';
        }
        // Return unmet proof or payment requirements before allowing completion.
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

    // Release an eligible order at its pickup location after settling payment and expire its pending proposals.
    private function releaseOrderForReassignment(
        int $routeId,
        int $orderId,
        int $courierId,
        array $order,
        bool $atPickupLocation
    ): array {
        if ((int) $order['reassignment_required'] !== 1) {
            throw new DomainException('This order has not been marked for reassignment.');
        }
        if (!$atPickupLocation) {
            throw new DomainException('Confirm that the parcel is at its original pickup location.');
        }
        if (!in_array($order['status'], ['initiated', 'in_progress', 'rto_hold'], true)) {
            throw new DomainException('This order cannot be released for reassignment in its current state.');
        }
        if ($this->repository->hasUnpaidReassignmentIncidentForUpdate($orderId)) {
            throw new DomainException('The extra payment must be confirmed before releasing this order.');
        }
        $payments = $this->repository->getPaymentStatesForUpdate([$orderId]);
        $payment = $payments[$orderId] ?? ['confirmed' => false, 'pending' => false];
        if (!$payment['confirmed'] || $payment['pending']) {
            throw new DomainException('The order must have a confirmed payment and no pending payment.');
        }
        if (!$this->repository->releaseOrderForReassignment($routeId, $orderId, $courierId)) {
            throw new RuntimeException('The order changed while being released. Refresh and try again.');
        }
        $this->repository->expirePendingProposalsForReassignment($orderId);
        $this->repository->logOrderStatus($orderId, $courierId, 'pending');
        $routeClosed = $this->repository->closeRouteIfEmpty($routeId);
        return [
            'route_id' => $routeId,
            'order_id' => $orderId,
            'status' => 'pending',
            'route_closed' => $routeClosed,
            'assignment_generation' => (int) $order['assignment_generation'] + 1,
        ];
    }

    // Require every order, payment, and proof to be resolved before completing the active route.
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
            // WP4: an order returned to the sender after an RTO is resolved and does not block the route.
            if ($order['status'] === 'returned') {
                continue;
            }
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
            if ($order['status'] === 'returned') {
                continue;
            }
            if (!$this->hasValidEpodForUpdate((int) $order['order_id'])) {
                throw new DomainException('Every completed delivery must have a valid e-POD.');
            }
        }
        if (!$this->repository->setRouteStatus($routeId, 'active', 'completed')) {
            throw new RuntimeException('The route changed while it was being finished. Refresh and try again.');
        }
        return ['route_id' => $routeId, 'status' => 'completed'];
    }

    // Require a settled confirmed payment and recheck the route’s combined vehicle load.
    private function assertPaymentAndCapacity(int $routeId, array $route, int $orderId): void
    {
        $payments = $this->repository->getPaymentStatesForUpdate([$orderId]);
        $payment = $payments[$orderId] ?? ['confirmed' => false, 'pending' => false];
        if (!$payment['confirmed'] || $payment['pending']) {
            throw new DomainException('The order must have a confirmed payment and no pending payment.');
        }
        $capacity = $this->repository->getRouteCapacityForUpdate($routeId);
        RoutePoolService::assertCapacityWithinVehicle(
            $route,
            $capacity['weight_kg'],
            $capacity['volume_m3']
        );
    }

    // Verify the locked proof record and revalidate the referenced private image file.
    private function hasValidEpodForUpdate(int $orderId): bool
    {
        $proof = $this->repository->getEpodForUpdate($orderId);
        return $proof !== false &&
            in_array($proof['proof_type'], ['photo', 'signature'], true) &&
            trim((string) $proof['file_path']) !== '' &&
            $proof['submitted_at'] !== null &&
            $this->epodStorage->isValidStoredProof(
                (string) $proof['file_path'],
                (string) $proof['proof_type']
            );
    }

    // Build the route stop sequence and reject progress that skips a blocking or earlier stop.
    private function assertNextStop(int $routeId, int $orderId, string $type, int $courierId): void
    {
        $orders = $this->repository->getRouteOrdersForUpdate($routeId);
        $startingLocation = $this->orderHistory === null
            ? null
            : $this->orderHistory->getLastKnownLocation($courierId, $routeId);
        $stops = CourierRouteMapService::buildStopSequence($orders, $startingLocation);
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
            // WP4: a returned order has no remaining stops; an order on RTO hold stops the route.
            if ($order['status'] === 'returned') {
                continue;
            }
            $this->assertNotOnRtoHold($order);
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

    // WP4: the Courier must halt while an order waits for the Client to pay the extra weight fee.
    private function assertNotOnRtoHold(array $order): void
    {
        if ($order['status'] === 'rto_hold') {
            throw new DomainException(
                'Order #' . (int) $order['order_id'] . ' is on RTO hold until the client pays the extra weight fee. Stop the delivery.'
            );
        }
    }

    // Prevent collection or delivery of an order already flagged for reassignment.
    private function assertNotMarkedForReassignment(array $order): void
    {
        if ((int) $order['reassignment_required'] === 1) {
            throw new DomainException(
                'Order #' . (int) $order['order_id'] .
                ' exceeds vehicle capacity and must be released for reassignment before collection or delivery.'
            );
        }
    }

    // Apply a conditional order-state update and record the resulting status in the audit log.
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
