SET NAMES utf8mb4;

-- CoreAI 0.9.69: what the personal TCI may do, and a history of the person's decisions (roadmap area
-- "Persönliche TCI-Agenten": approvals and rights). Additive only: two new tables.
--
-- stu_personal_tci_rights: one row per tool the person set for their TCI (web, browse, browse_write, research,
--   image, python). A tool without a row keeps its default (api/personal_tci_rights.php). A right can only narrow
--   what the owner and the server allow, never widen it. Removed with the TCI and with the account.
CREATE TABLE IF NOT EXISTS stu_personal_tci_rights (
  tci_id VARCHAR(40) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  tool VARCHAR(24) NOT NULL,
  level VARCHAR(12) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tci_id, tool),
  KEY idx_personal_tci_rights_user (user_id),
  CONSTRAINT fk_personal_tci_rights_tci FOREIGN KEY (tci_id) REFERENCES stu_personal_tcis(id) ON DELETE CASCADE,
  CONSTRAINT fk_personal_tci_rights_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stu_personal_tci_approvals: the person's decisions for their TCI that no other log keeps: a changed right
--   (subject the tool, decision the new level, detail the level before) and a research plan started or stopped
--   (subject the research run, detail its title).
--   What the person decided on a website (allow a site, confirm or deny an action, stop writing) stays in the
--   browser's own log (stu_ember_browse_write_log, migration 066); the TCI's history reads both. Never a value
--   of a field, a password or a page text. Removed with the TCI and with the account.
CREATE TABLE IF NOT EXISTS stu_personal_tci_approvals (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  tci_id VARCHAR(40) NOT NULL,
  kind VARCHAR(16) NOT NULL,
  subject VARCHAR(40) NOT NULL DEFAULT '',
  decision VARCHAR(16) NOT NULL,
  detail VARCHAR(160) NOT NULL DEFAULT '',
  turn_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_personal_tci_approvals_tci (user_id, tci_id, id),
  CONSTRAINT fk_personal_tci_approvals_tci FOREIGN KEY (tci_id) REFERENCES stu_personal_tcis(id) ON DELETE CASCADE,
  CONSTRAINT fk_personal_tci_approvals_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('079_personal_tci_rights')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
