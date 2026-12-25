-- Sales Targets: one monthly target per employee per metric. Achievement is computed live from deals,
-- leads and activities, so only the target itself is stored.
CREATE TABLE IF NOT EXISTS sales_targets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  period_month DATE NOT NULL,
  metric ENUM('revenue','deals_won','leads_converted','activities') NOT NULL,
  target_value DECIMAL(16,2) NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_sales_targets (organization_id, user_id, period_month, metric),
  KEY idx_sales_targets_period (organization_id, period_month),
  KEY idx_sales_targets_user (user_id),
  CONSTRAINT fk_sales_targets_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_sales_targets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_sales_targets_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
