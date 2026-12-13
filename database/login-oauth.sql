-- Signing in with a Google or Microsoft account bound to an account here (用户设置 → 账号与安全). owner is 'root' for
-- the system administrator, otherwise the member's account id. subject is the provider's stable id for the person
-- (Google: sub; Microsoft: tenant id + object id), never the e-mail address, which can change hands. Used in the system
-- administrator's database only.
CREATE TABLE IF NOT EXISTS qsl_login_oauth (
    provider VARCHAR(16) NOT NULL,
    subject VARCHAR(128) NOT NULL,
    owner VARCHAR(32) NOT NULL,
    email VARCHAR(254) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    PRIMARY KEY (provider, subject),
    UNIQUE KEY login_oauth_owner (owner, provider)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A sign-in or binding on its way (at most ten minutes): the browser is at Google or Microsoft and comes back with this
-- state. purpose 'signin' carries the hash of a secret kept in the starting browser tab (browser_hash); 'bind' says
-- whose account the person is binding (owner).
CREATE TABLE IF NOT EXISTS qsl_login_oauth_pending (
    state_hash CHAR(64) NOT NULL PRIMARY KEY,
    purpose VARCHAR(8) NOT NULL,
    provider VARCHAR(16) NOT NULL,
    owner VARCHAR(32) NOT NULL DEFAULT '',
    browser_hash CHAR(64) NOT NULL DEFAULT '',
    verifier VARCHAR(128) NOT NULL,
    redirect_uri VARCHAR(300) NOT NULL,
    expires_at DATETIME NOT NULL,
    KEY login_oauth_pending_owner (owner)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- After the provider vouched for a bound account: a one-time ticket (two minutes) the login page exchanges for a
-- session, only together with the secret of the browser tab that started the sign-in.
CREATE TABLE IF NOT EXISTS qsl_login_oauth_tickets (
    ticket_hash CHAR(64) NOT NULL PRIMARY KEY,
    owner VARCHAR(32) NOT NULL,
    provider VARCHAR(16) NOT NULL,
    browser_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
