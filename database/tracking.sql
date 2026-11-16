CREATE TABLE IF NOT EXISTS qsl_card_tracking (
    card_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    carrier VARCHAR(20) NOT NULL DEFAULT '',
    tracking_no VARCHAR(64) NOT NULL DEFAULT '',
    custom_url VARCHAR(500) NOT NULL DEFAULT '',
    status ENUM('in_transit','delivered','returned','exception') NOT NULL DEFAULT 'in_transit',
    status_source VARCHAR(16) NOT NULL DEFAULT 'manual',   -- manual or the lookup service
    status_at DATETIME NULL,
    last_event VARCHAR(500) NOT NULL DEFAULT '',
    provider_registered VARCHAR(20) NOT NULL DEFAULT '',
    last_checked_at DATETIME NULL,
    check_error VARCHAR(300) NOT NULL DEFAULT '',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_tracking_poll (status, last_checked_at),
    CONSTRAINT fk_tracking_card FOREIGN KEY (card_id) REFERENCES qsl_cards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qsl_tracking_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    card_id BIGINT UNSIGNED NOT NULL,
    occurred_at DATETIME NOT NULL,
    description VARCHAR(500) NOT NULL,
    location VARCHAR(200) NOT NULL DEFAULT '',
    source VARCHAR(16) NOT NULL DEFAULT 'manual',   -- manual or the lookup service
    event_hash CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tracking_event (card_id, event_hash),
    KEY idx_tracking_events_card (card_id, occurred_at),
    CONSTRAINT fk_tracking_event_card FOREIGN KEY (card_id) REFERENCES qsl_cards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qsl_tracking_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    provider VARCHAR(16) NOT NULL DEFAULT 'none',   -- none / 17track / kuaidi100 / 51tracking
    interval_hours SMALLINT UNSIGNED NOT NULL DEFAULT 12,
    secret TEXT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
