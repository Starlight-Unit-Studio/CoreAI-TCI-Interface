SET NAMES utf8mb4;

-- Opt-in repeating tasks use the same private queue, lease and receipt.
-- Existing tasks remain one-off. Source fingerprints never leave the worker.
ALTER TABLE stu_personal_tci_background_tasks
  ADD COLUMN IF NOT EXISTS repeat_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS next_run_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS seen_sources_json LONGTEXT NULL,
  ADD INDEX IF NOT EXISTS idx_tci_bg_due (status,next_run_at,priority,id);

INSERT INTO stu_schema_migrations (version) VALUES ('082_personal_tci_background_schedule')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
