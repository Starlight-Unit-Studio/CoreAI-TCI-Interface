SET NAMES utf8mb4;

-- CoreAI 0.8.45 (issue #274): one lasting work environment per workspace (a project or the workspace
-- of an ordinary chat). The worker keeps a container per row; this table holds its owner, its mode
-- (root for Inhaber and Admin, user for everyone else), its state and when it was last used, so idle
-- environments pause and old ones are removed. Files and installed packages live in the container and
-- in the worker's folder var/ember_py/envs/<project id>/, never in this table.
CREATE TABLE IF NOT EXISTS stu_console_project_envs (
  project_id CHAR(32) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  mode ENUM('user','root') NOT NULL DEFAULT 'user',
  state ENUM('active','paused') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paused_at DATETIME NULL,
  size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  reset_requested_at DATETIME NULL,
  PRIMARY KEY (project_id),
  KEY idx_project_envs_user (user_id),
  KEY idx_project_envs_state (state, last_used_at),
  CONSTRAINT fk_project_envs_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_envs_project FOREIGN KEY (project_id) REFERENCES stu_console_projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('059_project_envs')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
