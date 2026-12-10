-- Apply once after reassignment-migration.sql to an existing Movio database.
-- Do not run this against a database that has not been backed up.
ALTER TABLE orders
    ADD COLUMN dispatch_cycle TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER reassignment_excluded_courier_id,
    ADD COLUMN dispatch_cycle_exhausted_at DATETIME NULL AFTER dispatch_cycle,
    ADD COLUMN dispatch_available_to_all TINYINT(1) NOT NULL DEFAULT 0 AFTER dispatch_cycle_exhausted_at,
    ADD KEY idx_orders_dispatch_state (dispatch_available_to_all, status, route_id, order_id);

ALTER TABLE delivery_proposals
    ADD COLUMN dispatch_cycle TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER assignment_generation,
    ADD KEY idx_delivery_proposals_cycle_status
        (order_id, assignment_generation, dispatch_cycle, status);

CREATE OR REPLACE VIEW courier_available_orders AS
SELECT o.*
FROM orders AS o
WHERE o.route_id IS NULL
  AND o.status = 'pending'
  AND o.dispatch_available_to_all = 0
  AND EXISTS (
      SELECT 1
      FROM payments AS p
      WHERE p.order_id = o.order_id
        AND p.status = 'confirmed'
  )
  AND NOT EXISTS (
      SELECT 1
      FROM payments AS pending_payment
      WHERE pending_payment.order_id = o.order_id
        AND pending_payment.status = 'pending'
  )
  AND NOT EXISTS (
      SELECT 1
      FROM delivery_proposals AS proposal
      WHERE proposal.order_id = o.order_id
        AND proposal.assignment_generation = o.assignment_generation
        AND proposal.status = 'pending'
  );

CREATE OR REPLACE VIEW courier_general_available_orders AS
SELECT o.*
FROM orders AS o
WHERE o.route_id IS NULL
  AND o.status = 'pending'
  AND o.dispatch_available_to_all = 1
  AND EXISTS (
      SELECT 1
      FROM payments AS p
      WHERE p.order_id = o.order_id
        AND p.status = 'confirmed'
  )
  AND NOT EXISTS (
      SELECT 1
      FROM payments AS pending_payment
      WHERE pending_payment.order_id = o.order_id
        AND pending_payment.status = 'pending'
  )
  AND NOT EXISTS (
      SELECT 1
      FROM delivery_proposals AS proposal
      WHERE proposal.order_id = o.order_id
        AND proposal.assignment_generation = o.assignment_generation
        AND proposal.status = 'pending'
  );
