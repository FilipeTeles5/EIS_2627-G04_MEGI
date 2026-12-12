<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// Queries client-owned order details, products, and status history.
final class OrderTrackingRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Load tracking and proof metadata only for the specified client-owned order.
    public function findOrderForClient(int $clientId, int $orderId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT order_record.order_id, order_record.status, order_record.route_id,
                    order_record.attempt, order_record.origin_lat, order_record.origin_long,
                    order_record.dest_lat, order_record.dest_long,
                    proof.proof_type, proof.submitted_at,
                    CASE
                        WHEN proof.epod_id IS NOT NULL AND proof.file_path <> \'\' THEN 1
                        ELSE 0
                    END AS proof_available
             FROM orders AS order_record
             LEFT JOIN epods AS proof ON proof.order_id = order_record.order_id
             WHERE order_record.order_id = :order_id
               AND order_record.client_id = :client_id'
        );
        $statement->execute([
            'order_id' => $orderId,
            'client_id' => $clientId,
        ]);
        return $statement->fetch();
    }

    // Return products only when the order belongs to the requesting client.
    public function getProductsForClientOrder(int $clientId, int $orderId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT product.description, product.category, product.weight_kg, product.volume_m3
             FROM products AS product
             INNER JOIN orders AS order_record ON order_record.order_id = product.order_id
             WHERE product.order_id = :order_id
               AND order_record.client_id = :client_id
             ORDER BY product.product_id'
        );
        $statement->execute([
            'order_id' => $orderId,
            'client_id' => $clientId,
        ]);
        return $statement->fetchAll();
    }

    // Return logged status changes only for the requesting client’s order.
    public function getStatusHistoryForClientOrder(int $clientId, int $orderId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT status_log.status_name, status_log.changed_at
             FROM order_status_log AS status_log
             INNER JOIN orders AS order_record ON order_record.order_id = status_log.order_id
             WHERE status_log.order_id = :order_id
               AND order_record.client_id = :client_id
             ORDER BY status_log.changed_at, status_log.log_id'
        );
        $statement->execute([
            'order_id' => $orderId,
            'client_id' => $clientId,
        ]);
        return $statement->fetchAll();
    }
}
