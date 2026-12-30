SET NAMES utf8mb4;

-- CoreAI 0.9.65: the personal TCI's own pet. Additive only: one new column.
--
-- stu_personal_tcis.pet: the pet that stands for the TCI at the top of its chat, fixed in place and
--   apart from the pet the person chose for Mara (Settings > Pets). NULL: the preselected pet; 'none': no
--   pet (its picture stands there instead); a built-in pet other than Mara's, a pet of the shared library
--   ('op-...') or one of the account's own pets ('u<id>'). A pet that is gone later gives the preselected
--   one. The value goes with the TCI and with the account.
ALTER TABLE stu_personal_tcis
  ADD COLUMN IF NOT EXISTS pet VARCHAR(40) NULL AFTER read_account_memories;

INSERT INTO stu_schema_migrations (version) VALUES ('076_personal_tci_pet')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
