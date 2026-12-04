USE movio;

CREATE TABLE delivery_proposals (
    proposal_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    courier_id INT UNSIGNED NOT NULL,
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
    KEY idx_delivery_proposals_courier_status_expiry (courier_id, status, expires_at),
    CONSTRAINT fk_delivery_proposals_order
        FOREIGN KEY (order_id) REFERENCES orders (order_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_delivery_proposals_courier
        FOREIGN KEY (courier_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
