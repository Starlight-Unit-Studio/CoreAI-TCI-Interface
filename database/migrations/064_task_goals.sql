SET NAMES utf8mb4;

-- Typed obligations bound to the owned original turn. No commands, output, prompts or credentials.
CREATE TABLE IF NOT EXISTS stu_console_task_goals (
  run_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  session_id VARCHAR(40) NOT NULL,
  turn_id BIGINT UNSIGNED NOT NULL,
  source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  manifest_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  manifest_json MEDIUMTEXT NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (run_id),
  KEY idx_task_goals_owner (user_id,session_id,run_id),
  CONSTRAINT fk_task_goals_run FOREIGN KEY (run_id) REFERENCES stu_console_task_journal(run_id) ON DELETE CASCADE,
  CONSTRAINT fk_task_goals_owner FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_task_goals_session FOREIGN KEY (session_id) REFERENCES stu_console_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('064_task_goals')
ON DUPLICATE KEY UPDATE version = VALUES(version);
