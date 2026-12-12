<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;
use PDOException;

// Updates the status of pending payment attempts.
final class PaymentRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Update a payment attempt only if it remains pending.
    public function updatePendingPaymentStatus(
        int $paymentId,
        string $status,
        ?string $completedAt
    ): array {
        $update = $this->pdo->prepare(
            'UPDATE payments
             SET status = :status, completed_at = :completed_at
             WHERE payment_id = :payment_id AND status = :pending_status'
        );
        $update->execute([
            'status' => $status,
            'completed_at' => $completedAt,
            'payment_id' => $paymentId,
            'pending_status' => 'pending',
        ]);
        $transitioned = $update->rowCount() === 1;

        $read = $this->pdo->prepare(
            'SELECT status FROM payments WHERE payment_id = :payment_id'
        );
        $read->execute(['payment_id' => $paymentId]);
        $persistedStatus = $read->fetchColumn();
        if (!is_string($persistedStatus)) {
            throw new PDOException('The payment status could not be reloaded after verification.');
        }

        return [
            'status' => $persistedStatus,
            'transitioned' => $transitioned,
        ];
    }
}
