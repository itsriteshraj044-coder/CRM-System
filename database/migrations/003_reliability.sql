-- When a queued automation step was claimed, so jobs orphaned by a crashed worker can be recovered.
ALTER TABLE automation_queue ADD COLUMN started_at DATETIME NULL AFTER attempts;
-- Last time the lead-form list of a page was refreshed by reconciliation.
ALTER TABLE meta_pages ADD COLUMN forms_synced_at DATETIME NULL AFTER last_synced_at;
