<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

final class DeliveryProposalRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getOrderForUpdate(int $orderId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT order_id, status, route_id
             FROM orders
             WHERE order_id = :order_id
             FOR UPDATE'
        );
        $statement->execute(['order_id' => $orderId]);
        return $statement->fetch();
    }

    public function isOrderEligibleForProposal(int $orderId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT order_row.order_id
             FROM orders AS order_row
             WHERE order_row.order_id = :order_id
               AND order_row.route_id IS NULL
               AND order_row.status = :pending_status
               AND EXISTS (
                   SELECT 1
                   FROM payments
                   WHERE payments.order_id = order_row.order_id
                     AND payments.status = :confirmed_status
               )'
        );
        $statement->execute([
            'order_id' => $orderId,
            'pending_status' => 'pending',
            'confirmed_status' => 'confirmed',
        ]);
        return $statement->fetchColumn() !== false;
    }

    public function lockApprovedCourier(int $courierId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT user_id
             FROM users
             WHERE user_id = :courier_id
               AND role = :role
               AND approved_status = :approved_status
             FOR UPDATE'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'role' => 'courier',
            'approved_status' => 'approved',
        ]);
        return $statement->fetchColumn() !== false;
    }

    public function expireDueProposals(?int $orderId = null): int
    {
        $sql = "UPDATE delivery_proposals
                SET status = :expired_status
                WHERE status = :pending_status
                  AND expires_at <= CURRENT_TIMESTAMP";
        $parameters = [
            'expired_status' => 'expired',
            'pending_status' => 'pending',
        ];
        if ($orderId !== null) {
            $sql .= ' AND order_id = :order_id';
            $parameters['order_id'] = $orderId;
        }

        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement->rowCount();
    }

    public function findProposal(int $proposalId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal_id, order_id, courier_id, created_at, expires_at, status
             FROM delivery_proposals
             WHERE proposal_id = :proposal_id'
        );
        $statement->execute(['proposal_id' => $proposalId]);
        return $statement->fetch();
    }

    public function getProposalForUpdate(int $proposalId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal_id, order_id, courier_id, created_at, expires_at, status
             FROM delivery_proposals
             WHERE proposal_id = :proposal_id
             FOR UPDATE'
        );
        $statement->execute(['proposal_id' => $proposalId]);
        return $statement->fetch();
    }

    public function getPendingProposalForOrderForUpdate(int $orderId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal_id
             FROM delivery_proposals
             WHERE order_id = :order_id
               AND status = :status
             LIMIT 1
             FOR UPDATE'
        );
        $statement->execute([
            'order_id' => $orderId,
            'status' => 'pending',
        ]);
        return $statement->fetch();
    }

    public function hasAcceptedProposalForOrderForUpdate(int $orderId, ?int $exceptProposalId = null): bool
    {
        $sql = 'SELECT proposal_id
                FROM delivery_proposals
                WHERE order_id = :order_id
                  AND status = :status';
        $parameters = [
            'order_id' => $orderId,
            'status' => 'accepted',
        ];
        if ($exceptProposalId !== null) {
            $sql .= ' AND proposal_id <> :proposal_id';
            $parameters['proposal_id'] = $exceptProposalId;
        }
        $sql .= ' LIMIT 1 FOR UPDATE';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchColumn() !== false;
    }

    public function createPendingProposal(int $orderId, int $courierId): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO delivery_proposals (order_id, courier_id, status)
             VALUES (:order_id, :courier_id, :status)'
        );
        $statement->execute([
            'order_id' => $orderId,
            'courier_id' => $courierId,
            'status' => 'pending',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function updatePendingProposalStatus(int $proposalId, string $status): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE delivery_proposals
             SET status = :status
             WHERE proposal_id = :proposal_id
               AND status = :pending_status
               AND expires_at > CURRENT_TIMESTAMP'
        );
        $statement->execute([
            'status' => $status,
            'proposal_id' => $proposalId,
            'pending_status' => 'pending',
        ]);
        return $statement->rowCount() === 1;
    }

    public function getProposalsForOrder(int $orderId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal.proposal_id, proposal.order_id, proposal.courier_id,
                    courier.name AS courier_name, proposal.created_at,
                    proposal.expires_at, proposal.status
             FROM delivery_proposals AS proposal
             INNER JOIN users AS courier ON courier.user_id = proposal.courier_id
             WHERE proposal.order_id = :order_id
             ORDER BY proposal.created_at, proposal.proposal_id'
        );
        $statement->execute(['order_id' => $orderId]);
        return $statement->fetchAll();
    }

    public function getCourierIdsAlreadyProposed(int $orderId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT DISTINCT courier_id
             FROM delivery_proposals
             WHERE order_id = :order_id
             ORDER BY courier_id'
        );
        $statement->execute(['order_id' => $orderId]);
        return array_map(
            static fn(array $row): int => (int) $row['courier_id'],
            $statement->fetchAll()
        );
    }
}
