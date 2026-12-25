-- Documents & E-Signature (feature module "documents"): reusable templates, documents sent to a client for an
-- online signature, and the per-organization number sequence (DOC-0001) incremented under a row lock.
-- documents.body is "Markdown-lite" text (never raw HTML). While a document is a draft it may contain {{placeholders}};
-- they are merged when it is sent, the merged body is frozen and content_hash = SHA-256 of exactly that body.
-- signature_path points to a PNG under storage/uploads (outside the web root), served only by permission-checked routes.

CREATE TABLE IF NOT EXISTS document_sequences (
  organization_id INT UNSIGNED NOT NULL PRIMARY KEY,
  last_number INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL,
  CONSTRAINT fk_docseq_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  category VARCHAR(80) NULL,
  body MEDIUMTEXT NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_document_templates_org (organization_id, name),
  CONSTRAINT fk_doctpl_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_doctpl_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  number VARCHAR(40) NOT NULL,
  title VARCHAR(190) NOT NULL,
  body MEDIUMTEXT NOT NULL,
  template_id INT UNSIGNED NULL,
  customer_id INT UNSIGNED NULL,
  contact_id INT UNSIGNED NULL,
  company_id INT UNSIGNED NULL,
  deal_id INT UNSIGNED NULL,
  owner_id INT UNSIGNED NULL,
  status ENUM('draft','sent','viewed','signed','declined','void') NOT NULL DEFAULT 'draft',
  public_token VARCHAR(64) NOT NULL,
  signer_name VARCHAR(120) NULL,
  signer_email VARCHAR(190) NULL,
  sent_at DATETIME NULL,
  viewed_at DATETIME NULL,
  signed_at DATETIME NULL,
  declined_at DATETIME NULL,
  decline_reason VARCHAR(1000) NULL,
  expires_at DATETIME NULL,
  signature_path VARCHAR(255) NULL,
  signature_name_typed VARCHAR(120) NULL,
  signature_method ENUM('draw','type') NULL,
  signer_ip VARCHAR(45) NULL,
  signer_user_agent VARCHAR(255) NULL,
  content_hash CHAR(64) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_documents_number (organization_id, number),
  UNIQUE KEY uq_documents_token (public_token),
  KEY idx_documents_list (organization_id, status, deleted_at),
  KEY idx_documents_owner (organization_id, owner_id),
  KEY idx_documents_customer (organization_id, customer_id),
  KEY idx_documents_deal (organization_id, deal_id),
  CONSTRAINT fk_doc_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_doc_template FOREIGN KEY (template_id) REFERENCES document_templates(id) ON DELETE SET NULL,
  CONSTRAINT fk_doc_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
  CONSTRAINT fk_doc_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_doc_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE SET NULL,
  CONSTRAINT fk_doc_deal FOREIGN KEY (deal_id) REFERENCES deals(id) ON DELETE SET NULL,
  CONSTRAINT fk_doc_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_doc_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
