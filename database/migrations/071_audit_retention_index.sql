SET NAMES utf8mb4;

-- Index only: upgrades must not select a retention policy or remove existing records.
CREATE INDEX IF NOT EXISTS idx_admin_audit_retention ON stu_admin_audit (created_at,id);
INSERT INTO stu_schema_migrations (version) VALUES ('071_audit_retention_index')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
