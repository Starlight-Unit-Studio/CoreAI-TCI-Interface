SET NAMES utf8mb4;

-- Opt-in is separate from the existing event-driven initiative. The local
-- working memory is account/TCI scoped and exported with the preferences.
ALTER TABLE stu_personal_tci_background_prefs
  ADD COLUMN IF NOT EXISTS proactive_enabled TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS proactive_start CHAR(5) NOT NULL DEFAULT '00:00',
  ADD COLUMN IF NOT EXISTS proactive_end CHAR(5) NOT NULL DEFAULT '00:00',
  ADD COLUMN IF NOT EXISTS proactive_timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
  ADD COLUMN IF NOT EXISTS proactive_taboos TEXT NULL,
  ADD COLUMN IF NOT EXISTS last_proactive_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS initiative_threads_json LONGTEXT NULL;
ALTER TABLE stu_personal_tci_updates
  ADD COLUMN IF NOT EXISTS initiative_evidence_json LONGTEXT NULL;

INSERT INTO stu_schema_migrations (version) VALUES ('085_tci_proactive_companion')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
