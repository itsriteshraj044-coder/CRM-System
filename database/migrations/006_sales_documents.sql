-- Quotes & Invoices (feature module "sales_docs"): documents, their line items, recorded payments and the
-- per-organization number sequences (QT-0001 / INV-0001) that are incremented under a row lock.
-- converted_from_id / converted_invoice_id link a quote and its invoice inside one organization; they are kept
-- without a self-referencing FK so deleting an organization cascades cleanly (the app maintains them).

CREATE TABLE IF NOT EXISTS sales_document_sequences (
  organization_id INT UNSIGNED NOT NULL,
  type ENUM('quote','invoice') NOT NULL,
  last_number INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (organization_id, type),
  CONSTRAINT fk_sdseq_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sales_documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  type ENUM('quote','invoice') NOT NULL,
  number VARCHAR(40) NOT NULL,
  status ENUM('draft','sent','accepted','declined','converted','partially_paid','paid','void') NOT NULL DEFAULT 'draft',
  customer_id INT UNSIGNED NULL,
  contact_id INT UNSIGNED NULL,
  company_id INT UNSIGNED NULL,
  deal_id INT UNSIGNED NULL,
  owner_id INT UNSIGNED NULL,
  issue_date DATE NOT NULL,
  due_date DATE NULL,
  valid_until DATE NULL,
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  subtotal DECIMAL(16,2) NOT NULL DEFAULT 0,
  discount_total DECIMAL(16,2) NOT NULL DEFAULT 0,
  tax_total DECIMAL(16,2) NOT NULL DEFAULT 0,
  total DECIMAL(16,2) NOT NULL DEFAULT 0,
  amount_paid DECIMAL(16,2) NOT NULL DEFAULT 0,
  notes TEXT NULL,
  terms TEXT NULL,
  public_token VARCHAR(64) NOT NULL,
  sent_at DATETIME NULL,
  viewed_at DATETIME NULL,
  accepted_at DATETIME NULL,
  declined_at DATETIME NULL,
  response_note VARCHAR(1000) NULL,
  converted_from_id INT UNSIGNED NULL,
  converted_invoice_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_sales_documents_number (organization_id, type, number),
  UNIQUE KEY uq_sales_documents_token (public_token),
  KEY idx_sales_documents_list (organization_id, type, status, deleted_at),
  KEY idx_sales_documents_owner (organization_id, owner_id),
  KEY idx_sales_documents_customer (organization_id, customer_id),
  KEY idx_sales_documents_deal (organization_id, deal_id),
  KEY idx_sales_documents_due (organization_id, type, due_date),
  KEY idx_sales_documents_from (converted_from_id),
  CONSTRAINT fk_sd_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_sd_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
  CONSTRAINT fk_sd_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_sd_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE SET NULL,
  CONSTRAINT fk_sd_deal FOREIGN KEY (deal_id) REFERENCES deals(id) ON DELETE SET NULL,
  CONSTRAINT fk_sd_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_sd_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sales_document_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  document_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NULL,
  description VARCHAR(1000) NOT NULL,
  quantity DECIMAL(14,3) NOT NULL DEFAULT 1,
  unit_price DECIMAL(16,2) NOT NULL DEFAULT 0,
  discount_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
  tax_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
  line_total DECIMAL(16,2) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  KEY idx_sdi_document (document_id, sort_order),
  KEY idx_sdi_org (organization_id),
  CONSTRAINT fk_sdi_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_sdi_document FOREIGN KEY (document_id) REFERENCES sales_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_sdi_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  document_id INT UNSIGNED NOT NULL,
  amount DECIMAL(16,2) NOT NULL,
  paid_at DATE NOT NULL,
  method VARCHAR(40) NULL,
  reference VARCHAR(190) NULL,
  notes VARCHAR(1000) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_payments_document (document_id),
  KEY idx_payments_org_date (organization_id, paid_at),
  CONSTRAINT fk_payments_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_payments_document FOREIGN KEY (document_id) REFERENCES sales_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_payments_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
