SET NAMES utf8mb4;

-- CoreAI 0.8.98 (issue #457): erasing the lasting work environment of a deleted workspace.
-- Deleting a project, a chat (its hidden workspace) or an account removes the environment's row in
-- stu_console_project_envs by ON DELETE CASCADE, but its container and its folder var/ember_py/envs/<id>/
-- live outside the database. The deletion writes one row here in the same transaction; the worker removes
-- the container and the folder, checks that both are gone and only then deletes the row. On a failure the
-- row stays with the number of attempts, the kind of error and the time of the next attempt.
-- Deliberately without a foreign key: the request must outlive the project and the account it came from.
-- It holds no name, no content and no account, only the workspace's random id.
CREATE TABLE IF NOT EXISTS stu_console_env_erasures (
  project_id CHAR(32) NOT NULL,
  reason ENUM('project','chat','account','orphan') NOT NULL DEFAULT 'project',
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_error VARCHAR(32) NULL,
  PRIMARY KEY (project_id),
  KEY idx_env_erasures_due (next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('067_env_erasures')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
