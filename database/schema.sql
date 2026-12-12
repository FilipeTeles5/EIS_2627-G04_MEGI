-- Create the shared Movio database with Unicode support for names and text.
CREATE DATABASE IF NOT EXISTS movio
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE movio;

-- Accounts and role-specific approval state.
CREATE TABLE IF NOT EXISTS users (
    user_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(80) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    email VARCHAR(254) NOT NULL,
    name VARCHAR(120) NOT NULL,
    phone VARCHAR(30) NULL,
    initial_latitude DECIMAL(9, 6) NULL,
    initial_longitude DECIMAL(9, 6) NULL,
    nif VARCHAR(20) NULL,
    role ENUM('client', 'courier', 'staff', 'admin') NOT NULL,
    approved_status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'approved',
    review_comment TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email),
    CONSTRAINT chk_users_initial_location_pair CHECK (
        (initial_latitude IS NULL AND initial_longitude IS NULL)
        OR (initial_latitude IS NOT NULL AND initial_longitude IS NOT NULL)
    ),
    CONSTRAINT chk_users_initial_latitude CHECK (
        initial_latitude IS NULL OR initial_latitude BETWEEN -90 AND 90
    ),
    CONSTRAINT chk_users_initial_longitude CHECK (
        initial_longitude IS NULL OR initial_longitude BETWEEN -180 AND 180
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A Courier may have zero or one driving licence; categories are stored separately.
CREATE TABLE IF NOT EXISTS driving_licences (
    licence_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    courier_id INT UNSIGNED NOT NULL,
    licence_number VARCHAR(100) NOT NULL,
    expiry_date DATE NOT NULL,
    approval_status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (licence_id),
    UNIQUE KEY uq_driving_licences_courier (courier_id),
    CONSTRAINT fk_driving_licences_courier
        FOREIGN KEY (courier_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Normalize each licence's permitted categories into a separate relation.
CREATE TABLE IF NOT EXISTS driving_licence_categories (
    licence_id INT UNSIGNED NOT NULL,
    category ENUM('AM', 'A1', 'A2', 'A', 'B1', 'B', 'BE', 'C1', 'C1E', 'C', 'CE') NOT NULL,
    PRIMARY KEY (licence_id, category),
    CONSTRAINT fk_driving_licence_categories_licence
        FOREIGN KEY (licence_id) REFERENCES driving_licences (licence_id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Courier vehicles, vehicle categories, and staff review history.
-- Vehicle-type capacity columns are part of the canonical schema; standard capacities are seeded separately.
CREATE TABLE IF NOT EXISTS vehicle_types (
    type_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    type_name VARCHAR(40) NOT NULL,
    max_weight_kg DECIMAL(10, 3) NOT NULL,
    max_vol_m3 DECIMAL(10, 3) NOT NULL,
    PRIMARY KEY (type_id),
    UNIQUE KEY uq_vehicle_types_name (type_name),
    CONSTRAINT chk_vehicle_types_max_weight
        CHECK (max_weight_kg >= 0),
    CONSTRAINT chk_vehicle_types_max_volume
        CHECK (max_vol_m3 >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Store each Courier's vehicle details, capacity, documents, and approval state.
CREATE TABLE IF NOT EXISTS vehicles (
    vehicle_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    courier_id INT UNSIGNED NOT NULL,
    type_id INT UNSIGNED NOT NULL,
    license_plate VARCHAR(20) NULL,
    model VARCHAR(100) NOT NULL,
    max_weight_kg DECIMAL(10, 3) NOT NULL,
    max_vol_m3 DECIMAL(10, 3) NOT NULL,
    insurance_expiry_date DATE NULL,
    inspection_expiry_date DATE NULL,
    insurance_expiry_doc VARCHAR(255) NULL,
    inspection_expiry_doc VARCHAR(255) NULL,
    approval_status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    documents_updated_at DATETIME NULL,
    PRIMARY KEY (vehicle_id),
    UNIQUE KEY uq_vehicles_license_plate (license_plate),
    KEY idx_vehicles_courier_status (courier_id, approval_status),
    CONSTRAINT fk_vehicles_courier
        FOREIGN KEY (courier_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_vehicles_type
        FOREIGN KEY (type_id) REFERENCES vehicle_types (type_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preserve the Staff decisions and comments made during vehicle reviews.
CREATE TABLE IF NOT EXISTS vehicle_audit (
    audit_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    vehicle_id INT UNSIGNED NOT NULL,
    staff_id INT UNSIGNED NOT NULL,
    audit_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decision ENUM('approved', 'rejected') NOT NULL,
    comments TEXT NULL,
    PRIMARY KEY (audit_id),
    KEY idx_vehicle_audit_vehicle_date (vehicle_id, audit_date),
    CONSTRAINT fk_vehicle_audit_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES vehicles (vehicle_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_vehicle_audit_staff
        FOREIGN KEY (staff_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Delivery routes and orders, including their products and proof of delivery.
CREATE TABLE IF NOT EXISTS routes (
    route_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    courier_id INT UNSIGNED NOT NULL,
    vehicle_id INT UNSIGNED NOT NULL,
    status ENUM('planning', 'active', 'completed') NOT NULL DEFAULT 'planning',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (route_id),
    KEY idx_routes_courier_status (courier_id, status),
    KEY idx_routes_vehicle (vehicle_id),
    CONSTRAINT fk_routes_courier
        FOREIGN KEY (courier_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_routes_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES vehicles (vehicle_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    order_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    client_id INT UNSIGNED NOT NULL,
    route_id INT UNSIGNED NULL,
    origin_lat DECIMAL(9, 6) NOT NULL,
    origin_long DECIMAL(9, 6) NOT NULL,
    dest_lat DECIMAL(9, 6) NOT NULL,
    dest_long DECIMAL(9, 6) NOT NULL,
    status ENUM('pending', 'initiated', 'in_progress', 'completed', 'cancelled', 'rto_hold', 'returned')
        NOT NULL DEFAULT 'pending',
    attempt INT UNSIGNED NOT NULL DEFAULT 0,
    total_price DECIMAL(10, 2) NOT NULL,
    actual_weight_kg DECIMAL(10, 3) NULL,
    weighed_at DATETIME NULL,
    reassignment_required TINYINT(1) NOT NULL DEFAULT 0,
    assignment_generation INT UNSIGNED NOT NULL DEFAULT 1,
    reassignment_excluded_courier_id INT UNSIGNED NULL,
    dispatch_cycle TINYINT UNSIGNED NOT NULL DEFAULT 1,
    dispatch_cycle_exhausted_at DATETIME NULL,
    dispatch_available_to_all TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    PRIMARY KEY (order_id),
    KEY idx_orders_client_created (client_id, created_at),
    KEY idx_orders_route_status (route_id, status),
    KEY idx_orders_status_created (status, created_at),
    KEY idx_orders_dispatch_state (dispatch_available_to_all, status, route_id, order_id),
    CONSTRAINT fk_orders_client
        FOREIGN KEY (client_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_orders_reassignment_excluded_courier
        FOREIGN KEY (reassignment_excluded_courier_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_orders_route
        FOREIGN KEY (route_id) REFERENCES routes (route_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Store the parcel descriptions and declared measurements attached to each order.
CREATE TABLE IF NOT EXISTS products (
    product_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    description VARCHAR(255) NOT NULL,
    category ENUM(
        'Electronics',
        'Food',
        'Furniture',
        'Clothing',
        'Books',
        'Documents',
        'Home appliances',
        'Home',
        'Sports',
        'Other'
    ) NOT NULL,
    weight_kg DECIMAL(10, 3) NOT NULL,
    volume_m3 DECIMAL(10, 3) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (product_id),
    KEY idx_products_order (order_id),
    CONSTRAINT fk_products_order
        FOREIGN KEY (order_id) REFERENCES orders (order_id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Record the single proof-of-delivery file associated with each order.
CREATE TABLE IF NOT EXISTS epods (
    epod_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    proof_type VARCHAR(40) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (epod_id),
    UNIQUE KEY uq_epods_order (order_id),
    CONSTRAINT fk_epods_order
        FOREIGN KEY (order_id) REFERENCES orders (order_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Keep an auditable history of order status changes and the users who made them.
CREATE TABLE IF NOT EXISTS order_status_log (
    log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    changed_by_user_id INT UNSIGNED NOT NULL,
    status_name VARCHAR(40) NOT NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (log_id),
    KEY idx_order_status_log_order_date (order_id, changed_at),
    CONSTRAINT fk_order_status_log_order
        FOREIGN KEY (order_id) REFERENCES orders (order_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_order_status_log_user
        FOREIGN KEY (changed_by_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notifications and the single active price configuration.
CREATE TABLE IF NOT EXISTS notifications (
    notification_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    vehicle_id INT UNSIGNED NULL,
    message TEXT NOT NULL,
    notification_type VARCHAR(60) NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notification_id),
    KEY idx_notifications_user_read_date (user_id, is_read, created_at),
    CONSTRAINT fk_notifications_user
        FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_notifications_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES vehicles (vehicle_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hold the single configurable pricing rate set used for new quotes.
CREATE TABLE IF NOT EXISTS pricing_config (
    config_id TINYINT UNSIGNED NOT NULL,
    fee_base DECIMAL(10, 2) NOT NULL,
    rate_km DECIMAL(10, 4) NOT NULL,
    rate_kg DECIMAL(10, 4) NOT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (config_id),
    CONSTRAINT fk_pricing_config_admin
        FOREIGN KEY (updated_by) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- WP4 Return to Origin incidents: one row per weight discrepancy. Prices are stored so the incident can be explained later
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
    resolution ENUM('resume', 'return', 'reassign') NULL,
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

-- Payment attempts and gateway references; card details are deliberately not stored.
CREATE TABLE IF NOT EXISTS payments (
    payment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    rto_incident_id INT UNSIGNED NULL,
    amount DECIMAL(10, 2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'EUR',
    status ENUM('pending', 'confirmed', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
    gateway_name VARCHAR(50) NOT NULL DEFAULT 'MockGateway',
    gateway_reference VARCHAR(120) NULL,
    checkout_url VARCHAR(2048) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    PRIMARY KEY (payment_id),
    UNIQUE KEY uq_payments_gateway_reference (gateway_reference),
    KEY idx_payments_order_status (order_id, status),
    KEY idx_payments_rto_incident (rto_incident_id),
    CONSTRAINT fk_payments_order
        FOREIGN KEY (order_id) REFERENCES orders (order_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_payments_rto_incident
        FOREIGN KEY (rto_incident_id) REFERENCES rto_incidents (incident_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Persist each offer to a Courier, including its response and generated expiry.
CREATE TABLE IF NOT EXISTS delivery_proposals (
    proposal_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    courier_id INT UNSIGNED NOT NULL,
    assignment_generation INT UNSIGNED NOT NULL DEFAULT 1,
    dispatch_cycle TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME
        GENERATED ALWAYS AS (DATE_ADD(created_at, INTERVAL 60 SECOND)) STORED,
    status ENUM('pending', 'accepted', 'rejected', 'expired') NOT NULL DEFAULT 'pending',
    pending_marker TINYINT UNSIGNED
        GENERATED ALWAYS AS (
            CASE WHEN status = 'pending' THEN 1 ELSE NULL END
        ) STORED,
    PRIMARY KEY (proposal_id),
    UNIQUE KEY uq_delivery_proposals_one_pending (order_id, pending_marker),
    KEY idx_delivery_proposals_order_courier_created (order_id, courier_id, created_at),
    KEY idx_delivery_proposals_generation_status (order_id, assignment_generation, status),
    KEY idx_delivery_proposals_cycle_status (order_id, assignment_generation, dispatch_cycle, status),
    KEY idx_delivery_proposals_courier_status_expiry (courier_id, status, expires_at),
    CONSTRAINT fk_delivery_proposals_order
        FOREIGN KEY (order_id) REFERENCES orders (order_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_delivery_proposals_courier
        FOREIGN KEY (courier_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- config_id 1 is the single active pricing configuration; orders keep their quoted total.
-- Courier-facing code should read this view so unpaid orders cannot be offered.
-- Offer paid, unassigned orders only when no payment or proposal is still pending.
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

-- Apply the same payment and proposal safeguards to orders released to all Couriers.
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
