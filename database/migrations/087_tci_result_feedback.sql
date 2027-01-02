SET NAMES utf8mb4;

-- Feedback is attached to the existing owned result receipt, not a second chat.
-- Old indexed results remain readable and can receive feedback without reprocessing.
ALTER TABLE stu_personal_tci_updates
  MODIFY COLUMN kind ENUM('feed','idea','goal','result') NOT NULL,
  ADD COLUMN IF NOT EXISTS action_kind VARCHAR(16) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS feedback ENUM('','interested','dismissed','resolved') NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS feedback_at DATETIME NULL,
  ADD KEY IF NOT EXISTS idx_tci_updates_feedback (user_id,tci_id,feedback_at);

INSERT INTO stu_schema_migrations (version) VALUES ('087_tci_result_feedback')
  ON DUPLICATE KEY UPDATE applied_at=applied_at;
