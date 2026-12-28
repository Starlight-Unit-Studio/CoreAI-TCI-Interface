SET NAMES utf8mb4;

-- CoreAI 0.9.52: the team bridge, a message channel CoreAI keeps for one account and the TCIs it lets in.
-- Additive only: six new tables, no change to an existing one. Every row belongs to one account (user_id)
-- and goes with it (ON DELETE CASCADE). Two rows of different accounts can never point at each other: the
-- links between the tables carry the account number too (composite foreign keys on (id, user_id)).

-- A participant of the account's bridge.
--   kind       'person': the account itself, acting through its own sign-in (one per account);
--              'tci':    a TCI the account lets in.
--   transport  how it proves who it is: 'session' (CoreAI sign-in), 'mcp', 'rest', 'internal' or 'test'
--              (a synthetic identity for tests, never a real TCI). In 0.9.52 no transport is connected yet.
--   role       'owner' may manage the bridge (participants, threads); 'member' may only read, write and
--              confirm where a thread lets it. Only the account's own participant is the owner; a TCI is
--              always a member, whatever a message says.
--   enabled    0 blocks every action of this participant. Participants are never deleted, only switched off.
CREATE TABLE IF NOT EXISTS stu_team_bridge_agents (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  alias VARCHAR(48) NOT NULL,
  kind VARCHAR(8) NOT NULL,
  transport VARCHAR(10) NOT NULL,
  role VARCHAR(8) NOT NULL DEFAULT 'member',
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  person_slot TINYINT AS (CASE WHEN kind = 'person' THEN 1 ELSE NULL END) PERSISTENT,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  disabled_at DATETIME(3) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_team_bridge_agent_owner (id, user_id),
  UNIQUE KEY uq_team_bridge_agent_alias (user_id, alias),
  UNIQUE KEY uq_team_bridge_agent_person (user_id, person_slot),
  CONSTRAINT chk_team_bridge_agent_kind CHECK ((kind = 'person' AND role = 'owner' AND transport = 'session' AND is_test = 0)
    OR (kind = 'tci' AND role = 'member' AND transport IN ('mcp', 'rest', 'internal', 'test'))),
  CONSTRAINT chk_team_bridge_agent_test CHECK (transport <> 'test' OR is_test = 1),
  CONSTRAINT fk_team_bridge_agent_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A conversation of the bridge. 'open' takes messages, 'closed' only shows them.
CREATE TABLE IF NOT EXISTS stu_team_bridge_threads (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  subject VARCHAR(160) NOT NULL,
  state VARCHAR(8) NOT NULL DEFAULT 'open',
  created_by_agent BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  closed_at DATETIME(3) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_team_bridge_thread_owner (id, user_id),
  KEY idx_team_bridge_thread_user (user_id, updated_at, id),
  CONSTRAINT chk_team_bridge_thread_state CHECK ((state = 'open' AND closed_at IS NULL) OR (state = 'closed' AND closed_at IS NOT NULL)),
  CONSTRAINT fk_team_bridge_thread_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_thread_creator FOREIGN KEY (created_by_agent, user_id)
    REFERENCES stu_team_bridge_agents(id, user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who belongs to a thread: 'read' may read and confirm, 'write' may also send.
CREATE TABLE IF NOT EXISTS stu_team_bridge_members (
  thread_id BIGINT UNSIGNED NOT NULL,
  agent_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  permission VARCHAR(8) NOT NULL,
  joined_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (thread_id, agent_id),
  KEY idx_team_bridge_member_agent (agent_id, thread_id),
  CONSTRAINT chk_team_bridge_member_permission CHECK (permission IN ('read', 'write')),
  CONSTRAINT fk_team_bridge_member_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_member_thread FOREIGN KEY (thread_id, user_id)
    REFERENCES stu_team_bridge_threads(id, user_id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_member_agent FOREIGN KEY (agent_id, user_id)
    REFERENCES stu_team_bridge_agents(id, user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A message. Its text never changes after it is saved (the service has no way to change it).
--   request_id   the sender's own key for this send: the same key with the same text returns the saved
--                message again, the same key with another text is refused (one key, one message).
--   body_sha256  checksum of the text, to compare a repeated send without reading the text again.
--   reply_to_id  a message of the same thread (checked by the service).
CREATE TABLE IF NOT EXISTS stu_team_bridge_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  thread_id BIGINT UNSIGNED NOT NULL,
  sender_id BIGINT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  body_sha256 CHAR(64) NOT NULL,
  request_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  reply_to_id BIGINT UNSIGNED NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_team_bridge_message_owner (id, user_id),
  UNIQUE KEY uq_team_bridge_message_request (user_id, sender_id, request_id),
  KEY idx_team_bridge_message_thread (thread_id, id),
  -- The owner can set the limit between 512 bytes and 32 KiB (8 KiB by default); nothing larger is ever kept.
  CONSTRAINT chk_team_bridge_message_size CHECK (OCTET_LENGTH(body) BETWEEN 1 AND 32768 AND CHAR_LENGTH(body_sha256) = 64),
  CONSTRAINT fk_team_bridge_message_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_message_thread FOREIGN KEY (thread_id, user_id)
    REFERENCES stu_team_bridge_threads(id, user_id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_message_sender FOREIGN KEY (sender_id, user_id)
    REFERENCES stu_team_bridge_agents(id, user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per message and recipient, made together with the message. The times only move forward:
-- delivered (the recipient confirmed it got it), then read, then acknowledged. Reading messages
-- changes none of them; only the recipient's own confirmation does.
CREATE TABLE IF NOT EXISTS stu_team_bridge_receipts (
  message_id BIGINT UNSIGNED NOT NULL,
  recipient_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  delivered_at DATETIME(3) NULL,
  read_at DATETIME(3) NULL,
  acknowledged_at DATETIME(3) NULL,
  PRIMARY KEY (message_id, recipient_id),
  KEY idx_team_bridge_receipt_open (recipient_id, acknowledged_at, message_id),
  CONSTRAINT chk_team_bridge_receipt_read CHECK (read_at IS NULL OR (delivered_at IS NOT NULL AND read_at >= delivered_at)),
  CONSTRAINT chk_team_bridge_receipt_ack CHECK (acknowledged_at IS NULL OR (read_at IS NOT NULL AND acknowledged_at >= read_at)),
  CONSTRAINT fk_team_bridge_receipt_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_receipt_message FOREIGN KEY (message_id, user_id)
    REFERENCES stu_team_bridge_messages(id, user_id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_receipt_agent FOREIGN KEY (recipient_id, user_id)
    REFERENCES stu_team_bridge_agents(id, user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What a participant tried, when, and how it ended (ok, replayed, refused). Never the text of a
-- message, a subject, a key or a token: only numbers, the action and a short reason code. Kept as long
-- as the owner's choice for the administration log says (api/audit_retention.php), else until the
-- account is deleted.
CREATE TABLE IF NOT EXISTS stu_team_bridge_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  agent_id BIGINT UNSIGNED NULL,
  action VARCHAR(24) NOT NULL,
  resource VARCHAR(8) NOT NULL DEFAULT '',
  resource_id BIGINT UNSIGNED NULL,
  result VARCHAR(8) NOT NULL,
  reason VARCHAR(40) NOT NULL DEFAULT '',
  occurred_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY idx_team_bridge_audit_user (user_id, id),
  KEY idx_team_bridge_audit_agent (agent_id, action, occurred_at),
  KEY idx_team_bridge_audit_retention (occurred_at, id),
  CONSTRAINT chk_team_bridge_audit_result CHECK (result IN ('ok', 'replayed', 'refused')),
  CONSTRAINT fk_team_bridge_audit_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('072_team_bridge')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
