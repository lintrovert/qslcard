CREATE TABLE IF NOT EXISTS wavelog_qsos (
    source CHAR(64) NOT NULL,
    qso_id BIGINT UNSIGNED NOT NULL,
    call_sign VARCHAR(32) NOT NULL,
    payload MEDIUMTEXT NOT NULL,
    fetched_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (source, qso_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qsl_wavelog_links (
    card_id BIGINT UNSIGNED NOT NULL,
    source CHAR(64) NOT NULL,
    qso_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (card_id),
    UNIQUE KEY uq_wavelog_qso (source, qso_id),
    FOREIGN KEY (card_id) REFERENCES qsl_cards(id) ON DELETE CASCADE,
    FOREIGN KEY (source, qso_id) REFERENCES wavelog_qsos(source, qso_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
