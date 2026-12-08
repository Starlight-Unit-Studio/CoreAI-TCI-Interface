SET NAMES utf8mb4;

-- CoreAI 0.8.94: Mara's browser may change things on a website only with the person's say.
--
-- write_scope: set only when the person asked for a task that changes things in the browser.
--   NULL for every research job; then no write request can be made at all.
ALTER TABLE stu_ember_browse_jobs
  ADD COLUMN IF NOT EXISTS write_scope VARCHAR(16) NULL;

-- One row per request of a job.
--   kind 'site':   may Mara prepare changes on this origin (type, choose, preview)? asked, granted,
--                  denied, revoked (the page left the origin, or the person ended it) or expired.
--   kind 'commit': one action others see (submit, publish, send, save, delete, upload, accept),
--                  for exactly this page, button and field contents (fingerprint). asked, confirmed,
--                  denied, running, done, failed, unclear (it may have gone out: never repeated),
--                  revoked or expired.
--   run_key:       the worker run that asked; after a restart its requests are void.
--   confirm_hash:  SHA-256 of the one-time code the person's confirmation made. The code itself
--                  goes to the worker sealed for the key of this pause and is used once.
--   fields_json:   label, length and SHA-256 of each field, never a value.
CREATE TABLE IF NOT EXISTS stu_ember_browse_writes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(8) NOT NULL,
  origin VARCHAR(255) NOT NULL,
  site_id BIGINT UNSIGNED NULL,
  run_key CHAR(32) NOT NULL,
  wait_seq INT NOT NULL DEFAULT 0,
  action VARCHAR(16) NOT NULL DEFAULT '',
  label VARCHAR(160) NOT NULL DEFAULT '',
  page VARCHAR(255) NOT NULL DEFAULT '',
  fields_json TEXT NULL,
  fingerprint CHAR(64) NOT NULL DEFAULT '',
  status VARCHAR(12) NOT NULL,
  reason VARCHAR(32) NOT NULL DEFAULT '',
  confirm_hash CHAR(64) NULL,
  asked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  decided_at DATETIME NULL,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_browse_write_job (job_id, kind, status),
  KEY idx_browse_write_user (user_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What happened, for the person: who asked, who decided, what ran and how it ended. Never a value
-- of a field, a password, a code or a query string; deleted with the chat and with the account.
CREATE TABLE IF NOT EXISTS stu_ember_browse_write_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  write_id BIGINT UNSIGNED NULL,
  origin VARCHAR(255) NOT NULL DEFAULT '',
  event VARCHAR(24) NOT NULL,
  detail VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_browse_write_log_job (job_id, id),
  KEY idx_browse_write_log_user (user_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('066_browse_write')
ON DUPLICATE KEY UPDATE applied_at=applied_at;
