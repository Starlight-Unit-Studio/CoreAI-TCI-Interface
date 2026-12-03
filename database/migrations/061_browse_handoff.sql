SET NAMES utf8mb4;

-- CoreAI 0.8.56: the person takes over Mara's browser (login card and verification).
--   wait_kind: NULL while Mara browses on her own; 'login' (login card), 'verify' (CAPTCHA, code,
--     passkey: "Aktion erforderlich") or 'takeover' (the person steers the page) while she waits.
--   wait_info: what the card shows (site, field labels, reason), never a value.
--   wait_key: the worker's X25519 public key of this pause; the private half lives only in the
--     worker's memory, so stored inputs cannot be opened once the pause has ended.
--   wait_until: when the pause ends without the person; wait_seq: number of the pause in the job.
-- The status stays 'running' during a pause, so chat, archive and deletion treat the job as before.
ALTER TABLE stu_ember_browse_jobs
  ADD COLUMN IF NOT EXISTS wait_kind VARCHAR(16) NULL,
  ADD COLUMN IF NOT EXISTS wait_info TEXT NULL,
  ADD COLUMN IF NOT EXISTS wait_key VARCHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS wait_until DATETIME NULL,
  ADD COLUMN IF NOT EXISTS wait_seq INT NOT NULL DEFAULT 0;

-- Inputs of the person for a paused job. Login values and typed text arrive sealed ("h1:");
-- clicks, scrolling and single keys carry no secret. The worker deletes each row once used and
-- every row of the job at its end; the account and chat deletion remove them with the job.
CREATE TABLE IF NOT EXISTS stu_ember_browse_inputs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  wait_seq INT NOT NULL,
  kind VARCHAR(16) NOT NULL,
  payload TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_browse_input_job (job_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('061_browse_handoff')
ON DUPLICATE KEY UPDATE applied_at=applied_at;
