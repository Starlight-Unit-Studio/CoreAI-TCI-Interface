SET NAMES utf8mb4;

-- Existing fixed-query feed permission does not authorize generated queries.
ALTER TABLE stu_personal_tci_background_prefs
  ADD COLUMN IF NOT EXISTS proactive_public_web TINYINT(1) NOT NULL DEFAULT 0;

INSERT INTO stu_schema_migrations (version) VALUES ('086_tci_initiative_public_web')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
