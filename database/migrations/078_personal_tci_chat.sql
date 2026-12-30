SET NAMES utf8mb4;

-- CoreAI 0.9.67: the personal TCI's one continuous chat (roadmap area "Persönliche TCI-Agenten").
-- Additive only: two new columns.
--
-- stu_personal_tcis.chat_session_id: the TCI's one conversation, which goes on without end and cannot be
--   deleted on its own (only with the TCI or the account). NULL: a TCI from before 0.9.67; when its page
--   opens the first time, its earlier test conversations are removed once through the chats' own deletion
--   and the value becomes ''. '': no message yet; the first message makes the conversation and stores its id.
--
-- stu_ember_browse_jobs.speaker_system: for a browser task started in a TCI conversation, the TCI's own
--   system text at the time the task was queued, so the worker writes the result in the TCI's voice and
--   never in Mara's. NULL for Mara's chats; Mara, her Modelfile and her Cores are not changed.
ALTER TABLE stu_personal_tcis
  ADD COLUMN IF NOT EXISTS chat_session_id VARCHAR(40) NULL AFTER personality;

ALTER TABLE stu_ember_browse_jobs
  ADD COLUMN IF NOT EXISTS speaker_system TEXT NULL;

INSERT INTO stu_schema_migrations (version) VALUES ('078_personal_tci_chat')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
