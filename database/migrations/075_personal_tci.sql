SET NAMES utf8mb4;

-- CoreAI 0.9.64: the personal TCI (roadmap area "Persönliche TCI-Agenten", first stage).
-- Additive only: one new table, one new column with its index, one new picture slot.
--
-- stu_personal_tcis: the person's own TCI, at most one per account (uq_personal_tci_user). It has its own
--   name, a short role and the person's working instructions; status 'paused' refuses new requests until
--   the person resumes it; home_screen 1 opens it when CoreAI starts on a device; read_account_memories 1
--   lets it read what Mara keeps about the person (0 by default: it reads only its own memories). Mara,
--   her Modelfile and her Cores are not changed; the TCI's own text goes with each of its requests.
--   The row goes with the account (ON DELETE CASCADE); the person can delete it at any time.
CREATE TABLE IF NOT EXISTS stu_personal_tcis (
  id VARCHAR(40) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(48) NOT NULL,
  role VARCHAR(160) NOT NULL DEFAULT '',
  instructions TEXT NULL,
  status ENUM('active','paused') NOT NULL DEFAULT 'active',
  home_screen TINYINT(1) NOT NULL DEFAULT 0,
  read_account_memories TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_personal_tci_user (user_id),
  CONSTRAINT fk_personal_tci_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A conversation of the person's TCI. NULL for every chat with Mara: a TCI conversation never appears in
-- Mara's chat list, and Mara never speaks in it.
ALTER TABLE stu_console_sessions
  ADD COLUMN IF NOT EXISTS personal_tci_id VARCHAR(40) NULL,
  ADD KEY IF NOT EXISTS idx_console_session_tci (user_id, personal_tci_id, updated_at);

-- The TCI's picture, stored, checked and deleted like the account's own picture (slot 'tci').
ALTER TABLE stu_coreui_profile_media
  MODIFY COLUMN slot ENUM('user','assistant','assistant_ref_1','assistant_ref_2',
                          'assistant_ref_3','assistant_ref_4','tci') NOT NULL;

INSERT INTO stu_schema_migrations (version) VALUES ('075_personal_tci')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
