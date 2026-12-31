SET NAMES utf8mb4;

-- Durable, account-scoped, read-only background tasks. The preferences and
-- receipts are deleted with the exact TCI, never inherited by its replacement.
CREATE TABLE IF NOT EXISTS stu_personal_tci_background_prefs (
  tci_id VARCHAR(40) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  cursor_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  last_review_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tci_id),
  KEY idx_tci_bg_prefs_user (user_id),
  CONSTRAINT fk_tci_bg_prefs_tci FOREIGN KEY (tci_id) REFERENCES stu_personal_tcis(id) ON DELETE CASCADE,
  CONSTRAINT fk_tci_bg_prefs_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stu_personal_tci_background_tasks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tci_id VARCHAR(40) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  session_id VARCHAR(40) NOT NULL,
  origin ENUM('manual','initiative') NOT NULL,
  source_message_id BIGINT UNSIGNED NULL,
  goal VARCHAR(2000) NOT NULL,
  status ENUM('queued','running','paused','done','failed','cancelled','skipped') NOT NULL DEFAULT 'queued',
  priority TINYINT UNSIGNED NOT NULL DEFAULT 1,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  lease_token CHAR(32) NULL,
  lease_until DATETIME NULL,
  plan_json LONGTEXT NULL,
  evidence_json LONGTEXT NULL,
  result_message_id BIGINT UNSIGNED NULL,
  error_code VARCHAR(48) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tci_bg_source (tci_id,source_message_id),
  KEY idx_tci_bg_claim (status,priority,id),
  KEY idx_tci_bg_owner (user_id,tci_id,id),
  CONSTRAINT fk_tci_bg_task_tci FOREIGN KEY (tci_id) REFERENCES stu_personal_tcis(id) ON DELETE CASCADE,
  CONSTRAINT fk_tci_bg_task_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('081_personal_tci_background')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
