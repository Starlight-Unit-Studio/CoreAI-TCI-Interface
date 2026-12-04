SET NAMES utf8mb4;

-- CoreAI 0.8.57: saved sign-ins of Mara's browser and the person's password manager connections.
--
-- stu_ember_browse_sessions: one row per person, site and account. state holds the cookies and the
--   local storage of the site (and of the sign-in pages it led through), compressed and sealed
--   like api/secret_box.php ("s1:", AES-256-GCM, HKDF from the server configuration, the person,
--   the site and the account as purpose). account_key is an HMAC of the account name, never the
--   name; account_label shows only its start. active marks the account Mara uses on that site.
--   Guests never get a row. Revoking deletes the row; deleting the account deletes all rows.
CREATE TABLE IF NOT EXISTS stu_ember_browse_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  site VARCHAR(190) NOT NULL,
  account_key CHAR(64) NOT NULL,
  account_label VARCHAR(160) NOT NULL DEFAULT '',
  active TINYINT(1) NOT NULL DEFAULT 1,
  domains VARCHAR(1000) NOT NULL DEFAULT '',
  state MEDIUMTEXT NOT NULL,
  state_bytes INT UNSIGNED NOT NULL DEFAULT 0,
  cookie_count INT UNSIGNED NOT NULL DEFAULT 0,
  expires_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_browse_session_account (user_id, site, account_key),
  KEY idx_browse_session_site (user_id, site, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stu_ember_browse_pwm: a password manager the person connected (provider, address, token sealed
--   like api/secret_box.php). CoreAI keeps no passwords of its own: an entry is read from the
--   manager only when the person approves it on the sign-in card, and goes sealed to the browser.
CREATE TABLE IF NOT EXISTS stu_ember_browse_pwm (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  provider VARCHAR(32) NOT NULL,
  label VARCHAR(80) NOT NULL DEFAULT '',
  endpoint VARCHAR(255) NOT NULL,
  secret TEXT NOT NULL,
  last_status VARCHAR(32) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_browse_pwm_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('062_browse_sessions')
ON DUPLICATE KEY UPDATE applied_at=applied_at;
