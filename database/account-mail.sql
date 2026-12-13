-- A member's own outgoing mailbox (用户设置 → 邮件), sealed like the Wavelog credentials. No row = the site mailbox.
-- Used in the system administrator's database only.
CREATE TABLE IF NOT EXISTS qsl_account_mail (
    owner VARCHAR(32) NOT NULL PRIMARY KEY,
    envelope MEDIUMTEXT NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
