SET NAMES utf8mb4;

-- Context facts belong to the queued run, not to the account's later selection.
ALTER TABLE stu_ember_browse_jobs ADD COLUMN IF NOT EXISTS context_json TEXT NULL;
ALTER TABLE stu_deep_research_runs ADD COLUMN IF NOT EXISTS context_json TEXT NULL;

INSERT INTO stu_schema_migrations (version) VALUES ('063_context_snapshots')
ON DUPLICATE KEY UPDATE version = VALUES(version);
