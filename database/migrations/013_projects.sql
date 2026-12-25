-- Projects (feature "projects"): delivery projects after a deal is won, with a team, milestones,
-- a task board (separate from the CRM follow-up `tasks` table) and time tracking.
CREATE TABLE IF NOT EXISTS projects (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(190) NOT NULL,
  customer_id INT UNSIGNED NULL,
  contact_id INT UNSIGNED NULL,
  company_id INT UNSIGNED NULL,
  deal_id INT UNSIGNED NULL,
  owner_id INT UNSIGNED NULL,
  status ENUM('planning','active','on_hold','completed','cancelled') NOT NULL DEFAULT 'planning',
  priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  start_date DATE NULL,
  due_date DATE NULL,
  completed_at DATETIME NULL,
  budget DECIMAL(16,2) NULL,
  currency CHAR(3) NOT NULL DEFAULT 'USD',
  description TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_projects_code (organization_id, code),
  KEY idx_projects_org (organization_id, deleted_at, status),
  KEY idx_projects_owner (organization_id, owner_id),
  KEY idx_projects_deal (organization_id, deal_id),
  KEY idx_projects_customer (organization_id, customer_id),
  CONSTRAINT fk_projects_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_projects_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
  CONSTRAINT fk_projects_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_projects_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE SET NULL,
  CONSTRAINT fk_projects_deal FOREIGN KEY (deal_id) REFERENCES deals(id) ON DELETE SET NULL,
  CONSTRAINT fk_projects_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_projects_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_members (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  role VARCHAR(60) NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_project_members (project_id, user_id),
  KEY idx_project_members_user (organization_id, user_id),
  CONSTRAINT fk_project_members_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_members_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_milestones (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  name VARCHAR(190) NOT NULL,
  due_date DATE NULL,
  completed_at DATETIME NULL,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_project_milestones (organization_id, project_id, sort_order),
  CONSTRAINT fk_project_milestones_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_milestones_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  milestone_id INT UNSIGNED NULL,
  title VARCHAR(190) NOT NULL,
  description TEXT NULL,
  assigned_to INT UNSIGNED NULL,
  status ENUM('todo','in_progress','review','done') NOT NULL DEFAULT 'todo',
  priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  due_date DATE NULL,
  estimate_hours DECIMAL(8,2) NULL,
  completed_at DATETIME NULL,
  sort_order INT NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_project_tasks_board (organization_id, project_id, status, sort_order),
  KEY idx_project_tasks_assignee (organization_id, assigned_to, status),
  KEY idx_project_tasks_milestone (milestone_id),
  CONSTRAINT fk_project_tasks_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_tasks_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_tasks_milestone FOREIGN KEY (milestone_id) REFERENCES project_milestones(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_tasks_assignee FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_project_tasks_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Time tracking: minutes spent on a project task by a user on a given day. project_id is denormalized from the
-- task so per-project totals need no join.
CREATE TABLE IF NOT EXISTS project_time_logs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL,
  project_task_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  minutes INT UNSIGNED NOT NULL,
  note VARCHAR(500) NULL,
  logged_on DATE NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_project_time_project (organization_id, project_id, logged_on),
  KEY idx_project_time_task (project_task_id),
  KEY idx_project_time_user (organization_id, user_id),
  CONSTRAINT fk_project_time_org FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_time_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_time_task FOREIGN KEY (project_task_id) REFERENCES project_tasks(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_time_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
