<?php
declare(strict_types=1);

namespace Movio\DAL;

use PDO;

// WP4 data access: re-weighting and Return to Origin (RTO) incidents.
final class RtoRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // Lock an order only if it belongs to a route of this approved Courier.
    // FOR UPDATE keeps other requests from changing the order until the transaction ends.
    public function lockCourierOrder(int $orderId, int $courierId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT assigned.order_id, assigned.route_id, assigned.status, assigned.total_price,
                    assigned.actual_weight_kg, assigned.weighed_at,
                    assigned.origin_lat, assigned.origin_long,
                    assigned.dest_lat, assigned.dest_long,
                    vehicle_type.max_weight_kg,
                    route.status AS route_status
             FROM orders AS assigned
             INNER JOIN routes AS route ON route.route_id = assigned.route_id
             INNER JOIN vehicles AS vehicle ON vehicle.vehicle_id = route.vehicle_id
             INNER JOIN vehicle_types AS vehicle_type ON vehicle_type.type_id = vehicle.type_id
             INNER JOIN users AS courier ON courier.user_id = route.courier_id
             WHERE assigned.order_id = :order_id
               AND route.courier_id = :courier_id
               AND courier.approved_status = :approved_status
             FOR UPDATE'
        );
        $statement->execute([
            'order_id' => $orderId,
            'courier_id' => $courierId,
            'approved_status' => 'approved',
        ]);
        return $statement->fetch();
    }

    // Total declared weight and volume of the order's products (what the Client typed in).
    public function getDeclaredLoad(int $orderId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(SUM(weight_kg), 0) AS weight_kg,
                    COALESCE(SUM(volume_m3), 0) AS volume_m3
             FROM products
             WHERE order_id = :order_id'
        );
        $statement->execute(['order_id' => $orderId]);
        $row = $statement->fetch();
        return [
            'weight_kg' => (float) ($row['weight_kg'] ?? 0),
            'volume_m3' => (float) ($row['volume_m3'] ?? 0),
        ];
    }

    public function saveActualWeight(int $orderId, float $actualWeightKg): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE orders
             SET actual_weight_kg = :actual_weight_kg, weighed_at = CURRENT_TIMESTAMP
             WHERE order_id = :order_id'
        );
        $statement->execute([
            'actual_weight_kg' => $actualWeightKg,
            'order_id' => $orderId,
        ]);
    }

    public function getRouteCapacityForUpdate(int $routeId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT assigned.order_id, assigned.actual_weight_kg,
                    product.weight_kg, product.volume_m3
             FROM orders AS assigned
             INNER JOIN products AS product ON product.order_id = assigned.order_id
             WHERE assigned.route_id = :route_id
               AND assigned.status NOT IN (:completed_status, :returned_status)
               -- An order already flagged for reassignment will leave this route,
               -- so it no longer counts towards the vehicle capacity.
               AND assigned.reassignment_required = 0
             ORDER BY assigned.order_id, product.product_id
             FOR UPDATE'
        );
        $statement->execute([
            'route_id' => $routeId,
            'completed_status' => 'completed',
            'returned_status' => 'returned',
        ]);
        $orders = [];
        foreach ($statement->fetchAll() as $row) {
            $orderId = (int) $row['order_id'];
            if (!isset($orders[$orderId])) {
                $orders[$orderId] = [
                    'actual_weight_kg' => $row['actual_weight_kg'],
                    'declared_weight_kg' => 0.0,
                    'volume_m3' => 0.0,
                ];
            }
            $orders[$orderId]['declared_weight_kg'] += (float) $row['weight_kg'];
            $orders[$orderId]['volume_m3'] += (float) $row['volume_m3'];
        }

        $weight = 0.0;
        $volume = 0.0;
        foreach ($orders as $order) {
            $weight += $order['actual_weight_kg'] === null
                ? $order['declared_weight_kg']
                : (float) $order['actual_weight_kg'];
            $volume += $order['volume_m3'];
        }
        return ['weight_kg' => $weight, 'volume_m3' => $volume];
    }

    public function markReassignmentRequired(int $orderId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE orders
             SET reassignment_required = 1
             WHERE order_id = :order_id
               AND reassignment_required = 0'
        );
        $statement->execute(['order_id' => $orderId]);
        return $statement->rowCount() === 1;
    }

    public function createIncident(array $incident): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO rto_incidents
                (order_id, courier_id, declared_weight_kg, actual_weight_kg, paid_price,
                 recalculated_price, distance_km, distance_fee, extra_amount, previous_order_status)
             VALUES
                (:order_id, :courier_id, :declared_weight_kg, :actual_weight_kg, :paid_price,
                 :recalculated_price, :distance_km, :distance_fee, :extra_amount, :previous_order_status)'
        );
        $statement->execute([
            'order_id' => $incident['order_id'],
            'courier_id' => $incident['courier_id'],
            'declared_weight_kg' => $incident['declared_weight_kg'],
            'actual_weight_kg' => $incident['actual_weight_kg'],
            'paid_price' => $incident['paid_price'],
            'recalculated_price' => $incident['recalculated_price'],
            'distance_km' => $incident['distance_km'],
            'distance_fee' => $incident['distance_fee'],
            'extra_amount' => $incident['extra_amount'],
            'previous_order_status' => $incident['previous_order_status'],
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    // Change the status only if it is still the expected one (protects against double clicks).
    public function setOrderStatus(int $orderId, string $from, string $to): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE orders
             SET status = :new_status
             WHERE order_id = :order_id
               AND status = :old_status'
        );
        $statement->execute([
            'new_status' => $to,
            'order_id' => $orderId,
            'old_status' => $from,
        ]);
        return $statement->rowCount() === 1;
    }

    // Keep the order history in the existing order_status_log table.
    public function logStatus(int $orderId, int $userId, string $statusName): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO order_status_log (order_id, changed_by_user_id, status_name)
             VALUES (:order_id, :user_id, :status_name)'
        );
        $statement->execute([
            'order_id' => $orderId,
            'user_id' => $userId,
            'status_name' => $statusName,
        ]);
    }

    // Open incidents of one Client, with the latest extra-payment attempt for each one.
    public function getOpenIncidentsForClient(int $clientId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT incident.incident_id, incident.order_id, incident.declared_weight_kg,
                    incident.actual_weight_kg, incident.paid_price, incident.recalculated_price,
                    incident.distance_km, incident.distance_fee, incident.extra_amount,
                    incident.resolution, incident.created_at,
                    held.reassignment_required,
                    payment.payment_id, payment.status AS payment_status
             FROM rto_incidents AS incident
             INNER JOIN orders AS held ON held.order_id = incident.order_id
             LEFT JOIN payments AS payment ON payment.payment_id = (
                 SELECT latest.payment_id
                 FROM payments AS latest
                 WHERE latest.rto_incident_id = incident.incident_id
                 ORDER BY latest.payment_id DESC
                 LIMIT 1
             )
             WHERE held.client_id = :client_id
               AND incident.status = :awaiting_status
             ORDER BY incident.created_at DESC, incident.incident_id DESC'
        );
        $statement->execute([
            'client_id' => $clientId,
            'awaiting_status' => 'awaiting_payment',
        ]);
        return $statement->fetchAll();
    }

    // Lock an incident only if its order belongs to this Client.
    public function lockClientIncident(int $incidentId, int $clientId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT incident.incident_id, incident.order_id, incident.status,
                    incident.extra_amount, held.status AS order_status
             FROM rto_incidents AS incident
             INNER JOIN orders AS held ON held.order_id = incident.order_id
             WHERE incident.incident_id = :incident_id
               AND held.client_id = :client_id
             FOR UPDATE'
        );
        $statement->execute([
            'incident_id' => $incidentId,
            'client_id' => $clientId,
        ]);
        return $statement->fetch();
    }

    // Lock an incident with its order, used when a confirmed payment resolves it.
    public function lockIncident(int $incidentId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT incident.incident_id, incident.order_id, incident.status,
                    incident.resolution, incident.previous_order_status,
                    held.status AS order_status,
                    held.reassignment_required
             FROM rto_incidents AS incident
             INNER JOIN orders AS held ON held.order_id = incident.order_id
             WHERE incident.incident_id = :incident_id
             FOR UPDATE'
        );
        $statement->execute(['incident_id' => $incidentId]);
        return $statement->fetch();
    }

    public function hasConfirmedIncidentPayment(int $incidentId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT payment_id
             FROM payments
             WHERE rto_incident_id = :incident_id
               AND status = :status
             LIMIT 1'
        );
        $statement->execute([
            'incident_id' => $incidentId,
            'status' => 'confirmed',
        ]);
        return $statement->fetchColumn() !== false;
    }

    public function getPendingIncidentPaymentForUpdate(int $incidentId): array|false
    {
        $statement = $this->pdo->prepare(
            'SELECT payment_id, checkout_url, created_at
             FROM payments
             WHERE rto_incident_id = :incident_id
               AND status = :status
             ORDER BY payment_id DESC
             LIMIT 1
             FOR UPDATE'
        );
        $statement->execute([
            'incident_id' => $incidentId,
            'status' => 'pending',
        ]);
        return $statement->fetch();
    }

    // Mark a pending attempt without checkout URL as failed when it is older than 5 minutes.
    public function expireStalePayment(int $paymentId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE payments
             SET status = :failed_status, completed_at = CURRENT_TIMESTAMP
             WHERE payment_id = :payment_id
               AND status = :pending_status
               AND created_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 5 MINUTE)'
        );
        $statement->execute([
            'failed_status' => 'failed',
            'payment_id' => $paymentId,
            'pending_status' => 'pending',
        ]);
        return $statement->rowCount() === 1;
    }

    public function setIncidentResolution(int $incidentId, string $resolution): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE rto_incidents
             SET resolution = :resolution
             WHERE incident_id = :incident_id
               AND status = :awaiting_status'
        );
        $statement->execute([
            'resolution' => $resolution,
            'incident_id' => $incidentId,
            'awaiting_status' => 'awaiting_payment',
        ]);
    }

    public function insertIncidentPayment(int $orderId, int $incidentId, float $amount): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO payments (order_id, rto_incident_id, amount, currency, status)
             VALUES (:order_id, :incident_id, :amount, :currency, :status)'
        );
        $statement->execute([
            'order_id' => $orderId,
            'incident_id' => $incidentId,
            'amount' => $amount,
            'currency' => 'EUR',
            'status' => 'pending',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function savePaymentCheckout(int $paymentId, string $reference, string $checkoutUrl): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE payments
             SET gateway_reference = :gateway_reference, checkout_url = :checkout_url
             WHERE payment_id = :payment_id
               AND status = :status'
        );
        $statement->execute([
            'gateway_reference' => $reference,
            'checkout_url' => $checkoutUrl,
            'payment_id' => $paymentId,
            'status' => 'pending',
        ]);
        return $statement->rowCount() === 1;
    }

    public function failPayment(int $paymentId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE payments
             SET status = :failed_status, completed_at = CURRENT_TIMESTAMP
             WHERE payment_id = :payment_id
               AND status = :pending_status'
        );
        $statement->execute([
            'failed_status' => 'failed',
            'payment_id' => $paymentId,
            'pending_status' => 'pending',
        ]);
    }

    public function markIncidentResolved(int $incidentId, string $resolution): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE rto_incidents
             SET status = :resolved_status, resolution = :resolution, resolved_at = CURRENT_TIMESTAMP
             WHERE incident_id = :incident_id
               AND status = :awaiting_status'
        );
        $statement->execute([
            'resolved_status' => 'resolved',
            'resolution' => $resolution,
            'incident_id' => $incidentId,
            'awaiting_status' => 'awaiting_payment',
        ]);
        return $statement->rowCount() === 1;
    }

    // Orders on this Courier's active route that can be weighed or are on RTO hold.
    public function getWeighableOrders(int $courierId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT assigned.order_id, assigned.status, assigned.actual_weight_kg, assigned.weighed_at,
                    assigned.reassignment_required, assigned.origin_lat, assigned.origin_long,
                    COALESCE(SUM(product.weight_kg), 0) AS declared_weight_kg,
                    incident.extra_amount,
                    CASE WHEN assigned.reassignment_required = 1
                              AND NOT EXISTS (
                                  SELECT 1
                                  FROM rto_incidents AS reassignment_incident
                                  WHERE reassignment_incident.order_id = assigned.order_id
                                    AND (
                                        reassignment_incident.status <> :resolved_status
                                        OR NOT EXISTS (
                                            SELECT 1
                                            FROM payments AS confirmed_extra_payment
                                            WHERE confirmed_extra_payment.rto_incident_id =
                                                  reassignment_incident.incident_id
                                              AND confirmed_extra_payment.status = :confirmed_status
                                        )
                                    )
                              )
                         THEN 1 ELSE 0 END AS reassignment_ready
             FROM orders AS assigned
             INNER JOIN routes AS route ON route.route_id = assigned.route_id
             LEFT JOIN products AS product ON product.order_id = assigned.order_id
             LEFT JOIN rto_incidents AS incident
                    ON incident.order_id = assigned.order_id
                   AND incident.status = :awaiting_status
             WHERE route.courier_id = :courier_id
               AND route.status = :route_status
               AND assigned.status IN (:status_initiated, :status_in_progress, :status_hold)
             GROUP BY assigned.order_id, assigned.status, assigned.actual_weight_kg,
                      assigned.weighed_at, assigned.reassignment_required,
                      assigned.origin_lat, assigned.origin_long, incident.extra_amount
             ORDER BY assigned.order_id'
        );
        $statement->execute([
            'awaiting_status' => 'awaiting_payment',
            'resolved_status' => 'resolved',
            'confirmed_status' => 'confirmed',
            'courier_id' => $courierId,
            'route_status' => 'active',
            'status_initiated' => 'initiated',
            'status_in_progress' => 'in_progress',
            'status_hold' => 'rto_hold',
        ]);
        return $statement->fetchAll();
    }
}
