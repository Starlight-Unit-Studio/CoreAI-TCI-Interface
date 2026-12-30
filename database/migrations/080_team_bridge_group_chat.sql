SET NAMES utf8mb4;

-- Preserve existing read/write memberships: write has always meant read + write.
ALTER TABLE stu_team_bridge_members DROP CONSTRAINT IF EXISTS chk_team_bridge_member_permission;
ALTER TABLE stu_team_bridge_members ADD CONSTRAINT chk_team_bridge_member_permission CHECK (permission IN ('read', 'send', 'write'));

-- A reserved built-in transport, not issuable by a REST/MCP participant or by participant_add.
ALTER TABLE stu_team_bridge_agents DROP CONSTRAINT IF EXISTS chk_team_bridge_agent_kind;
ALTER TABLE stu_team_bridge_agents ADD CONSTRAINT chk_team_bridge_agent_kind CHECK (
  (kind = 'person' AND role = 'owner' AND transport = 'session' AND is_test = 0)
  OR (kind = 'tci' AND role = 'member' AND transport IN ('mcp', 'rest', 'internal', 'test'))
  OR (kind = 'tci' AND role = 'member' AND transport = 'mara' AND is_test = 0));
ALTER TABLE stu_team_bridge_agents ADD COLUMN IF NOT EXISTS mara_slot TINYINT AS (CASE WHEN transport = 'mara' THEN 1 ELSE NULL END) PERSISTENT;
CREATE UNIQUE INDEX IF NOT EXISTS uq_team_bridge_agent_mara ON stu_team_bridge_agents (user_id, mara_slot);

INSERT INTO stu_schema_migrations (version) VALUES ('080_team_bridge_group_chat') ON DUPLICATE KEY UPDATE applied_at=applied_at;
