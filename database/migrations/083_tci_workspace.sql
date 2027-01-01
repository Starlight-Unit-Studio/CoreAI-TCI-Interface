SET NAMES utf8mb4;

-- A private index of actual published background messages, not a second chat.
CREATE TABLE IF NOT EXISTS stu_personal_tci_updates (
  message_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  tci_id VARCHAR(40) NOT NULL,
  session_id VARCHAR(40) NOT NULL,
  kind ENUM('feed','idea') NOT NULL,
  title VARCHAR(2000) NOT NULL,
  sources_json LONGTEXT NULL,
  PRIMARY KEY (message_id),
  KEY idx_tci_updates_owner (user_id,tci_id,kind,message_id),
  CONSTRAINT fk_tci_updates_message FOREIGN KEY (message_id) REFERENCES stu_chat_messages(id) ON DELETE CASCADE,
  CONSTRAINT fk_tci_updates_tci FOREIGN KEY (tci_id) REFERENCES stu_personal_tcis(id) ON DELETE CASCADE,
  CONSTRAINT fk_tci_updates_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stu_personal_tci_goals (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  tci_id VARCHAR(40) NOT NULL,
  title VARCHAR(200) NOT NULL,
  note TEXT NOT NULL,
  category ENUM('health','relationships','finance','career','interests','productivity','other') NOT NULL,
  completed TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_tci_goals_owner (user_id,tci_id,completed,id),
  CONSTRAINT fk_tci_goals_tci FOREIGN KEY (tci_id) REFERENCES stu_personal_tcis(id) ON DELETE CASCADE,
  CONSTRAINT fk_tci_goals_user FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO stu_schema_migrations (version) VALUES ('083_tci_workspace')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
