SET NAMES utf8mb4;

-- Deliberately without a foreign key: cleanup intent must survive account deletion.
-- Only the account number and internal storage references, never original names/content/secrets.
CREATE TABLE IF NOT EXISTS stu_account_file_erasures (
  id CHAR(32) NOT NULL,
  subject_id BIGINT UNSIGNED NOT NULL,
  manifest_json LONGTEXT NOT NULL,
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_ts BIGINT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(32) NULL,
  PRIMARY KEY (id),
  KEY idx_account_file_erasures_due (next_attempt_ts),
  KEY idx_account_file_erasures_subject (subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('070_account_file_erasures')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
