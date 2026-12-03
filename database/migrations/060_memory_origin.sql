SET NAMES utf8mb4;

-- CoreAI 0.8.52: where a memory comes from.
--   source_kind: 'chat' (Mara noted it in a conversation), 'manual' (entered under Settings > Memory),
--   'admin' (Admin Core > Memory). Entries from before 0.8.52 keep NULL: their origin is unknown.
--   source_session_id: the console chat it came from (or was last confirmed in). No foreign key on
--   purpose: a chat deleted without its memories leaves them in place, like a branch keeps its source.
ALTER TABLE ember_memories
  ADD COLUMN IF NOT EXISTS source_kind VARCHAR(16) NULL AFTER character_id,
  ADD COLUMN IF NOT EXISTS source_session_id VARCHAR(40) NULL AFTER source_kind,
  ADD INDEX IF NOT EXISTS idx_memory_source_session (source_session_id);

INSERT INTO stu_schema_migrations (version) VALUES ('060_memory_origin')
ON DUPLICATE KEY UPDATE applied_at=applied_at;
