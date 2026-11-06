CREATE TABLE IF NOT EXISTS qsl_oqrs_rate_limits (
    client_hash CHAR(64) NOT NULL PRIMARY KEY,
    window_start BIGINT UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 1,
    KEY idx_oqrs_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
