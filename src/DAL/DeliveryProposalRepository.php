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
            'SELECT order_id, status, route_id, assignment_generation,
                    reassignment_excluded_courier_id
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
               )
               AND NOT EXISTS (
                   SELECT 1
                   FROM payments AS pending_payment
                   WHERE pending_payment.order_id = order_row.order_id
                     AND pending_payment.status = :pending_payment_status
               )'
        );
        $statement->execute([
            'order_id' => $orderId,
            'pending_status' => 'pending',
            'confirmed_status' => 'confirmed',
            'pending_payment_status' => 'pending',
        ]);
        return $statement->fetchColumn() !== false;
    }

    public function getPaymentStatesForUpdate(int $orderId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT status
             FROM payments
             WHERE order_id = :order_id
             ORDER BY payment_id
             FOR UPDATE'
        );
        $statement->execute(['order_id' => $orderId]);
        $states = ['confirmed' => false, 'pending' => false];
        foreach ($statement->fetchAll() as $payment) {
            if ($payment['status'] === 'confirmed') {
                $states['confirmed'] = true;
            } elseif ($payment['status'] === 'pending') {
                $states['pending'] = true;
            }
        }
        return $states;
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

    public function expireDueProposalsAndGetOrderIds(): array
    {
        $statement = $this->pdo->query(
            'SELECT proposal_id, order_id
             FROM delivery_proposals
             WHERE status = \'pending\'
               AND expires_at <= CURRENT_TIMESTAMP
             ORDER BY proposal_id
             FOR UPDATE'
        );
        $dueProposals = $statement->fetchAll();
        if ($dueProposals === []) {
            return [];
        }

        $update = $this->pdo->prepare(
            'UPDATE delivery_proposals
             SET status = :expired_status
             WHERE proposal_id = :proposal_id
               AND status = :pending_status
               AND expires_at <= CURRENT_TIMESTAMP'
        );
        $expiredOrderIds = [];
        foreach ($dueProposals as $proposal) {
            $update->execute([
                'expired_status' => 'expired',
                'proposal_id' => (int) $proposal['proposal_id'],
                'pending_status' => 'pending',
            ]);
            if ($update->rowCount() === 1) {
                $expiredOrderIds[] = (int) $proposal['order_id'];
            }
        }
        return array_values(array_unique($expiredOrderIds));
    }

    public function findProposal(int $proposalId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal_id, order_id, courier_id, assignment_generation, created_at, expires_at, status
             FROM delivery_proposals
             WHERE proposal_id = :proposal_id'
        );
        $statement->execute(['proposal_id' => $proposalId]);
        return $statement->fetch();
    }

    public function getProposalForUpdate(int $proposalId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal_id, order_id, courier_id, assignment_generation, created_at, expires_at, status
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
            'SELECT proposal.proposal_id
             FROM delivery_proposals AS proposal
             INNER JOIN orders AS current_order ON current_order.order_id = proposal.order_id
             WHERE proposal.order_id = :order_id
               AND proposal.assignment_generation = current_order.assignment_generation
               AND proposal.status = :status
             LIMIT 1
             FOR UPDATE'
        );
        $statement->execute([
            'order_id' => $orderId,
            'status' => 'pending',
        ]);
        return $statement->fetch();
    }

    public function getPendingProposalForOrder(int $orderId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal.proposal_id, proposal.order_id, proposal.courier_id,
                    proposal.created_at, proposal.expires_at, proposal.status
             FROM delivery_proposals AS proposal
             INNER JOIN orders AS current_order ON current_order.order_id = proposal.order_id
             WHERE proposal.order_id = :order_id
               AND proposal.assignment_generation = current_order.assignment_generation
               AND proposal.status = :status
             LIMIT 1'
        );
        $statement->execute([
            'order_id' => $orderId,
            'status' => 'pending',
        ]);
        return $statement->fetch();
    }

    public function hasAcceptedProposalForOrderForUpdate(int $orderId, ?int $exceptProposalId = null): bool
    {
        $sql = 'SELECT proposal.proposal_id
                FROM delivery_proposals AS proposal
                INNER JOIN orders AS current_order ON current_order.order_id = proposal.order_id
                WHERE proposal.order_id = :order_id
                  AND proposal.assignment_generation = current_order.assignment_generation
                  AND proposal.status = :status';
        $parameters = [
            'order_id' => $orderId,
            'status' => 'accepted',
        ];
        if ($exceptProposalId !== null) {
            $sql .= ' AND proposal.proposal_id <> :proposal_id';
            $parameters['proposal_id'] = $exceptProposalId;
        }
        $sql .= ' LIMIT 1 FOR UPDATE';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchColumn() !== false;
    }

    public function hasAcceptedProposalForOrder(int $orderId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal.proposal_id
             FROM delivery_proposals AS proposal
             INNER JOIN orders AS current_order ON current_order.order_id = proposal.order_id
             WHERE proposal.order_id = :order_id
               AND proposal.assignment_generation = current_order.assignment_generation
               AND proposal.status = :status
             LIMIT 1'
        );
        $statement->execute([
            'order_id' => $orderId,
            'status' => 'accepted',
        ]);
        return $statement->fetchColumn() !== false;
    }

    public function hasProposalForCourierForUpdate(int $orderId, int $courierId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal.proposal_id
             FROM delivery_proposals AS proposal
             INNER JOIN orders AS current_order ON current_order.order_id = proposal.order_id
             WHERE proposal.order_id = :order_id
               AND proposal.assignment_generation = current_order.assignment_generation
               AND proposal.courier_id = :courier_id
             LIMIT 1
             FOR UPDATE'
        );
        $statement->execute([
            'order_id' => $orderId,
            'courier_id' => $courierId,
        ]);
        return $statement->fetchColumn() !== false;
    }

    public function createPendingProposal(int $orderId, int $courierId): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO delivery_proposals (order_id, courier_id, assignment_generation, status)
             SELECT order_row.order_id, :courier_id, order_row.assignment_generation, :status
             FROM orders AS order_row
             WHERE order_row.order_id = :order_id'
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
                    proposal.assignment_generation,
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
            'SELECT DISTINCT proposal.courier_id
             FROM delivery_proposals AS proposal
             INNER JOIN orders AS current_order ON current_order.order_id = proposal.order_id
             WHERE proposal.order_id = :order_id
               AND proposal.assignment_generation = current_order.assignment_generation
             ORDER BY proposal.courier_id'
        );
        $statement->execute(['order_id' => $orderId]);
        return array_map(
            static fn(array $row): int => (int) $row['courier_id'],
            $statement->fetchAll()
        );
    }

    public function getAvailableOrderIds(): array
    {
        $statement = $this->pdo->query(
            'SELECT order_id
             FROM courier_available_orders
             ORDER BY order_id'
        );
        return array_map(
            'intval',
            $statement->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    public function getPendingProposalsForCourier(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT proposal.proposal_id, proposal.order_id, proposal.created_at,
                    proposal.expires_at, UNIX_TIMESTAMP(proposal.expires_at) AS expires_at_epoch,
                    proposal.status,
                    order_row.origin_lat, order_row.origin_long,
                    order_row.dest_lat, order_row.dest_long,
                    order_row.total_price,
                    GROUP_CONCAT(NULLIF(product.description, \'\')
                                 ORDER BY product.product_id SEPARATOR \', \') AS product_descriptions,
                    COALESCE(order_row.actual_weight_kg, SUM(product.weight_kg), 0) AS weight_kg,
                    COALESCE(SUM(product.volume_m3), 0) AS volume_m3
             FROM delivery_proposals AS proposal
             INNER JOIN orders AS order_row ON order_row.order_id = proposal.order_id
             LEFT JOIN products AS product ON product.order_id = proposal.order_id
             WHERE proposal.courier_id = :courier_id
               AND proposal.status = :status
               AND proposal.expires_at > CURRENT_TIMESTAMP
               AND proposal.assignment_generation = order_row.assignment_generation
             GROUP BY proposal.proposal_id, proposal.order_id, proposal.created_at,
                      proposal.expires_at, proposal.status, order_row.origin_lat,
                      order_row.origin_long, order_row.dest_lat, order_row.dest_long,
                      order_row.total_price, order_row.actual_weight_kg
             ORDER BY proposal.created_at, proposal.proposal_id'
        );
        $statement->execute([
            'courier_id' => $courierId,
            'status' => 'pending',
        ]);
        return $statement->fetchAll();
    }
}
