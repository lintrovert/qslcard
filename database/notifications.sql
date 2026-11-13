CREATE TABLE IF NOT EXISTS qsl_notification_translations (
    language VARCHAR(2) PRIMARY KEY, subject TEXT NOT NULL, body TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS qsl_notification_settings (
    id TINYINT UNSIGNED PRIMARY KEY,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    subject_zh TEXT NOT NULL, body_zh TEXT NOT NULL,
    subject_en TEXT NOT NULL, body_en TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS qsl_card_notifications (
    card_id BIGINT UNSIGNED PRIMARY KEY,
    request_key CHAR(64) NULL UNIQUE,
    email VARCHAR(254) NOT NULL,
    language VARCHAR(2) NOT NULL,
    subject TEXT NOT NULL,
    body TEXT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',
    attempts INT NOT NULL DEFAULT 0,
    last_error VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    attempted_at DATETIME NULL,
    sent_at DATETIME NULL,
    CONSTRAINT fk_notification_card FOREIGN KEY (card_id) REFERENCES qsl_cards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
