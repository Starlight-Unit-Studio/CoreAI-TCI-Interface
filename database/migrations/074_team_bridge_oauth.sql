SET NAMES utf8mb4;

-- CoreAI 0.9.57: the team bridge's OAuth 2.1 sign-in for an MCP client (api/team_bridge_oauth_server.php).
-- Additive only: three new tables. Every row belongs to one participant of one account and goes with it
-- (ON DELETE CASCADE through both). No code, key or token itself is ever stored: only SHA-256 checksums.
--
-- stu_team_bridge_oauth_invites: the one-time connection codes the account's owner makes on the team page
--   for one TCI participant (transport 'mcp', or 'test' for a synthetic one) and hands over. Whoever
--   connects an MCP client enters the code on CoreAI's connect page; it decides which participant the
--   connection speaks for, with which scopes (read, write, confirm) and for how many days (1 to 7). A code
--   works once (used_at), for minutes (expires_at), and the owner can withdraw it (revoked_at).
CREATE TABLE IF NOT EXISTS stu_team_bridge_oauth_invites (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  agent_id BIGINT UNSIGNED NOT NULL,
  code_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  hint VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  scopes VARCHAR(32) NOT NULL,
  grant_days TINYINT UNSIGNED NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  expires_at DATETIME(3) NOT NULL,
  used_at DATETIME(3) NULL,
  revoked_at DATETIME(3) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_team_bridge_oauth_invite_hash (code_sha256),
  KEY idx_team_bridge_oauth_invite_agent (agent_id, user_id, used_at, revoked_at, expires_at),
  KEY idx_team_bridge_oauth_invite_user (user_id, id),
  CONSTRAINT chk_team_bridge_oauth_invite_scopes CHECK (scopes IN ('read', 'write', 'confirm', 'read,write', 'read,confirm',
    'write,confirm', 'read,write,confirm')),
  CONSTRAINT chk_team_bridge_oauth_invite_days CHECK (grant_days BETWEEN 1 AND 7),
  CONSTRAINT chk_team_bridge_oauth_invite_hash CHECK (CHAR_LENGTH(code_sha256) = 64),
  CONSTRAINT chk_team_bridge_oauth_invite_expiry CHECK (expires_at > created_at),
  CONSTRAINT fk_team_bridge_oauth_invite_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_oauth_invite_agent FOREIGN KEY (agent_id, user_id)
    REFERENCES stu_team_bridge_agents(id, user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stu_team_bridge_oauth_grants: a connection, made when a connection code was entered and confirmed for
--   one MCP client (client_id, the address of its client metadata document). subject is a random name
--   the OAuth library carries inside its codes and refresh tokens instead of any account data. It ends
--   by itself (expires_at, at most seven days after it was made), when the owner disconnects it
--   ('revoked'), or when a refresh token is used a second time ('reuse': someone else may hold a copy).
CREATE TABLE IF NOT EXISTS stu_team_bridge_oauth_grants (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  agent_id BIGINT UNSIGNED NOT NULL,
  subject CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  client_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  scopes VARCHAR(32) NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  expires_at DATETIME(3) NOT NULL,
  last_used_at DATETIME(3) NULL,
  revoked_at DATETIME(3) NULL,
  revoked_reason VARCHAR(8) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_team_bridge_oauth_grant_subject (subject),
  UNIQUE KEY uq_team_bridge_oauth_grant_owner (id, user_id),
  KEY idx_team_bridge_oauth_grant_agent (agent_id, user_id, revoked_at, expires_at),
  KEY idx_team_bridge_oauth_grant_user (user_id, id),
  CONSTRAINT chk_team_bridge_oauth_grant_scopes CHECK (scopes IN ('read', 'write', 'confirm', 'read,write', 'read,confirm',
    'write,confirm', 'read,write,confirm')),
  CONSTRAINT chk_team_bridge_oauth_grant_subject CHECK (CHAR_LENGTH(subject) = 32),
  CONSTRAINT chk_team_bridge_oauth_grant_expiry CHECK (expires_at > created_at),
  -- COALESCE: a comparison with NULL is unknown, and a CHECK lets an unknown result through.
  CONSTRAINT chk_team_bridge_oauth_grant_revoked CHECK ((revoked_at IS NULL AND revoked_reason IS NULL)
    OR (revoked_at IS NOT NULL AND COALESCE(revoked_reason, '') IN ('revoked', 'reuse'))),
  CONSTRAINT fk_team_bridge_oauth_grant_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_oauth_grant_agent FOREIGN KEY (agent_id, user_id)
    REFERENCES stu_team_bridge_agents(id, user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stu_team_bridge_oauth_tokens: what the OAuth library issued for a connection, by the checksum of the
--   identifier it gave it: an authorization code ('code', once: used_at), a refresh token ('refresh',
--   once: used_at when it is exchanged for the next one) and an access token ('access'). An access token
--   is a key of the bridge with the audience 'mcp' (stu_team_bridge_tokens, key_id), so every check of
--   a key applies to it as well; it goes with its key row and with its connection.
CREATE TABLE IF NOT EXISTS stu_team_bridge_oauth_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  grant_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(8) NOT NULL,
  ref_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  key_id BIGINT UNSIGNED NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  expires_at DATETIME(3) NOT NULL,
  used_at DATETIME(3) NULL,
  revoked_at DATETIME(3) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_team_bridge_oauth_token_ref (ref_sha256),
  KEY idx_team_bridge_oauth_token_grant (grant_id, user_id, kind),
  KEY idx_team_bridge_oauth_token_key (key_id),
  KEY idx_team_bridge_oauth_token_user (user_id, id),
  CONSTRAINT chk_team_bridge_oauth_token_kind CHECK ((kind = 'access' AND key_id IS NOT NULL)
    OR (kind IN ('code', 'refresh') AND key_id IS NULL)),
  CONSTRAINT chk_team_bridge_oauth_token_ref CHECK (CHAR_LENGTH(ref_sha256) = 64),
  CONSTRAINT chk_team_bridge_oauth_token_expiry CHECK (expires_at > created_at),
  CONSTRAINT fk_team_bridge_oauth_token_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_oauth_token_grant FOREIGN KEY (grant_id, user_id)
    REFERENCES stu_team_bridge_oauth_grants(id, user_id) ON DELETE CASCADE,
  CONSTRAINT fk_team_bridge_oauth_token_key FOREIGN KEY (key_id) REFERENCES stu_team_bridge_tokens(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('074_team_bridge_oauth')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
