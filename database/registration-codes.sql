-- Sign-up e-mail verification codes (platform database). Only hashes are stored; a row is removed once used.
CREATE TABLE IF NOT EXISTS qsl_registration_codes (
 email_hash CHAR(64) PRIMARY KEY,
 code_hash CHAR(64) NULL,
 expires_at INT NOT NULL DEFAULT 0,
 failures INT NOT NULL DEFAULT 0,
 sent_at INT NOT NULL DEFAULT 0,
 window_start INT NOT NULL DEFAULT 0,
 sends INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
