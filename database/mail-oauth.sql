-- OAuth sign-in for outgoing mailboxes (Gmail, Outlook.com, Microsoft 365). One authorization per mailbox: 'site' is
-- the site mailbox (系统设置 → 发信服务器), anything else a member's own (用户设置 → 邮件). The refresh token is sealed
-- like the Wavelog credentials. Used in the system administrator's database only.
CREATE TABLE IF NOT EXISTS qsl_mail_oauth (
    owner VARCHAR(32) NOT NULL PRIMARY KEY,
    provider VARCHAR(16) NOT NULL,
    email VARCHAR(254) NOT NULL,
    envelope MEDIUMTEXT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'ok',
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A sign-in on its way (at most ten minutes): the browser is at Google or Microsoft and comes back with this state.
CREATE TABLE IF NOT EXISTS qsl_mail_oauth_pending (
    state_hash CHAR(64) NOT NULL PRIMARY KEY,
    owner VARCHAR(32) NOT NULL,
    mailbox VARCHAR(16) NOT NULL,
    verifier VARCHAR(128) NOT NULL,
    redirect_uri VARCHAR(300) NOT NULL,
    expires_at DATETIME NOT NULL,
    KEY mail_oauth_pending_owner (owner)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
