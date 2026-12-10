-- Apply once to an existing Movio database to enable capacity-based reassignment.
-- Do not run this against a database that has not been backed up.
ALTER TABLE orders
    ADD COLUMN reassignment_required TINYINT(1) NOT NULL DEFAULT 0 AFTER weighed_at,
    ADD COLUMN assignment_generation INT UNSIGNED NOT NULL DEFAULT 1 AFTER reassignment_required,
    ADD COLUMN reassignment_excluded_courier_id INT UNSIGNED NULL AFTER assignment_generation,
    ADD CONSTRAINT fk_orders_reassignment_excluded_courier
        FOREIGN KEY (reassignment_excluded_courier_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL;

ALTER TABLE rto_incidents
    MODIFY COLUMN resolution ENUM('resume', 'return', 'reassign') NULL;

ALTER TABLE delivery_proposals
    ADD COLUMN assignment_generation INT UNSIGNED NOT NULL DEFAULT 1 AFTER courier_id,
    ADD KEY idx_delivery_proposals_generation_status (order_id, assignment_generation, status);
