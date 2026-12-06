SET NAMES utf8mb4;

-- Bind existing worker jobs to the shared action ledger. Job status remains
-- authoritative in its producer table; this is not a second work queue.
CREATE TABLE IF NOT EXISTS stu_console_task_jobs (
  job_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  job_id BIGINT UNSIGNED NOT NULL,
  run_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  session_id VARCHAR(40) NOT NULL,
  step_no INT UNSIGNED NOT NULL,
  source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  job_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  intent_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (job_kind,job_id),
  UNIQUE KEY uq_task_job_step (run_id,step_no),
  UNIQUE KEY uq_task_job_intent (run_id,job_kind,intent_sha256),
  KEY idx_task_job_owner (user_id,session_id,run_id),
  CONSTRAINT fk_task_job_run FOREIGN KEY (run_id)
    REFERENCES stu_console_task_journal(run_id) ON DELETE CASCADE,
  CONSTRAINT fk_task_job_step FOREIGN KEY (run_id,step_no)
    REFERENCES stu_console_task_actions(run_id,step_no) ON DELETE CASCADE,
  CONSTRAINT fk_task_job_owner FOREIGN KEY (user_id)
    REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_task_job_session FOREIGN KEY (session_id)
    REFERENCES stu_console_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Producer-authored read digests contain no URL, page text or model prose.
ALTER TABLE stu_ember_browse_jobs
  ADD COLUMN IF NOT EXISTS task_evidence_json TEXT NULL,
  ADD COLUMN IF NOT EXISTS result_message_id BIGINT UNSIGNED NULL;
ALTER TABLE stu_deep_research_runs
  ADD COLUMN IF NOT EXISTS task_evidence_json TEXT NULL;

INSERT INTO stu_schema_migrations (version) VALUES ('065_task_jobs')
ON DUPLICATE KEY UPDATE applied_at=applied_at;
