-- Visitor mails sent later (a delay after their trigger) and the log of visitor mails sent by this module.
-- A job is unique per mail type and target, so every mail goes out at most once (it is never repeated).
CREATE TABLE IF NOT EXISTS qsl_mail_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(32) NOT NULL,
    target VARCHAR(40) NOT NULL,          -- card:<id> or plan:<id>
    due_at DATETIME NOT NULL,             -- UTC
    status VARCHAR(16) NOT NULL DEFAULT 'pending',   -- pending / sending / sent / skipped / failed
    attempts INT NOT NULL DEFAULT 0,
    last_error VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    UNIQUE KEY uq_mail_job (kind, target),
    KEY idx_mail_job_due (status, due_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qsl_mail_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(32) NOT NULL,
    target VARCHAR(40) NOT NULL,
    email VARCHAR(254) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL,          -- sent / failed
    manual TINYINT NOT NULL DEFAULT 0,
    error VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    KEY idx_mail_log_target (target, kind, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
