CREATE TABLE IF NOT EXISTS qsl_reply_plans (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    source CHAR(64) NOT NULL,
    remote_source CHAR(64) NOT NULL,
    qso_id BIGINT UNSIGNED NULL,
    call_sign VARCHAR(32) NOT NULL,
    qso_time DATETIME NOT NULL,
    station_id INT UNSIGNED NOT NULL,
    origin VARCHAR(16) NOT NULL DEFAULT 'receipt',
    approval VARCHAR(16) NOT NULL DEFAULT 'approved',
    band VARCHAR(16) NOT NULL DEFAULT '',
    mode VARCHAR(16) NOT NULL DEFAULT '',
    qsl_route VARCHAR(1) NOT NULL DEFAULT 'D',
    dispatched_date DATE NULL,
    sync_status VARCHAR(16) NOT NULL DEFAULT 'none',
    sync_error VARCHAR(500) NOT NULL DEFAULT '',
    received TINYINT(1) NOT NULL DEFAULT 1,
    replied TINYINT(1) NULL,
    scheduled TINYINT(1) NOT NULL DEFAULT 0,
    planned_date DATE NULL,
    recipient_name VARCHAR(128) NOT NULL DEFAULT '',
    address TEXT NOT NULL,
    email VARCHAR(254) NOT NULL DEFAULT '',
    notes TEXT NOT NULL,
    address_source VARCHAR(20) NOT NULL DEFAULT 'manual',
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    notice_status VARCHAR(16) NOT NULL DEFAULT 'none',
    notice_email VARCHAR(254) NOT NULL DEFAULT '',
    notice_language VARCHAR(5) NOT NULL DEFAULT 'zh',
    notice_subject VARCHAR(255) NOT NULL DEFAULT '',
    notice_body TEXT NOT NULL,
    notice_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    notice_attempted_at DATETIME NULL,
    notice_sent_at DATETIME NULL,
    notice_error VARCHAR(500) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_reply_qso (source,qso_id),
    KEY idx_reply_pending (received,scheduled,replied,planned_date,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qsl_reply_requests (
    remote_source CHAR(64) NOT NULL,
    request_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    native_status INT NOT NULL DEFAULT 0,
    PRIMARY KEY (remote_source,request_id),
    KEY idx_reply_request_plan (plan_id),
    CONSTRAINT fk_reply_request_plan FOREIGN KEY (plan_id) REFERENCES qsl_reply_plans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS qsl_reply_mail_templates (
    language VARCHAR(5) NOT NULL PRIMARY KEY,
    subject VARCHAR(200) NOT NULL,
    body TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS qsl_reply_import_cursors (
    scope CHAR(64) NOT NULL PRIMARY KEY,
    last_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    refresh_id BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
