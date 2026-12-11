SET NAMES utf8mb4;

-- Unix seconds: independent of the database or PHP timezone.
ALTER TABLE stu_users ADD COLUMN IF NOT EXISTS guest_last_active_ts BIGINT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE stu_users ADD INDEX IF NOT EXISTS idx_guest_retention (is_guest, guest_last_active_ts);

-- Preserve the latest activity already recorded before installing the new policy.
UPDATE stu_users u
LEFT JOIN (SELECT user_id, MAX(last_seen_at) AS last_seen_at FROM stu_auth_sessions GROUP BY user_id) a ON a.user_id=u.id
SET u.guest_last_active_ts=UNIX_TIMESTAMP(GREATEST(u.created_at,
  COALESCE(a.last_seen_at,u.created_at),COALESCE(u.last_chat_counted_at,u.created_at)))
WHERE u.is_guest=1 AND u.guest_last_active_ts=0;

INSERT INTO stu_schema_migrations (version) VALUES ('069_guest_retention')
ON DUPLICATE KEY UPDATE applied_at=applied_at;
