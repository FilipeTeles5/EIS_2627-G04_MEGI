<?php
declare(strict_types=1);

namespace Movio\BLL;

use InvalidArgumentException;
use Movio\DAL\DeliveryProposalRepository;

final class DeliveryProposalWorkflowService
{
    private DeliveryProposalService $proposalService;
    private CourierProximityService $proximityService;
    private DeliveryProposalRepository $repository;

    public function __construct(
        DeliveryProposalService $proposalService,
        CourierProximityService $proximityService,
        DeliveryProposalRepository $repository
    ) {
        $this->proposalService = $proposalService;
        $this->proximityService = $proximityService;
        $this->repository = $repository;
    }

    public function dispatchNextProposal(int $orderId): ?array
    {
        if ($orderId < 1) {
            throw new InvalidArgumentException('Order identifiers must be positive integers.');
        }
        $state = $this->proposalService->getDispatchState($orderId);
        if (
            $state === false ||
            $state['status'] !== 'pending' ||
            $state['route_id'] !== null ||
            (int) $state['dispatch_available_to_all'] === 1 ||
            $this->proposalService->getPendingProposalForOrder($orderId) !== false ||
            $this->proposalService->hasAcceptedProposalForOrder($orderId)
        ) {
            return null;
        }

        $candidate = $this->proximityService->findClosestCourier($orderId);
        if ($candidate !== null) {
            try {
                $proposal = $this->proposalService->createProposal(
                    $orderId,
                    (int) $candidate['courier_id']
                );
            } catch (\DomainException $exception) {
                $updatedState = $this->proposalService->getDispatchState($orderId);
                if (
                    $this->proposalService->getPendingProposalForOrder($orderId) !== false ||
                    $this->proposalService->hasAcceptedProposalForOrder($orderId) ||
                    $updatedState === false ||
                    (int) $updatedState['assignment_generation'] !== (int) $state['assignment_generation'] ||
                    (int) $updatedState['dispatch_cycle'] !== (int) $state['dispatch_cycle'] ||
                    (int) $updatedState['dispatch_available_to_all'] === 1
                ) {
                    return null;
                }
                throw $exception;
            }
            $proposal['distance_km'] = $candidate['distance_km'];
            return $proposal;
        }

        $eligibleCourier = $this->proximityService->findClosestCourier($orderId, true);
        if ($eligibleCourier === null) {
            return null;
        }

        $generation = (int) $state['assignment_generation'];
        $cycle = (int) $state['dispatch_cycle'];
        if ($cycle === 1) {
            if ($state['dispatch_cycle_exhausted_at'] === null) {
                $this->proposalService->markDispatchCycleExhausted($orderId, $generation, $cycle);
                return null;
            }
            if (!$this->proposalService->startSecondDispatchCycle($orderId, $generation)) {
                return null;
            }
            return $this->dispatchNextProposal($orderId);
        }
        if ($cycle === 2) {
            $this->proposalService->markDispatchCycleExhausted($orderId, $generation, $cycle);
        }
        return null;
    }

    public function processAvailableOrders(): array
    {
        $expiredOrderIds = $this->proposalService->expireExpiredProposalsAndGetOrderIds();
        $orderIds = array_values(array_unique(array_merge(
            $this->repository->getAvailableOrderIds(),
            $expiredOrderIds
        )));
        sort($orderIds, SORT_NUMERIC);

        $created = [];
        $unassigned = [];
        foreach ($orderIds as $orderId) {
            if (
                $this->proposalService->getPendingProposalForOrder((int) $orderId) !== false ||
                $this->proposalService->hasAcceptedProposalForOrder((int) $orderId)
            ) {
                continue;
            }
            $proposal = $this->dispatchNextProposal((int) $orderId);
            if ($proposal === null) {
                $unassigned[] = (int) $orderId;
                continue;
            }
            $created[] = $proposal;
        }

        return [
            'created_proposals' => $created,
            'unassigned_order_ids' => $unassigned,
        ];
    }

    public function processExpiredProposals(): array
    {
        $expiredOrderIds = $this->proposalService->expireExpiredProposalsAndGetOrderIds();
        $nextProposals = [];
        $unassignedOrderIds = [];
        foreach ($expiredOrderIds as $orderId) {
            $proposal = $this->dispatchNextProposal($orderId);
            if ($proposal === null) {
                $unassignedOrderIds[] = $orderId;
                continue;
            }
            $nextProposals[] = $proposal;
        }

        return [
            'expired_order_ids' => $expiredOrderIds,
            'created_proposals' => $nextProposals,
            'unassigned_order_ids' => $unassignedOrderIds,
        ];
    }

    public function getPendingProposalsForCourier(int $courierId): array
    {
        $this->processExpiredProposals();
        return $this->proposalService->getPendingProposalsForCourier($courierId);
    }

    public function getGenerallyAvailableOrdersForCourier(int $courierId): array
    {
        if ($courierId < 1) {
            throw new InvalidArgumentException('Courier identifiers must be positive integers.');
        }
        if (!$this->proposalService->isApprovedCourier($courierId)) {
            return [];
        }

        $availableOrders = [];
        foreach ($this->proposalService->getGenerallyAvailableOrders() as $order) {
            if (
                ($order['reassignment_excluded_courier_id'] ?? null) !== null &&
                (int) $order['reassignment_excluded_courier_id'] === $courierId
            ) {
                continue;
            }
            if ($this->proximityService->canCourierAcceptOrder($courierId, $order)) {
                unset($order['reassignment_excluded_courier_id'], $order['created_at']);
                $availableOrders[] = $order;
            }
        }
        return $availableOrders;
    }

    public function acceptGenerallyAvailableOrder(int $orderId, int $courierId): array
    {
        return $this->proposalService->acceptGenerallyAvailableOrder($orderId, $courierId);
    }

    public function respondToProposal(int $proposalId, int $courierId, string $decision): array
    {
        $proposal = $this->proposalService->respondToProposal(
            $proposalId,
            $courierId,
            $decision
        );
        if ($proposal['status'] === 'expired') {
            $this->dispatchNextProposal((int) $proposal['order_id']);
            throw new \DomainException('The proposal response window has expired.');
        }
        $nextProposal = null;
        if ($proposal['status'] === 'rejected') {
            $nextProposal = $this->dispatchNextProposal((int) $proposal['order_id']);
        }
        $dispatchState = $this->proposalService->getDispatchState((int) $proposal['order_id']);

        return [
            'proposal' => $proposal,
            'next_proposal' => $nextProposal,
            'unassigned' => $proposal['status'] === 'rejected' && $nextProposal === null,
            'available_to_all' => $dispatchState !== false &&
                (int) $dispatchState['dispatch_available_to_all'] === 1,
        ];
    }
}
