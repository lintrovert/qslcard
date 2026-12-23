CREATE TABLE IF NOT EXISTS qsl_agreements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(16) NOT NULL,
    version VARCHAR(20) NOT NULL,
    language VARCHAR(8) NOT NULL DEFAULT 'zh',
    agreed TINYINT(1) NOT NULL,
    actor VARCHAR(64) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    KEY idx_agreements_kind (kind, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
