SET NAMES utf8mb4;

-- Preserve existing read/write memberships: write has always meant read + write.
ALTER TABLE stu_team_bridge_members DROP CONSTRAINT IF EXISTS chk_team_bridge_member_permission;
ALTER TABLE stu_team_bridge_members ADD CONSTRAINT chk_team_bridge_member_permission CHECK (permission IN ('read', 'send', 'write'));

-- The participant is bound to the immutable ID of this account's personal TCI, not a shared identity.
-- Keep the binding after deletion so a replacement personal TCI never inherits a predecessor's membership.
ALTER TABLE stu_team_bridge_agents ADD COLUMN IF NOT EXISTS personal_tci_id VARCHAR(40) NULL;
ALTER TABLE stu_team_bridge_agents ADD COLUMN IF NOT EXISTS dot_name VARCHAR(48) NULL;
ALTER TABLE stu_team_bridge_agents DROP CONSTRAINT IF EXISTS chk_team_bridge_agent_kind;
ALTER TABLE stu_team_bridge_agents ADD CONSTRAINT chk_team_bridge_agent_kind CHECK (
  (kind = 'person' AND role = 'owner' AND transport = 'session' AND is_test = 0 AND personal_tci_id IS NULL AND dot_name IS NULL)
  OR (kind = 'tci' AND role = 'member' AND transport IN ('mcp', 'rest', 'internal', 'test') AND personal_tci_id IS NULL AND dot_name IS NULL)
  OR (kind = 'tci' AND role = 'member' AND transport = 'dot' AND is_test = 0 AND personal_tci_id IS NOT NULL AND dot_name IS NOT NULL));
CREATE UNIQUE INDEX IF NOT EXISTS uq_team_bridge_agent_dot ON stu_team_bridge_agents (user_id, personal_tci_id);

INSERT INTO stu_schema_migrations (version) VALUES ('080_team_bridge_group_chat') ON DUPLICATE KEY UPDATE applied_at=applied_at;
