SET NAMES utf8mb4;

-- Remember deliberate local context choices per account and logical Core.
-- Existing active choices are seeded lazily on the first Core switch/save.
-- No model-family default, automatic maximum or cross-account preference.
CREATE TABLE IF NOT EXISTS stu_user_core_contexts (
  user_id BIGINT UNSIGNED NOT NULL,
  core_name VARCHAR(167) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  num_ctx INT UNSIGNED NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, core_name),
  CONSTRAINT fk_core_context_user FOREIGN KEY (user_id)
    REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('068_core_context_preferences')
ON DUPLICATE KEY UPDATE applied_at=applied_at;
