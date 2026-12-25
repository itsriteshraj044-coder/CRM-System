-- Online Payments (feature module "online_payments"): per-organization Razorpay / Stripe credentials and the
-- checkout attempts started from an invoice's public share page.
-- payment_gateways.config holds AES-256-GCM encrypted JSON (App\Core\Crypto); webhook_key is the unguessable
-- per-organization path segment of the webhook URL, used to find the organization (and its secret) before the
-- signature is verified. payment_attempts.payment_id points at the `payments` row once the money is recorded; the
-- UNIQUE keys make recording idempotent (one payments row per gateway order / payment).

CREATE TABLE IF NOT EXISTS payment_gateways (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  gateway ENUM('razorpay','stripe') NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  config MEDIUMTEXT NULL COMMENT 'AES-256-GCM encrypted JSON',
  webhook_key VARCHAR(64) NOT NULL,
  last_webhook_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_payment_gateways_org (organization_id, gateway),
  UNIQUE KEY uq_payment_gateways_webhook (webhook_key),
  CONSTRAINT fk_payment_gateways_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_attempts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  document_id INT UNSIGNED NOT NULL,
  gateway ENUM('razorpay','stripe') NOT NULL,
  gateway_order_id VARCHAR(190) NOT NULL COMMENT 'Razorpay order id / Stripe Checkout Session id',
  amount DECIMAL(16,2) NOT NULL,
  currency CHAR(3) NOT NULL,
  status ENUM('created','paid','failed','expired') NOT NULL DEFAULT 'created',
  gateway_payment_id VARCHAR(190) NULL,
  payment_id INT UNSIGNED NULL,
  raw JSON NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_payment_attempts_order (gateway_order_id),
  UNIQUE KEY uq_payment_attempts_gw_payment (gateway, gateway_payment_id),
  UNIQUE KEY uq_payment_attempts_payment (payment_id),
  KEY idx_payment_attempts_doc (organization_id, document_id, status),
  CONSTRAINT fk_payment_attempts_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_payment_attempts_doc FOREIGN KEY (document_id) REFERENCES sales_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_payment_attempts_payment FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
