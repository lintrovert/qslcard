-- Operation log retention (backend/lib/audit-archive.php). Every schema has both tables: a business schema keeps its
-- own business log's setting and archives; the system administrator's schema also keeps the platform log's.
-- retention_days 0 = keep every record in the live log (the default).
CREATE TABLE IF NOT EXISTS qsl_audit_retention (
    log VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    retention_days INT NOT NULL DEFAULT 0,
    last_run_at DATETIME NULL,
    last_moved INT NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Records past the retention period, one row per log, UTC month and part: gzip of JSON lines (one record per line,
-- in the order they were moved); payload_sha256 is the SHA-256 of the uncompressed text, checked before every read and merge.
CREATE TABLE IF NOT EXISTS qsl_audit_archives (
    log VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    period CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    part SMALLINT UNSIGNED NOT NULL,
    first_id BIGINT UNSIGNED NOT NULL,
    last_id BIGINT UNSIGNED NOT NULL,
    first_at DATETIME NOT NULL,
    last_at DATETIME NOT NULL,
    row_count INT UNSIGNED NOT NULL,
    text_bytes INT UNSIGNED NOT NULL,
    payload MEDIUMBLOB NOT NULL,
    payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (log, period, part)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
