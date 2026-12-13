CREATE TABLE IF NOT EXISTS qsl_incoming_details (
    card_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    incoming_received_at DATETIME NULL,
    incoming_grid VARCHAR(8) NOT NULL DEFAULT '',
    CONSTRAINT fk_incoming_card FOREIGN KEY (card_id) REFERENCES qsl_cards(id) ON DELETE CASCADE,
    KEY idx_incoming_time (incoming_received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qsl_card_images (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    card_id BIGINT UNSIGNED NOT NULL,
    image_data MEDIUMBLOB NOT NULL,
    thumbnail MEDIUMBLOB NOT NULL,
    width INT UNSIGNED NOT NULL,
    height INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_image_card FOREIGN KEY (card_id) REFERENCES qsl_cards(id) ON DELETE CASCADE,
    KEY idx_image_card (card_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS qsl_map_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    map_type VARCHAR(16) NOT NULL,
    tile_url TEXT NOT NULL,
    origin_grid VARCHAR(8) NOT NULL DEFAULT 'OM89XP',
    attribution VARCHAR(180) NOT NULL DEFAULT '',
    show_labels TINYINT(1) NOT NULL DEFAULT 1,
    use_site_map TINYINT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
