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
        if (
            $this->proposalService->getPendingProposalForOrder($orderId) !== false ||
            $this->proposalService->hasAcceptedProposalForOrder($orderId)
        ) {
            return null;
        }

        $candidate = $this->proximityService->findClosestCourier($orderId);
        if ($candidate === null) {
            return null;
        }

        try {
            $proposal = $this->proposalService->createProposal(
                $orderId,
                (int) $candidate['courier_id']
            );
        } catch (\DomainException $exception) {
            if (
                $this->proposalService->getPendingProposalForOrder($orderId) !== false ||
                $this->proposalService->hasAcceptedProposalForOrder($orderId)
            ) {
                return null;
            }
            throw $exception;
        }
        $proposal['distance_km'] = $candidate['distance_km'];
        return $proposal;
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

        return [
            'proposal' => $proposal,
            'next_proposal' => $nextProposal,
            'unassigned' => $proposal['status'] === 'rejected' && $nextProposal === null,
        ];
    }
}
