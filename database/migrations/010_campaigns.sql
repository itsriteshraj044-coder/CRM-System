-- Campaigns & message templates: reusable templates, bulk campaigns to a filtered audience of leads / contacts /
-- customers, a per-campaign recipient snapshot (taken when sending starts) and the marketing opt-out list.

CREATE TABLE IF NOT EXISTS message_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  channel ENUM('email','whatsapp','sms') NOT NULL DEFAULT 'email',
  subject VARCHAR(255) NULL,
  body TEXT NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_message_templates_org (organization_id, channel),
  CONSTRAINT fk_message_templates_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_message_templates_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaigns (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  channel ENUM('email','whatsapp','sms') NOT NULL DEFAULT 'email',
  template_id INT UNSIGNED NULL,
  subject VARCHAR(255) NULL,
  body TEXT NOT NULL,
  audience JSON NULL,
  status ENUM('draft','scheduled','sending','sent','cancelled','failed') NOT NULL DEFAULT 'draft',
  scheduled_at DATETIME NULL,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  total_recipients INT UNSIGNED NOT NULL DEFAULT 0,
  sent_count INT UNSIGNED NOT NULL DEFAULT 0,
  failed_count INT UNSIGNED NOT NULL DEFAULT 0,
  skipped_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL,
  sent_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  KEY idx_campaigns_org (organization_id, deleted_at, status),
  KEY idx_campaigns_due (status, scheduled_at),
  CONSTRAINT fk_campaigns_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_campaigns_template FOREIGN KEY (template_id) REFERENCES message_templates(id) ON DELETE SET NULL,
  CONSTRAINT fk_campaigns_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_campaigns_sender FOREIGN KEY (sent_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_recipients (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  campaign_id INT UNSIGNED NOT NULL,
  entity_type ENUM('lead','contact','customer') NOT NULL,
  entity_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NULL,
  address VARCHAR(190) NULL,
  vars JSON NULL,
  status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  error VARCHAR(500) NULL,
  claim_token CHAR(32) NULL,
  claimed_at DATETIME NULL,
  sent_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_campaign_recipient (campaign_id, entity_type, entity_id),
  KEY idx_campaign_recipients_status (campaign_id, status),
  KEY idx_campaign_recipients_claim (claim_token),
  KEY idx_campaign_recipients_org (organization_id),
  CONSTRAINT fk_campaign_recipients_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_campaign_recipients_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS marketing_unsubscribes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  channel ENUM('email','whatsapp','sms') NOT NULL,
  address VARCHAR(190) NOT NULL,
  source VARCHAR(40) NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_marketing_unsubscribes (organization_id, channel, address),
  CONSTRAINT fk_marketing_unsubscribes_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
