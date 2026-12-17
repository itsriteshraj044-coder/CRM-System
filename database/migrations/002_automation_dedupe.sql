-- Prevents time-based workflows (not-contacted, follow-up due, overdue task) from firing twice for the same occurrence.
ALTER TABLE automation_logs ADD COLUMN dedupe_key VARCHAR(120) NULL AFTER subject_id;
ALTER TABLE automation_logs ADD UNIQUE KEY uq_automation_dedupe (workflow_id, dedupe_key);
