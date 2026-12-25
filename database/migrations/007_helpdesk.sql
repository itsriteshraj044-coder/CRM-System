-- Helpdesk / support tickets: tickets, their conversation (public replies + internal notes)
-- and a per-organization counter that hands out ticket numbers (TK-0001, TK-0002 ...) without races.

CREATE TABLE IF NOT EXISTS ticket_counters (
  organization_id INT UNSIGNED NOT NULL PRIMARY KEY,
  last_number INT UNSIGNED NOT NULL DEFAULT 0,
  CONSTRAINT fk_ticket_counters_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tickets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  number VARCHAR(20) NOT NULL,
  subject VARCHAR(190) NOT NULL,
  description TEXT NULL,
  contact_id INT UNSIGNED NULL,
  customer_id INT UNSIGNED NULL,
  company_id INT UNSIGNED NULL,
  requester_name VARCHAR(190) NULL,
  requester_email VARCHAR(190) NULL,
  priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  status ENUM('open','pending','on_hold','resolved','closed') NOT NULL DEFAULT 'open',
  category VARCHAR(80) NULL,
  channel ENUM('email','phone','web','whatsapp','chat','other') NOT NULL DEFAULT 'web',
  assigned_to INT UNSIGNED NULL,
  team_id INT UNSIGNED NULL,
  due_at DATETIME NULL,
  first_response_at DATETIME NULL,
  resolved_at DATETIME NULL,
  closed_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_tickets_number (organization_id, number),
  KEY idx_tickets_status (organization_id, status),
  KEY idx_tickets_assignee (organization_id, assigned_to),
  KEY idx_tickets_due (organization_id, due_at),
  KEY idx_tickets_contact (organization_id, contact_id),
  KEY idx_tickets_customer (organization_id, customer_id),
  CONSTRAINT fk_tickets_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_tickets_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_tickets_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
  CONSTRAINT fk_tickets_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE SET NULL,
  CONSTRAINT fk_tickets_assignee FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_tickets_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE SET NULL,
  CONSTRAINT fk_tickets_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_replies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  ticket_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  body TEXT NOT NULL,
  is_internal TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY idx_ticket_replies_ticket (organization_id, ticket_id, id),
  CONSTRAINT fk_ticket_replies_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_ticket_replies_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
  CONSTRAINT fk_ticket_replies_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
