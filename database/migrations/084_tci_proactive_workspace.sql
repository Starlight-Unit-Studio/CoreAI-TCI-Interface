SET NAMES utf8mb4;

-- Automatic web discovery is a separate, revocable opt-in.
ALTER TABLE stu_personal_tci_background_prefs
  ADD COLUMN IF NOT EXISTS auto_feed_enabled TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE stu_personal_tci_background_tasks
  MODIFY COLUMN origin ENUM('manual','initiative','feed') NOT NULL;
ALTER TABLE stu_personal_tci_updates
  MODIFY COLUMN kind ENUM('feed','idea','goal') NOT NULL;

INSERT INTO stu_schema_migrations (version) VALUES ('084_tci_proactive_workspace')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
