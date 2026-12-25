-- Customer Portal (feature module "portal"): single-use magic sign-in links for clients.
-- Only a SHA-256 hash of the emailed token is stored; a link is valid for 30 minutes and can be used once.

CREATE TABLE IF NOT EXISTS portal_login_tokens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  email VARCHAR(190) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_portal_login_tokens_hash (token_hash),
  KEY idx_portal_login_tokens_email (organization_id, email),
  KEY idx_portal_login_tokens_expires (expires_at),
  CONSTRAINT fk_portal_login_tokens_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
