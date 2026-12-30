SET NAMES utf8mb4;

-- CoreAI 0.9.66: the personal TCI's own personality (roadmap area "Persönliche TCI-Agenten").
-- Additive only: one new column.
--
-- stu_personal_tcis.personality: how the TCI talks with its person, in the person's own words (at most
--   2000 characters), for example warm and relaxed, direct, cheeky or calm. NULL keeps the preselected
--   personality (warm and relaxed). It goes with the TCI's own system text on each of its requests; Mara,
--   her Modelfile and her Cores are not changed. It goes with the TCI row (ON DELETE CASCADE).
ALTER TABLE stu_personal_tcis
  ADD COLUMN IF NOT EXISTS personality TEXT NULL AFTER instructions;

INSERT INTO stu_schema_migrations (version) VALUES ('077_personal_tci_personality')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
