<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\DeliveryProposalRepository;
use OutOfBoundsException;
use OverflowException;
use PDO;
use Throwable;

// Manages proposal eligibility, dispatch-cycle state, responses, and assignments.
final class DeliveryProposalService
{
    private PDO $pdo;
    private DeliveryProposalRepository $repository;
    private RoutePoolService $routePoolService;
    private CourierVehicleService $vehicleService;

    public function __construct(
        PDO $pdo,
        DeliveryProposalRepository $repository,
        RoutePoolService $routePoolService,
        CourierVehicleService $vehicleService
    ) {
        $this->pdo = $pdo;
        $this->repository = $repository;
        $this->routePoolService = $routePoolService;
        $this->vehicleService = $vehicleService;
    }

    // Lock and recheck order, payment, courier, and proposal history before creating a pending proposal.
    public function createProposal(int $orderId, int $courierId): array
    {
        $this->validateIdentifiers($orderId, $courierId);

        return $this->transactional(function () use ($orderId, $courierId): array {
            $order = $this->repository->getOrderForUpdate($orderId);
            if ($order === false) {
                throw new OutOfBoundsException('The order does not exist.');
            }
            if ((int) ($order['reassignment_excluded_courier_id'] ?? 0) === $courierId) {
                throw new DomainException('The Courier who released this order cannot receive its reassignment proposal.');
            }
            if ((int) $order['dispatch_available_to_all'] === 1) {
                throw new DomainException('This order is already available to all eligible Couriers.');
            }
            if (!$this->repository->isOrderEligibleForProposal($orderId)) {
                throw new DomainException('Only paid, pending and unassigned orders can receive a proposal.');
            }
            $paymentStates = $this->repository->getPaymentStatesForUpdate($orderId);
            if (!$paymentStates['confirmed'] || $paymentStates['pending']) {
                throw new DomainException('The order must have a confirmed payment and no pending payment.');
            }
            if (!$this->repository->lockApprovedCourier($courierId)) {
                throw new DomainException('An approved Courier account is required.');
            }
            if ($this->vehicleService->getApprovedVehicles($courierId, true) === []) {
                throw new DomainException('The Courier has no eligible approved vehicle for this delivery.');
            }

            $this->repository->expireDueProposals($orderId);
            if ($this->repository->hasAcceptedProposalForOrderForUpdate($orderId)) {
                throw new DomainException('This order already has an accepted proposal.');
            }
            if ($this->repository->getPendingProposalForOrderForUpdate($orderId) !== false) {
                throw new DomainException('This order already has a pending proposal.');
            }
            if ($this->repository->hasProposalForCourierForUpdate($orderId, $courierId)) {
                throw new DomainException('This Courier has already received a proposal for this order.');
            }

            $proposalId = $this->repository->createPendingProposal($orderId, $courierId);
            $this->repository->clearDispatchCycleCooldown(
                $orderId,
                (int) $order['assignment_generation'],
                (int) $order['dispatch_cycle']
            );
            $proposal = $this->repository->findProposal($proposalId);
            if ($proposal === false) {
                throw new DomainException('The delivery proposal could not be loaded after creation.');
            }
            return $proposal;
        });
    }

    // Revalidate proposal ownership and cycle state, then atomically record rejection or assignment.
    public function respondToProposal(int $proposalId, int $courierId, string $decision): array
    {
        if ($proposalId < 1 || $courierId < 1) {
            throw new InvalidArgumentException('Proposal and Courier identifiers must be positive integers.');
        }
        if (!in_array($decision, ['accepted', 'rejected'], true)) {
            throw new InvalidArgumentException('A proposal response must be accepted or rejected.');
        }

        $updatedProposal = $this->transactional(function () use ($proposalId, $courierId, $decision): array {
            $initialProposal = $this->repository->findProposal($proposalId);
            if ($initialProposal === false) {
                throw new OutOfBoundsException('The delivery proposal does not exist.');
            }
            if ((int) $initialProposal['courier_id'] !== $courierId) {
                throw new OutOfBoundsException('The delivery proposal is not available to this Courier.');
            }

            $orderId = (int) $initialProposal['order_id'];
            $currentOrder = $this->repository->getOrderForUpdate($orderId);
            if ($currentOrder === false) {
                throw new OutOfBoundsException('The order for this proposal does not exist.');
            }
            if (
                (int) $initialProposal['assignment_generation'] !==
                    (int) $currentOrder['assignment_generation'] ||
                (int) $initialProposal['dispatch_cycle'] !== (int) $currentOrder['dispatch_cycle']
            ) {
                throw new DomainException('This proposal belongs to an earlier dispatch attempt.');
            }
            if ((int) ($currentOrder['reassignment_excluded_courier_id'] ?? 0) === $courierId) {
                throw new DomainException('The Courier who released this order cannot accept its reassignment proposal.');
            }
            if (!$this->repository->lockApprovedCourier($courierId)) {
                throw new DomainException('An approved Courier account is required to answer a proposal.');
            }
            if ((int) $currentOrder['dispatch_available_to_all'] === 1) {
                throw new DomainException('This order is already available to all eligible Couriers.');
            }

            $proposal = $this->repository->getProposalForUpdate($proposalId);
            if (
                $proposal === false ||
                (int) $proposal['order_id'] !== $orderId ||
                (int) $proposal['courier_id'] !== $courierId
            ) {
                throw new OutOfBoundsException('The delivery proposal is not available to this Courier.');
            }
            if ($proposal['status'] !== 'pending') {
                throw new DomainException('Only a pending proposal can be answered.');
            }

            $this->repository->expireDueProposals($orderId);
            $proposal = $this->repository->findProposal($proposalId);
            if ($proposal !== false && $proposal['status'] === 'expired') {
                return $proposal;
            }
            if ($proposal === false || $proposal['status'] !== 'pending') {
                throw new DomainException('The proposal response window has expired.');
            }
            if (!$this->repository->isOrderEligibleForProposal($orderId)) {
                throw new DomainException('The order is no longer available for a proposal response.');
            }
            if (
                $decision === 'accepted' &&
                $this->repository->hasAcceptedProposalForOrderForUpdate($orderId, $proposalId)
            ) {
                throw new DomainException('Another proposal for this order has already been accepted.');
            }
            $assignment = null;
            if ($decision === 'accepted') {
                $assignment = $this->assignAcceptedProposal($orderId, $courierId);
            }
            if (!$this->repository->updatePendingProposalStatus($proposalId, $decision)) {
                throw new DomainException('The proposal changed before the response could be saved.');
            }

            $updatedProposal = $this->repository->findProposal($proposalId);
            if ($updatedProposal === false) {
                throw new DomainException('The delivery proposal could not be loaded after its response.');
            }
            if ($assignment !== null) {
                $updatedProposal['assignment'] = $assignment;
            }
            return $updatedProposal;
        });

        return $updatedProposal;
    }

    // Expire overdue proposals before returning the order’s proposal history.
    public function getProposalsForOrder(int $orderId): array
    {
        if ($orderId < 1) {
            throw new InvalidArgumentException('Order identifiers must be positive integers.');
        }

        return $this->transactional(function () use ($orderId): array {
            $this->repository->expireDueProposals($orderId);
            return $this->repository->getProposalsForOrder($orderId);
        });
    }

    // Expire overdue proposals before listing couriers already contacted for the order.
    public function getCourierIdsAlreadyProposed(int $orderId): array
    {
        if ($orderId < 1) {
            throw new InvalidArgumentException('Order identifiers must be positive integers.');
        }

        return $this->transactional(function () use ($orderId): array {
            $this->repository->expireDueProposals($orderId);
            return $this->repository->getCourierIdsAlreadyProposed($orderId);
        });
    }

    // Expire overdue pending proposals inside the service’s transaction boundary.
    public function expireExpiredProposals(): int
    {
        return $this->transactional(
            fn(): int => $this->repository->expireDueProposals()
        );
    }

    // Expire due proposals and return the distinct orders that need another dispatch attempt.
    public function expireExpiredProposalsAndGetOrderIds(): array
    {
        return $this->transactional(
            fn(): array => $this->repository->expireDueProposalsAndGetOrderIds()
        );
    }

    public function getPendingProposalsForCourier(int $courierId): array
    {
        if ($courierId < 1) {
            throw new InvalidArgumentException('Courier identifiers must be positive integers.');
        }

        return $this->repository->getPendingProposalsForCourier($courierId);
    }

    public function getAvailableOrderIds(): array
    {
        return $this->repository->getAvailableOrderIds();
    }

    public function getDispatchState(int $orderId): array|false
    {
        if ($orderId < 1) {
            throw new InvalidArgumentException('Order identifiers must be positive integers.');
        }
        return $this->repository->getDispatchState($orderId);
    }

    // Recheck the locked order before starting its cooldown or opening general availability.
    public function markDispatchCycleExhausted(int $orderId, int $generation, int $cycle): bool
    {
        return $this->transactional(function () use ($orderId, $generation, $cycle): bool {
            $order = $this->repository->getOrderForUpdate($orderId);
            if (
                $order === false ||
                (int) $order['assignment_generation'] !== $generation ||
                (int) $order['dispatch_cycle'] !== $cycle ||
                (int) $order['dispatch_available_to_all'] === 1 ||
                $order['status'] !== 'pending' ||
                $order['route_id'] !== null
            ) {
                return false;
            }

            $this->repository->expireDueProposals($orderId);
            if (
                !$this->repository->isOrderEligibleForProposal($orderId) ||
                $this->repository->getPendingProposalForOrderForUpdate($orderId) !== false ||
                $this->repository->hasAcceptedProposalForOrderForUpdate($orderId)
            ) {
                return false;
            }

            if ($cycle === 1) {
                $this->repository->markDispatchCycleExhausted($orderId, $generation, $cycle);
                return true;
            }
            if ($cycle === 2) {
                return $this->repository->makeDispatchGenerallyAvailable($orderId, $generation);
            }
            throw new DomainException('The dispatch cycle is invalid.');
        });
    }

    // Start cycle two only while the first cycle remains eligible and has no pending proposal.
    public function startSecondDispatchCycle(int $orderId, int $generation): bool
    {
        return $this->transactional(function () use ($orderId, $generation): bool {
            $order = $this->repository->getOrderForUpdate($orderId);
            if (
                $order === false ||
                (int) $order['assignment_generation'] !== $generation ||
                (int) $order['dispatch_cycle'] !== 1 ||
                (int) $order['dispatch_available_to_all'] === 1 ||
                $order['status'] !== 'pending' ||
                $order['route_id'] !== null
            ) {
                return false;
            }

            $this->repository->expireDueProposals($orderId);
            if (
                !$this->repository->isOrderEligibleForProposal($orderId) ||
                $this->repository->getPendingProposalForOrderForUpdate($orderId) !== false ||
                $this->repository->hasAcceptedProposalForOrderForUpdate($orderId)
            ) {
                return false;
            }

            return $this->repository->startSecondDispatchCycle($orderId, $generation);
        });
    }

    public function isApprovedCourier(int $courierId): bool
    {
        return $this->repository->isApprovedCourier($courierId);
    }

    public function getGenerallyAvailableOrders(): array
    {
        return $this->repository->getGenerallyAvailableOrders();
    }

    // Lock and revalidate the order, payment, and courier before assigning a generally available order.
    public function acceptGenerallyAvailableOrder(int $orderId, int $courierId): array
    {
        $this->validateIdentifiers($orderId, $courierId);

        return $this->transactional(function () use ($orderId, $courierId): array {
            $order = $this->repository->getOrderForUpdate($orderId);
            if ($order === false) {
                throw new OutOfBoundsException('The order does not exist.');
            }
            if (
                (int) $order['dispatch_available_to_all'] !== 1 ||
                $order['status'] !== 'pending' ||
                $order['route_id'] !== null
            ) {
                throw new DomainException('This order is no longer generally available.');
            }
            if ((int) ($order['reassignment_excluded_courier_id'] ?? 0) === $courierId) {
                throw new DomainException('The Courier who released this order cannot accept its reassignment.');
            }

            $this->repository->expireDueProposals($orderId);
            if (
                !$this->repository->isOrderEligibleForProposal($orderId) ||
                $this->repository->getPendingProposalForOrderForUpdate($orderId) !== false ||
                $this->repository->hasAcceptedProposalForOrderForUpdate($orderId)
            ) {
                throw new DomainException('This order is no longer eligible for general acceptance.');
            }
            $paymentStates = $this->repository->getPaymentStatesForUpdate($orderId);
            if (!$paymentStates['confirmed'] || $paymentStates['pending']) {
                throw new DomainException('The order must have a confirmed payment and no pending payment.');
            }
            if (!$this->repository->lockApprovedCourier($courierId)) {
                throw new DomainException('An approved Courier account is required.');
            }

            return [
                'order_id' => $orderId,
                'assignment' => $this->assignAcceptedProposal($orderId, $courierId),
            ];
        });
    }

    public function getPendingProposalForOrder(int $orderId): array|false
    {
        return $this->repository->getPendingProposalForOrder($orderId);
    }

    public function hasAcceptedProposalForOrder(int $orderId): bool
    {
        return $this->repository->hasAcceptedProposalForOrder($orderId);
    }

    // Try the courier’s approved vehicles until route pooling can fit and assign the order.
    private function assignAcceptedProposal(int $orderId, int $courierId): array
    {
        $vehicles = $this->vehicleService->getApprovedVehicles($courierId, true);
        if ($vehicles === []) {
            throw new DomainException('The Courier no longer has an eligible approved vehicle.');
        }

        $lastCapacityError = null;
        foreach ($vehicles as $vehicle) {
            try {
                return $this->routePoolService->validateAndAssign(
                    [$orderId],
                    $courierId,
                    (int) $vehicle['vehicle_id']
                );
            } catch (OverflowException $exception) {
                $lastCapacityError = $exception;
            }
        }

        if ($lastCapacityError !== null) {
            throw $lastCapacityError;
        }
        throw new DomainException('The order could not be assigned to an eligible Courier route.');
    }

    private function validateIdentifiers(int $orderId, int $courierId): void
    {
        if ($orderId < 1 || $courierId < 1) {
            throw new InvalidArgumentException('Order and Courier identifiers must be positive integers.');
        }
    }

    // Commit only a transaction opened here, and roll it back if the operation throws.
    private function transactional(callable $operation): mixed
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $operation();
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
