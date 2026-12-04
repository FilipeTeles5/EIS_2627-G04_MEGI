<?php
declare(strict_types=1);

namespace Movio\BLL;

use DomainException;
use InvalidArgumentException;
use Movio\DAL\DeliveryProposalRepository;
use OutOfBoundsException;
use PDO;
use Throwable;

final class DeliveryProposalService
{
    private PDO $pdo;
    private DeliveryProposalRepository $repository;

    public function __construct(PDO $pdo, DeliveryProposalRepository $repository)
    {
        $this->pdo = $pdo;
        $this->repository = $repository;
    }

    public function createProposal(int $orderId, int $courierId): array
    {
        $this->validateIdentifiers($orderId, $courierId);

        return $this->transactional(function () use ($orderId, $courierId): array {
            if ($this->repository->getOrderForUpdate($orderId) === false) {
                throw new OutOfBoundsException('The order does not exist.');
            }
            if (!$this->repository->isOrderEligibleForProposal($orderId)) {
                throw new DomainException('Only paid, pending and unassigned orders can receive a proposal.');
            }
            if (!$this->repository->lockApprovedCourier($courierId)) {
                throw new DomainException('An approved Courier account is required.');
            }

            $this->repository->expireDueProposals($orderId);
            if ($this->repository->hasAcceptedProposalForOrderForUpdate($orderId)) {
                throw new DomainException('This order already has an accepted proposal.');
            }
            if ($this->repository->getPendingProposalForOrderForUpdate($orderId) !== false) {
                throw new DomainException('This order already has a pending proposal.');
            }

            $proposalId = $this->repository->createPendingProposal($orderId, $courierId);
            $proposal = $this->repository->findProposal($proposalId);
            if ($proposal === false) {
                throw new DomainException('The delivery proposal could not be loaded after creation.');
            }
            return $proposal;
        });
    }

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
            if ($this->repository->getOrderForUpdate($orderId) === false) {
                throw new OutOfBoundsException('The order for this proposal does not exist.');
            }
            if (!$this->repository->lockApprovedCourier($courierId)) {
                throw new DomainException('An approved Courier account is required to answer a proposal.');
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
            if (!$this->repository->updatePendingProposalStatus($proposalId, $decision)) {
                throw new DomainException('The proposal changed before the response could be saved.');
            }

            $updatedProposal = $this->repository->findProposal($proposalId);
            if ($updatedProposal === false) {
                throw new DomainException('The delivery proposal could not be loaded after its response.');
            }
            return $updatedProposal;
        });

        if ($updatedProposal['status'] === 'expired') {
            throw new DomainException('The proposal response window has expired.');
        }
        return $updatedProposal;
    }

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

    public function expireExpiredProposals(): int
    {
        return $this->transactional(
            fn(): int => $this->repository->expireDueProposals()
        );
    }

    private function validateIdentifiers(int $orderId, int $courierId): void
    {
        if ($orderId < 1 || $courierId < 1) {
            throw new InvalidArgumentException('Order and Courier identifiers must be positive integers.');
        }
    }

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
