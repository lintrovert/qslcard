CREATE TABLE IF NOT EXISTS qsl_qso_receipts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    source CHAR(64) NOT NULL,
    remote_source CHAR(64) NOT NULL,
    qso_id BIGINT UNSIGNED NOT NULL,
    call_sign VARCHAR(32) NOT NULL,
    qso_time DATETIME NOT NULL,
    station_id INT UNSIGNED NOT NULL,
    received TINYINT(1) NOT NULL DEFAULT 0,
    incoming_received_at DATETIME NULL,
    incoming_grid VARCHAR(8) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_qso_receipt (source,qso_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qsl_qso_images (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    receipt_id BIGINT UNSIGNED NOT NULL,
    image_data MEDIUMBLOB NOT NULL,
    thumbnail MEDIUMBLOB NOT NULL,
    width INT UNSIGNED NOT NULL,
    height INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_qso_image_receipt FOREIGN KEY (receipt_id) REFERENCES qsl_qso_receipts(id) ON DELETE CASCADE,
    KEY idx_qso_image_receipt (receipt_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
