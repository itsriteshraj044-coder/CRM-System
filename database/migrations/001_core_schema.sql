-- =====================================================================
-- NexaCRM core schema (MySQL 5.7+ / MariaDB 10.4+, InnoDB, utf8mb4)
-- Every tenant-owned table carries organization_id with an index and FK.
-- =====================================================================

CREATE TABLE IF NOT EXISTS super_admins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  password VARCHAR(255) NOT NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  auth_version INT UNSIGNED NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_super_admins_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_settings (
  `key` VARCHAR(120) NOT NULL PRIMARY KEY,
  `value` MEDIUMTEXT NULL,
  is_encrypted TINYINT(1) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plans (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(120) NOT NULL,
  description VARCHAR(500) NULL,
  price_monthly DECIMAL(12,2) NOT NULL DEFAULT 0,
  price_yearly DECIMAL(12,2) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  trial_days SMALLINT UNSIGNED NOT NULL DEFAULT 14,
  max_users INT UNSIGNED NULL COMMENT 'NULL = unlimited',
  max_leads INT UNSIGNED NULL,
  max_storage_mb INT UNSIGNED NULL,
  max_meta_pages INT UNSIGNED NULL,
  max_workflows INT UNSIGNED NULL,
  max_pipelines INT UNSIGNED NULL,
  modules JSON NULL,
  features JSON NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_public TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_plans_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS industry_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(120) NOT NULL,
  description VARCHAR(500) NULL,
  icon VARCHAR(60) NULL,
  config JSON NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_industry_templates_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS organizations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(190) NOT NULL,
  slug VARCHAR(120) NOT NULL,
  industry_template_id INT UNSIGNED NULL,
  plan_id INT UNSIGNED NULL,
  status ENUM('trial','active','suspended','cancelled') NOT NULL DEFAULT 'trial',
  suspended_reason VARCHAR(255) NULL,
  email VARCHAR(190) NULL,
  phone VARCHAR(40) NULL,
  website VARCHAR(255) NULL,
  address VARCHAR(500) NULL,
  country VARCHAR(80) NULL,
  timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  date_format VARCHAR(20) NOT NULL DEFAULT 'M d, Y',
  logo_path VARCHAR(255) NULL,
  favicon_path VARCHAR(255) NULL,
  primary_color CHAR(7) NULL,
  custom_crm_name VARCHAR(120) NULL,
  trial_ends_at DATETIME NULL,
  owner_user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_organizations_slug (slug),
  KEY idx_organizations_status (status),
  CONSTRAINT fk_org_template FOREIGN KEY (industry_template_id) REFERENCES industry_templates(id) ON DELETE SET NULL,
  CONSTRAINT fk_org_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS organization_settings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  `key` VARCHAR(120) NOT NULL,
  `value` MEDIUMTEXT NULL,
  is_encrypted TINYINT(1) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_org_settings (organization_id, `key`),
  CONSTRAINT fk_org_settings_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS organization_modules (
  organization_id INT UNSIGNED NOT NULL,
  module VARCHAR(60) NOT NULL,
  is_enabled TINYINT(1) NOT NULL,
  PRIMARY KEY (organization_id, module),
  CONSTRAINT fk_org_modules_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscriptions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  plan_id INT UNSIGNED NULL,
  billing_cycle ENUM('monthly','yearly') NOT NULL DEFAULT 'monthly',
  status ENUM('trialing','active','past_due','expired','cancelled') NOT NULL DEFAULT 'trialing',
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  trial_ends_at DATETIME NULL,
  current_period_start DATETIME NULL,
  current_period_end DATETIME NULL,
  cancelled_at DATETIME NULL,
  notes VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_subscriptions_org (organization_id, status),
  CONSTRAINT fk_subscriptions_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_subscriptions_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  subscription_id INT UNSIGNED NULL,
  number VARCHAR(40) NOT NULL,
  description VARCHAR(255) NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  tax DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  status ENUM('draft','open','paid','void') NOT NULL DEFAULT 'open',
  period_start DATETIME NULL,
  period_end DATETIME NULL,
  due_at DATETIME NULL,
  paid_at DATETIME NULL,
  payment_method VARCHAR(60) NULL,
  payment_reference VARCHAR(190) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_invoices_number (number),
  KEY idx_invoices_org (organization_id, status),
  CONSTRAINT fk_invoices_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_invoices_sub FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- RBAC
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS permissions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  module VARCHAR(60) NOT NULL,
  action VARCHAR(30) NOT NULL,
  `key` VARCHAR(100) NOT NULL,
  label VARCHAR(150) NOT NULL,
  UNIQUE KEY uq_permissions_key (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS roles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(120) NOT NULL,
  description VARCHAR(255) NULL,
  data_scope ENUM('own','team','all') NOT NULL DEFAULT 'own',
  is_admin TINYINT(1) NOT NULL DEFAULT 0,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_roles_slug (organization_id, slug),
  CONSTRAINT fk_roles_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id INT UNSIGNED NOT NULL,
  permission_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_rp_perm FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teams (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  description VARCHAR(255) NULL,
  manager_user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_teams_org (organization_id),
  CONSTRAINT fk_teams_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  role_id INT UNSIGNED NULL,
  team_id INT UNSIGNED NULL,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  password VARCHAR(255) NOT NULL,
  phone VARCHAR(40) NULL,
  job_title VARCHAR(120) NULL,
  avatar_path VARCHAR(255) NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  is_owner TINYINT(1) NOT NULL DEFAULT 0,
  auth_version INT UNSIGNED NOT NULL DEFAULT 1,
  preferences JSON NULL,
  calendar_token VARCHAR(64) NULL,
  last_login_at DATETIME NULL,
  last_assigned_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_calendar_token (calendar_token),
  KEY idx_users_org (organization_id, status),
  KEY idx_users_team (team_id),
  CONSTRAINT fk_users_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE SET NULL,
  CONSTRAINT fk_users_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE teams ADD CONSTRAINT fk_teams_manager FOREIGN KEY (manager_user_id) REFERENCES users(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS password_resets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  guard ENUM('user','admin') NOT NULL DEFAULT 'user',
  email VARCHAR(190) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_password_resets_email (guard, email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_keys (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  key_prefix VARCHAR(16) NOT NULL,
  key_hash CHAR(64) NOT NULL,
  last_used_at DATETIME NULL,
  expires_at DATETIME NULL,
  revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_api_keys_hash (key_hash),
  KEY idx_api_keys_org (organization_id),
  CONSTRAINT fk_api_keys_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_api_keys_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  `key` CHAR(64) NOT NULL PRIMARY KEY,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  reset_at INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- CRM configuration
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lead_sources (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(120) NOT NULL,
  color CHAR(7) NOT NULL DEFAULT '#64748b',
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_lead_sources (organization_id, slug),
  CONSTRAINT fk_lead_sources_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_statuses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(120) NOT NULL,
  color CHAR(7) NOT NULL DEFAULT '#64748b',
  sort_order INT NOT NULL DEFAULT 0,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  is_won TINYINT(1) NOT NULL DEFAULT 0,
  is_lost TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_lead_statuses (organization_id, slug),
  CONSTRAINT fk_lead_statuses_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom fields for every entity (lead, contact, company, customer, deal).
-- (Covers the "lead_custom_fields" requirement; entity='lead' rows are lead custom fields.)
CREATE TABLE IF NOT EXISTS custom_fields (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  entity ENUM('lead','contact','company','customer','deal') NOT NULL,
  label VARCHAR(120) NOT NULL,
  field_key VARCHAR(80) NOT NULL,
  type ENUM('text','textarea','number','currency','email','phone','date','select','multiselect','checkbox','url') NOT NULL DEFAULT 'text',
  options JSON NULL,
  placeholder VARCHAR(190) NULL,
  is_required TINYINT(1) NOT NULL DEFAULT 0,
  show_in_list TINYINT(1) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_custom_fields (organization_id, entity, field_key),
  CONSTRAINT fk_custom_fields_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  sku VARCHAR(80) NULL,
  category VARCHAR(120) NULL,
  price DECIMAL(14,2) NULL,
  description TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_products_org (organization_id, is_active),
  CONSTRAINT fk_products_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pipelines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_pipelines_org (organization_id),
  CONSTRAINT fk_pipelines_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pipeline_stages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  pipeline_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  probability TINYINT UNSIGNED NOT NULL DEFAULT 0,
  color CHAR(7) NOT NULL DEFAULT '#6366f1',
  sort_order INT NOT NULL DEFAULT 0,
  is_won TINYINT(1) NOT NULL DEFAULT 0,
  is_lost TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_stages_pipeline (organization_id, pipeline_id, sort_order),
  CONSTRAINT fk_stages_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_stages_pipeline FOREIGN KEY (pipeline_id) REFERENCES pipelines(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Core CRM records
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS companies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  industry VARCHAR(120) NULL,
  website VARCHAR(255) NULL,
  email VARCHAR(190) NULL,
  phone VARCHAR(40) NULL,
  address VARCHAR(500) NULL,
  city VARCHAR(120) NULL,
  state VARCHAR(120) NULL,
  country VARCHAR(120) NULL,
  postal_code VARCHAR(20) NULL,
  employees INT UNSIGNED NULL,
  annual_revenue DECIMAL(16,2) NULL,
  owner_id INT UNSIGNED NULL,
  custom JSON NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  KEY idx_companies_org (organization_id, deleted_at),
  KEY idx_companies_name (organization_id, name),
  CONSTRAINT fk_companies_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_companies_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contacts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  company_id INT UNSIGNED NULL,
  first_name VARCHAR(120) NOT NULL,
  last_name VARCHAR(120) NULL,
  email VARCHAR(190) NULL,
  phone VARCHAR(40) NULL,
  mobile VARCHAR(40) NULL,
  job_title VARCHAR(120) NULL,
  category VARCHAR(80) NULL,
  address VARCHAR(500) NULL,
  city VARCHAR(120) NULL,
  state VARCHAR(120) NULL,
  country VARCHAR(120) NULL,
  postal_code VARCHAR(20) NULL,
  owner_id INT UNSIGNED NULL,
  source_id INT UNSIGNED NULL,
  consent_marketing TINYINT(1) NOT NULL DEFAULT 0,
  consent_at DATETIME NULL,
  custom JSON NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  KEY idx_contacts_org (organization_id, deleted_at),
  KEY idx_contacts_email (organization_id, email),
  KEY idx_contacts_phone (organization_id, phone),
  KEY idx_contacts_company (company_id),
  CONSTRAINT fk_contacts_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_contacts_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE SET NULL,
  CONSTRAINT fk_contacts_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  contact_id INT UNSIGNED NULL,
  company_id INT UNSIGNED NULL,
  type ENUM('individual','company') NOT NULL DEFAULT 'individual',
  name VARCHAR(190) NOT NULL,
  email VARCHAR(190) NULL,
  phone VARCHAR(40) NULL,
  category VARCHAR(80) NULL,
  status ENUM('active','inactive','churned') NOT NULL DEFAULT 'active',
  lifetime_value DECIMAL(16,2) NOT NULL DEFAULT 0,
  customer_since DATE NULL,
  owner_id INT UNSIGNED NULL,
  lead_id INT UNSIGNED NULL,
  custom JSON NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  KEY idx_customers_org (organization_id, deleted_at),
  KEY idx_customers_email (organization_id, email),
  CONSTRAINT fk_customers_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_customers_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_customers_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE SET NULL,
  CONSTRAINT fk_customers_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leads (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  first_name VARCHAR(120) NULL,
  last_name VARCHAR(120) NULL,
  full_name VARCHAR(190) NOT NULL,
  email VARCHAR(190) NULL,
  phone VARCHAR(40) NULL,
  company_name VARCHAR(190) NULL,
  job_title VARCHAR(120) NULL,
  address VARCHAR(500) NULL,
  city VARCHAR(120) NULL,
  state VARCHAR(120) NULL,
  country VARCHAR(120) NULL,
  postal_code VARCHAR(20) NULL,
  source_id INT UNSIGNED NULL,
  status_id INT UNSIGNED NULL,
  product_id INT UNSIGNED NULL,
  owner_id INT UNSIGNED NULL,
  team_id INT UNSIGNED NULL,
  priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  score SMALLINT NOT NULL DEFAULT 0,
  value DECIMAL(16,2) NULL,
  description TEXT NULL,
  custom JSON NULL,
  -- Meta Lead Ads attribution
  meta_lead_id VARCHAR(64) NULL,
  meta_form_id VARCHAR(64) NULL,
  meta_page_id VARCHAR(64) NULL,
  meta_ad_id VARCHAR(64) NULL,
  meta_ad_name VARCHAR(255) NULL,
  meta_adset_id VARCHAR(64) NULL,
  meta_adset_name VARCHAR(255) NULL,
  meta_campaign_id VARCHAR(64) NULL,
  meta_campaign_name VARCHAR(255) NULL,
  meta_platform VARCHAR(20) NULL,
  meta_created_time DATETIME NULL,
  meta_answers JSON NULL,
  utm_source VARCHAR(120) NULL,
  utm_medium VARCHAR(120) NULL,
  utm_campaign VARCHAR(190) NULL,
  -- Consent / GDPR
  consent_marketing TINYINT(1) NOT NULL DEFAULT 0,
  consent_at DATETIME NULL,
  consent_source VARCHAR(120) NULL,
  -- Lifecycle
  last_contacted_at DATETIME NULL,
  next_follow_up_at DATETIME NULL,
  assigned_at DATETIME NULL,
  converted_at DATETIME NULL,
  contact_id INT UNSIGNED NULL,
  customer_id INT UNSIGNED NULL,
  deal_id INT UNSIGNED NULL,
  lost_reason VARCHAR(255) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_leads_meta (organization_id, meta_lead_id),
  KEY idx_leads_org_created (organization_id, deleted_at, created_at),
  KEY idx_leads_status (organization_id, status_id),
  KEY idx_leads_owner (organization_id, owner_id),
  KEY idx_leads_source (organization_id, source_id),
  KEY idx_leads_email (organization_id, email),
  KEY idx_leads_phone (organization_id, phone),
  KEY idx_leads_followup (organization_id, next_follow_up_at),
  KEY idx_leads_campaign (organization_id, meta_campaign_id),
  KEY idx_leads_form (organization_id, meta_form_id),
  CONSTRAINT fk_leads_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_leads_source FOREIGN KEY (source_id) REFERENCES lead_sources(id) ON DELETE SET NULL,
  CONSTRAINT fk_leads_status FOREIGN KEY (status_id) REFERENCES lead_statuses(id) ON DELETE SET NULL,
  CONSTRAINT fk_leads_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL,
  CONSTRAINT fk_leads_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_leads_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE SET NULL,
  CONSTRAINT fk_leads_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_leads_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS deals (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  pipeline_id INT UNSIGNED NOT NULL,
  stage_id INT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  value DECIMAL(16,2) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  probability TINYINT UNSIGNED NOT NULL DEFAULT 0,
  expected_close_date DATE NULL,
  status ENUM('open','won','lost') NOT NULL DEFAULT 'open',
  owner_id INT UNSIGNED NULL,
  lead_id INT UNSIGNED NULL,
  contact_id INT UNSIGNED NULL,
  company_id INT UNSIGNED NULL,
  customer_id INT UNSIGNED NULL,
  product_id INT UNSIGNED NULL,
  position INT NOT NULL DEFAULT 0,
  won_at DATETIME NULL,
  lost_at DATETIME NULL,
  lost_reason VARCHAR(255) NULL,
  description TEXT NULL,
  custom JSON NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  KEY idx_deals_board (organization_id, pipeline_id, stage_id, position),
  KEY idx_deals_owner (organization_id, owner_id),
  KEY idx_deals_status (organization_id, status),
  CONSTRAINT fk_deals_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_deals_pipeline FOREIGN KEY (pipeline_id) REFERENCES pipelines(id) ON DELETE CASCADE,
  CONSTRAINT fk_deals_stage FOREIGN KEY (stage_id) REFERENCES pipeline_stages(id) ON DELETE RESTRICT,
  CONSTRAINT fk_deals_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_deals_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE SET NULL,
  CONSTRAINT fk_deals_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_deals_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE SET NULL,
  CONSTRAINT fk_deals_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
  CONSTRAINT fk_deals_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE leads ADD CONSTRAINT fk_leads_deal FOREIGN KEY (deal_id) REFERENCES deals(id) ON DELETE SET NULL;
ALTER TABLE customers ADD CONSTRAINT fk_customers_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  description TEXT NULL,
  type ENUM('todo','call','email','meeting','follow_up','whatsapp') NOT NULL DEFAULT 'todo',
  priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  status ENUM('pending','in_progress','completed','cancelled') NOT NULL DEFAULT 'pending',
  due_at DATETIME NULL,
  remind_at DATETIME NULL,
  reminded_at DATETIME NULL,
  overdue_notified_at DATETIME NULL,
  assigned_to INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  related_type ENUM('lead','contact','company','customer','deal') NULL,
  related_id INT UNSIGNED NULL,
  completed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_tasks_assignee (organization_id, assigned_to, status, due_at),
  KEY idx_tasks_related (organization_id, related_type, related_id),
  KEY idx_tasks_remind (status, remind_at),
  CONSTRAINT fk_tasks_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_tasks_assignee FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_tasks_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Timeline of everything that happened to a record (calls, emails, WhatsApp, status changes...)
CREATE TABLE IF NOT EXISTS activities (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  subject_type ENUM('lead','contact','company','customer','deal') NOT NULL,
  subject_id INT UNSIGNED NOT NULL,
  type VARCHAR(40) NOT NULL,
  title VARCHAR(255) NOT NULL,
  body TEXT NULL,
  meta JSON NULL,
  created_at DATETIME NOT NULL,
  KEY idx_activities_subject (organization_id, subject_type, subject_id, created_at),
  KEY idx_activities_user (organization_id, user_id, created_at),
  KEY idx_activities_type (organization_id, type, created_at),
  CONSTRAINT fk_activities_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_activities_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  notable_type ENUM('lead','contact','company','customer','deal') NOT NULL,
  notable_id INT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  is_pinned TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_notes_notable (organization_id, notable_type, notable_id),
  CONSTRAINT fk_notes_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_notes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attachments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  attachable_type ENUM('lead','contact','company','customer','deal') NOT NULL,
  attachable_id INT UNSIGNED NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  path VARCHAR(255) NOT NULL,
  mime VARCHAR(120) NOT NULL,
  size INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_attachments_owner (organization_id, attachable_type, attachable_id),
  CONSTRAINT fk_attachments_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_attachments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Outbound message log (email / WhatsApp / SMS history)
CREATE TABLE IF NOT EXISTS message_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NULL,
  channel ENUM('email','whatsapp','sms') NOT NULL,
  direction ENUM('outbound','inbound') NOT NULL DEFAULT 'outbound',
  recipient VARCHAR(190) NOT NULL,
  subject VARCHAR(255) NULL,
  body MEDIUMTEXT NULL,
  status ENUM('queued','sent','failed','delivered','read') NOT NULL DEFAULT 'queued',
  provider_message_id VARCHAR(190) NULL,
  error VARCHAR(1000) NULL,
  related_type VARCHAR(20) NULL,
  related_id INT UNSIGNED NULL,
  user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_message_logs_org (organization_id, channel, created_at),
  KEY idx_message_logs_related (organization_id, related_type, related_id),
  CONSTRAINT fk_message_logs_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Integrations (SMTP / WhatsApp / SMS / outgoing webhooks), credentials encrypted
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS integrations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  provider VARCHAR(40) NOT NULL,
  name VARCHAR(120) NOT NULL,
  config MEDIUMTEXT NULL COMMENT 'AES-256-GCM encrypted JSON',
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('not_configured','connected','error') NOT NULL DEFAULT 'not_configured',
  last_tested_at DATETIME NULL,
  last_error VARCHAR(1000) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_integrations (organization_id, provider),
  CONSTRAINT fk_integrations_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Meta (Facebook / Instagram) Lead Ads
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS meta_accounts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  fb_user_id VARCHAR(64) NOT NULL,
  fb_user_name VARCHAR(190) NULL,
  access_token MEDIUMTEXT NOT NULL COMMENT 'encrypted long-lived user token',
  token_expires_at DATETIME NULL,
  scopes VARCHAR(1000) NULL,
  status ENUM('active','expired','revoked','error') NOT NULL DEFAULT 'active',
  last_checked_at DATETIME NULL,
  last_error VARCHAR(1000) NULL,
  connected_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_meta_accounts (organization_id, fb_user_id),
  CONSTRAINT fk_meta_accounts_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_meta_accounts_user FOREIGN KEY (connected_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_pages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  meta_account_id INT UNSIGNED NOT NULL,
  page_id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  category VARCHAR(190) NULL,
  picture_url VARCHAR(1000) NULL,
  access_token MEDIUMTEXT NOT NULL COMMENT 'encrypted page token',
  instagram_account_id VARCHAR(64) NULL,
  instagram_username VARCHAR(190) NULL,
  is_selected TINYINT(1) NOT NULL DEFAULT 0,
  is_subscribed TINYINT(1) NOT NULL DEFAULT 0,
  subscribed_at DATETIME NULL,
  status ENUM('active','error','disconnected') NOT NULL DEFAULT 'active',
  last_error VARCHAR(1000) NULL,
  last_synced_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_meta_pages (organization_id, page_id),
  KEY idx_meta_pages_page (page_id, is_selected),
  CONSTRAINT fk_meta_pages_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_meta_pages_account FOREIGN KEY (meta_account_id) REFERENCES meta_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_forms (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  meta_page_id INT UNSIGNED NOT NULL,
  form_id VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  meta_status VARCHAR(30) NULL,
  locale VARCHAR(20) NULL,
  questions JSON NULL,
  field_mapping JSON NULL COMMENT 'meta question key => crm field',
  is_enabled TINYINT(1) NOT NULL DEFAULT 1,
  default_status_id INT UNSIGNED NULL,
  default_product_id INT UNSIGNED NULL,
  assignment_rule_id INT UNSIGNED NULL,
  leads_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_lead_at DATETIME NULL,
  last_synced_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_meta_forms (organization_id, form_id),
  KEY idx_meta_forms_page (meta_page_id),
  CONSTRAINT fk_meta_forms_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_meta_forms_page FOREIGN KEY (meta_page_id) REFERENCES meta_pages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Raw webhook deliveries (platform level: the organization is resolved from page_id while processing)
CREATE TABLE IF NOT EXISTS meta_webhook_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NULL,
  object VARCHAR(40) NULL,
  field VARCHAR(40) NULL,
  page_id VARCHAR(64) NULL,
  form_id VARCHAR(64) NULL,
  leadgen_id VARCHAR(64) NULL,
  payload MEDIUMTEXT NOT NULL,
  signature_valid TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('pending','processing','processed','failed','ignored','duplicate') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NULL,
  error VARCHAR(1000) NULL,
  received_at DATETIME NOT NULL,
  processed_at DATETIME NULL,
  KEY idx_mwe_status (status, next_attempt_at),
  KEY idx_mwe_leadgen (leadgen_id),
  KEY idx_mwe_org (organization_id, received_at),
  CONSTRAINT fk_mwe_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_lead_sync_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  meta_page_id INT UNSIGNED NULL,
  meta_form_id INT UNSIGNED NULL,
  leadgen_id VARCHAR(64) NULL,
  lead_id INT UNSIGNED NULL,
  channel ENUM('webhook','reconcile','manual') NOT NULL DEFAULT 'webhook',
  status ENUM('synced','duplicate','failed','skipped') NOT NULL,
  message VARCHAR(1000) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_mlsl_org (organization_id, created_at),
  KEY idx_mlsl_status (organization_id, status),
  CONSTRAINT fk_mlsl_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global Graph API call log for health monitoring (no tokens stored)
CREATE TABLE IF NOT EXISTS meta_api_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NULL,
  method VARCHAR(10) NOT NULL,
  endpoint VARCHAR(255) NOT NULL,
  status_code SMALLINT NOT NULL,
  error_code INT NULL,
  error_message VARCHAR(1000) NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY idx_mal_org (organization_id, created_at),
  KEY idx_mal_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Assignment & automation
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lead_assignment_rules (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  priority INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  conditions JSON NULL COMMENT '[{field, operator, value}] all must match',
  method ENUM('specific_user','round_robin','team_round_robin','least_loaded','manual') NOT NULL DEFAULT 'round_robin',
  user_ids JSON NULL,
  team_id INT UNSIGNED NULL,
  last_user_id INT UNSIGNED NULL,
  assigned_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_lar_org (organization_id, is_active, priority),
  CONSTRAINT fk_lar_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_lar_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS automation_workflows (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  description VARCHAR(500) NULL,
  trigger_event VARCHAR(60) NOT NULL,
  trigger_config JSON NULL,
  conditions JSON NULL,
  actions JSON NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  run_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_run_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_aw_trigger (organization_id, trigger_event, is_active),
  CONSTRAINT fk_aw_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Delayed workflow steps and time-based triggers, executed by cron
CREATE TABLE IF NOT EXISTS automation_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  workflow_id INT UNSIGNED NOT NULL,
  subject_type VARCHAR(20) NOT NULL,
  subject_id INT UNSIGNED NOT NULL,
  step_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  context JSON NULL,
  run_at DATETIME NOT NULL,
  status ENUM('pending','running','done','failed','cancelled') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(1000) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_aq_due (status, run_at),
  CONSTRAINT fk_aq_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_aq_workflow FOREIGN KEY (workflow_id) REFERENCES automation_workflows(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS automation_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  workflow_id INT UNSIGNED NULL,
  subject_type VARCHAR(20) NULL,
  subject_id INT UNSIGNED NULL,
  status ENUM('success','partial','failed','skipped') NOT NULL,
  message VARCHAR(1000) NULL,
  details JSON NULL,
  created_at DATETIME NOT NULL,
  KEY idx_al_org (organization_id, created_at),
  KEY idx_al_workflow (workflow_id, created_at),
  CONSTRAINT fk_al_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_al_workflow FOREIGN KEY (workflow_id) REFERENCES automation_workflows(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  type VARCHAR(60) NOT NULL,
  title VARCHAR(255) NOT NULL,
  body VARCHAR(1000) NULL,
  url VARCHAR(500) NULL,
  read_at DATETIME NULL,
  emailed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY idx_notifications_user (user_id, read_at, created_at),
  CONSTRAINT fk_notifications_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NULL,
  actor_type ENUM('super_admin','user','system','api') NOT NULL,
  actor_id INT UNSIGNED NULL,
  actor_name VARCHAR(190) NULL,
  action VARCHAR(80) NOT NULL,
  entity_type VARCHAR(60) NULL,
  entity_id INT UNSIGNED NULL,
  description VARCHAR(500) NULL,
  changes JSON NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_audit_org (organization_id, created_at),
  KEY idx_audit_entity (entity_type, entity_id),
  CONSTRAINT fk_audit_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GDPR data-subject requests (export / erasure) with an immutable record of completion
CREATE TABLE IF NOT EXISTS privacy_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  subject_type ENUM('lead','contact','customer') NOT NULL,
  subject_id INT UNSIGNED NOT NULL,
  subject_email VARCHAR(190) NULL,
  type ENUM('export','erasure') NOT NULL,
  status ENUM('completed','failed') NOT NULL DEFAULT 'completed',
  requested_by INT UNSIGNED NULL,
  notes VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_privacy_org (organization_id, created_at),
  CONSTRAINT fk_privacy_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cron_runs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task VARCHAR(60) NOT NULL,
  status ENUM('ok','error') NOT NULL,
  message VARCHAR(1000) NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY idx_cron_runs (task, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
