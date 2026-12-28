SET NAMES utf8mb4;

-- CoreAI 0.9.53: the keys with which a TCI of the team bridge proves who it is on the bridge's REST access.
-- Additive only: one new table. A key belongs to one participant of one account and goes with it (ON DELETE
-- CASCADE through both). The key itself is never stored: only its SHA-256 checksum, so a copy of the
-- database does not let anyone in, and the first characters (hint) to tell two keys apart.
--   audience   where the key may be used: 'rest' (api/team_bridge.php). 'mcp' is reserved for a later
--              MCP access with its own approval; no code issues it yet. A key of one audience is refused
--              by every other access.
--   scopes     what the key may do, a comma list of 'read' (threads, messages, status), 'write' (send) and
--              'confirm' (own receipts). Never more: managing the bridge is the account's own sign-in only.
--   expires_at a key ends by itself; revoked_at ends it earlier ('revoked' by the owner, or 'rotated' when
--              the owner replaced it with a new one, replaced_by).
CREATE TABLE IF NOT EXISTS stu_team_bridge_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  agent_id BIGINT UNSIGNED NOT NULL,
  token_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  hint VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  audience VARCHAR(8) NOT NULL,
  scopes VARCHAR(32) NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  expires_at DATETIME(3) NOT NULL,
  last_used_at DATETIME(3) NULL,
  revoked_at DATETIME(3) NULL,
  revoked_reason VARCHAR(8) NULL,
  replaced_by BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_team_bridge_token_hash (token_sha256),
  UNIQUE KEY uq_team_bridge_token_owner (id, user_id),
  KEY idx_team_bridge_token_agent (agent_id, user_id, revoked_at, expires_at),
  KEY idx_team_bridge_token_user (user_id, id),
  CONSTRAINT chk_team_bridge_token_audience CHECK (audience IN ('rest', 'mcp')),
  CONSTRAINT chk_team_bridge_token_scopes CHECK (scopes IN ('read', 'write', 'confirm', 'read,write', 'read,confirm',
    'write,confirm', 'read,write,confirm')),
  CONSTRAINT chk_team_bridge_token_hash CHECK (CHAR_LENGTH(token_sha256) = 64),
  CONSTRAINT chk_team_bridge_token_expiry CHECK (expires_at > created_at),
  -- COALESCE: a comparison with NULL is unknown, and a CHECK lets an unknown result through.
  CONSTRAINT chk_team_bridge_token_revoked CHECK ((revoked_at IS NULL AND revoked_reason IS NULL AND replaced_by IS NULL)
    OR (revoked_at IS NOT NULL AND COALESCE(revoked_reason, '') = 'revoked' AND replaced_by IS NULL)
    OR (revoked_at IS NOT NULL AND COALESCE(revoked_reason, '') = 'rotated' AND replaced_by IS NOT NULL)),
  CONSTRAINT fk_team_bridge_token_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_token_agent FOREIGN KEY (agent_id, user_id)
    REFERENCES stu_team_bridge_agents(id, user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('073_team_bridge_tokens')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
