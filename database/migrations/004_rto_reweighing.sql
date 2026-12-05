USE movio;

-- WP4 Re-weighting and Return to Origin (RTO).
-- Run once on an existing database. Fresh installations get these changes from database/schema.sql.

-- 1. Two new order states: rto_hold (waiting for the client to pay the extra fee)
--    and returned (parcel taken back to the origin). Existing values are kept.
--    The real weight measured by the Courier is stored on the order.
ALTER TABLE orders
    MODIFY COLUMN status ENUM('pending', 'initiated', 'in_progress', 'completed', 'cancelled', 'rto_hold', 'returned')
        NOT NULL DEFAULT 'pending',
    ADD COLUMN actual_weight_kg DECIMAL(10, 3) NULL AFTER total_price,
    ADD COLUMN weighed_at DATETIME NULL AFTER actual_weight_kg;

-- 2. One row per weight discrepancy. Prices are stored so the incident can be explained later
--    even if the Admin changes the pricing configuration.
CREATE TABLE IF NOT EXISTS rto_incidents (
    incident_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    courier_id INT UNSIGNED NOT NULL,
    declared_weight_kg DECIMAL(10, 3) NOT NULL,
    actual_weight_kg DECIMAL(10, 3) NOT NULL,
    paid_price DECIMAL(10, 2) NOT NULL,
    recalculated_price DECIMAL(10, 2) NOT NULL,
    distance_km DECIMAL(10, 3) NOT NULL,
    distance_fee DECIMAL(10, 2) NOT NULL,
    extra_amount DECIMAL(10, 2) NOT NULL,
    previous_order_status ENUM('initiated', 'in_progress') NOT NULL,
    status ENUM('awaiting_payment', 'resolved') NOT NULL DEFAULT 'awaiting_payment',
    resolution ENUM('resume', 'return') NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    -- Only one open incident per order: the marker is 1 while awaiting payment and NULL afterwards,
    -- and a UNIQUE index allows many NULLs but only one 1 per order.
    open_marker TINYINT UNSIGNED
        GENERATED ALWAYS AS (
            CASE WHEN status = 'awaiting_payment' THEN 1 ELSE NULL END
        ) STORED,
    PRIMARY KEY (incident_id),
    UNIQUE KEY uq_rto_incidents_one_open (order_id, open_marker),
    KEY idx_rto_incidents_order_status (order_id, status),
    KEY idx_rto_incidents_created (created_at),
    CONSTRAINT fk_rto_incidents_order
        FOREIGN KEY (order_id) REFERENCES orders (order_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_rto_incidents_courier
        FOREIGN KEY (courier_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_rto_incidents_weight
        CHECK (actual_weight_kg > declared_weight_kg),
    CONSTRAINT chk_rto_incidents_extra
        CHECK (extra_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Link an extra payment to its RTO incident. NULL means a normal order payment.
ALTER TABLE payments
    ADD COLUMN rto_incident_id INT UNSIGNED NULL AFTER order_id,
    ADD KEY idx_payments_rto_incident (rto_incident_id),
    ADD CONSTRAINT fk_payments_rto_incident
        FOREIGN KEY (rto_incident_id) REFERENCES rto_incidents (incident_id)
        ON UPDATE CASCADE ON DELETE RESTRICT;
