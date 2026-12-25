-- Unified Inbox: one conversation thread per (organization, channel, counterpart address).
-- message_logs rows (outbound email / WhatsApp / SMS and inbound WhatsApp) are attached to a thread via thread_id
-- (0 = examined and deliberately not threaded, e.g. platform mail or notification emails to staff).

CREATE TABLE IF NOT EXISTS inbox_threads (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  channel ENUM('email','whatsapp','sms') NOT NULL,
  address VARCHAR(190) NOT NULL COMMENT 'email lowercased / phone as E.164 digits without +',
  display_name VARCHAR(190) NULL,
  related_type ENUM('lead','contact','customer') NULL,
  related_id INT UNSIGNED NULL,
  assigned_to INT UNSIGNED NULL,
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  unread_count INT UNSIGNED NOT NULL DEFAULT 0,
  message_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_message_at DATETIME NULL,
  last_direction ENUM('outbound','inbound') NULL,
  last_preview VARCHAR(255) NULL,
  last_inbound_at DATETIME NULL,
  closed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_inbox_threads (organization_id, channel, address),
  KEY idx_inbox_threads_list (organization_id, status, last_message_at),
  KEY idx_inbox_threads_related (organization_id, related_type, related_id),
  KEY idx_inbox_threads_assignee (organization_id, assigned_to),
  CONSTRAINT fk_inbox_threads_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_inbox_threads_assignee FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE message_logs
  MODIFY COLUMN status ENUM('queued','sent','failed','delivered','read','received') NOT NULL DEFAULT 'queued',
  ADD COLUMN thread_id INT UNSIGNED NULL AFTER related_id,
  ADD KEY idx_message_logs_thread (thread_id, id),
  ADD KEY idx_message_logs_provider (provider_message_id);
