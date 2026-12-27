-- GYM CONTROL · Fase 1 · Núcleo
-- MySQL 8 / MariaDB 10.6+ · InnoDB · utf8mb4

CREATE TABLE organizations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  legal_name VARCHAR(200) NULL,
  rfc VARCHAR(13) NULL,
  business_type VARCHAR(20) NOT NULL DEFAULT 'gym',
  logo_path VARCHAR(255) NULL,
  email VARCHAR(190) NULL,
  phone VARCHAR(20) NULL,
  street VARCHAR(200) NULL,
  city VARCHAR(100) NULL,
  state VARCHAR(100) NULL,
  postal_code VARCHAR(10) NULL,
  country CHAR(2) NOT NULL DEFAULT 'MX',
  timezone VARCHAR(64) NOT NULL DEFAULT 'America/Mexico_City',
  currency CHAR(3) NOT NULL DEFAULT 'MXN',
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  current_subscription_id BIGINT UNSIGNED NULL,
  settings JSON NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  KEY organizations_status (status),
  CONSTRAINT organizations_status_chk CHECK (status IN ('active','suspended','cancelled')),
  CONSTRAINT organizations_type_chk CHECK (business_type IN ('gym','studio','crossfit'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NULL,
  name VARCHAR(150) NOT NULL,
  email VARCHAR(190) NOT NULL,
  phone VARCHAR(20) NULL,
  password VARCHAR(255) NOT NULL,
  is_superadmin TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  mfa_secret TEXT NULL,
  mfa_recovery_codes TEXT NULL,
  mfa_enabled_at TIMESTAMP NULL,
  mfa_last_step BIGINT NULL,
  failed_login_count INT UNSIGNED NOT NULL DEFAULT 0,
  locked_until TIMESTAMP NULL,
  last_login_at TIMESTAMP NULL,
  last_login_ip VARCHAR(45) NULL,
  password_changed_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY users_email_unique (email),
  UNIQUE KEY users_org_id_unique (organization_id, id),
  CONSTRAINT users_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT users_status_chk CHECK (status IN ('active','disabled')),
  CONSTRAINT users_scope_chk CHECK ((is_superadmin = 1 AND organization_id IS NULL) OR (is_superadmin = 0 AND organization_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE branches (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  street VARCHAR(200) NULL,
  city VARCHAR(100) NULL,
  state VARCHAR(100) NULL,
  postal_code VARCHAR(10) NULL,
  phone VARCHAR(20) NULL,
  manager_user_id BIGINT UNSIGNED NULL,
  opening_hours JSON NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  settings JSON NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  deleted_at TIMESTAMP NULL,
  UNIQUE KEY branches_org_id_unique (organization_id, id),
  UNIQUE KEY branches_org_name_unique (organization_id, name),
  CONSTRAINT branches_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT branches_manager_fk FOREIGN KEY (organization_id, manager_user_id) REFERENCES users(organization_id, id),
  CONSTRAINT branches_status_chk CHECK (status IN ('active','inactive'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permissions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `key` VARCHAR(100) NOT NULL,
  module VARCHAR(50) NOT NULL,
  action VARCHAR(30) NOT NULL,
  description VARCHAR(200) NOT NULL,
  UNIQUE KEY permissions_key_unique (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  `key` VARCHAR(50) NOT NULL,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(255) NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  is_locked TINYINT(1) NOT NULL DEFAULT 0,
  requires_mfa TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY roles_org_id_unique (organization_id, id),
  UNIQUE KEY roles_org_key_unique (organization_id, `key`),
  CONSTRAINT roles_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permission_role (
  role_id BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT pr_role_fk FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  CONSTRAINT pr_perm_fk FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE role_user (
  organization_id BIGINT UNSIGNED NOT NULL,
  role_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, user_id),
  KEY role_user_user (organization_id, user_id),
  CONSTRAINT ru_role_fk FOREIGN KEY (organization_id, role_id) REFERENCES roles(organization_id, id) ON DELETE CASCADE,
  CONSTRAINT ru_user_fk FOREIGN KEY (organization_id, user_id) REFERENCES users(organization_id, id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE branch_user (
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (branch_id, user_id),
  KEY branch_user_user (organization_id, user_id),
  CONSTRAINT bu_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id) ON DELETE CASCADE,
  CONSTRAINT bu_user_fk FOREIGN KEY (organization_id, user_id) REFERENCES users(organization_id, id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE saas_plans (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `key` VARCHAR(50) NOT NULL,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(500) NULL,
  price_monthly DECIMAL(12,2) NOT NULL DEFAULT 0,
  price_yearly DECIMAL(12,2) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL DEFAULT 'MXN',
  trial_days INT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_public TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY saas_plans_key_unique (`key`),
  CONSTRAINT saas_plans_price_chk CHECK (price_monthly >= 0 AND price_yearly >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE saas_plan_features (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  saas_plan_id BIGINT UNSIGNED NOT NULL,
  feature_key VARCHAR(60) NOT NULL,
  value VARCHAR(50) NOT NULL,
  UNIQUE KEY spf_unique (saas_plan_id, feature_key),
  CONSTRAINT spf_plan_fk FOREIGN KEY (saas_plan_id) REFERENCES saas_plans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE organization_feature_overrides (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  feature_key VARCHAR(60) NOT NULL,
  value VARCHAR(50) NOT NULL,
  reason VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY ofo_unique (organization_id, feature_key),
  CONSTRAINT ofo_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT ofo_user_fk FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE saas_subscriptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  saas_plan_id BIGINT UNSIGNED NOT NULL,
  billing_cycle VARCHAR(10) NOT NULL,
  status VARCHAR(20) NOT NULL,
  price DECIMAL(12,2) NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'MXN',
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  trial_ends_on DATE NULL,
  previous_subscription_id BIGINT UNSIGNED NULL,
  notes VARCHAR(500) NULL,
  cancelled_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  KEY subs_org (organization_id, status),
  KEY subs_ends (status, ends_on),
  CONSTRAINT subs_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT subs_plan_fk FOREIGN KEY (saas_plan_id) REFERENCES saas_plans(id),
  CONSTRAINT subs_prev_fk FOREIGN KEY (previous_subscription_id) REFERENCES saas_subscriptions(id),
  CONSTRAINT subs_cycle_chk CHECK (billing_cycle IN ('monthly','yearly')),
  CONSTRAINT subs_status_chk CHECK (status IN ('trial','active','past_due','suspended','cancelled','expired','replaced')),
  CONSTRAINT subs_dates_chk CHECK (ends_on >= starts_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE organizations ADD CONSTRAINT org_current_sub_fk FOREIGN KEY (current_subscription_id) REFERENCES saas_subscriptions(id);

CREATE TABLE saas_subscription_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  saas_subscription_id BIGINT UNSIGNED NOT NULL,
  organization_id BIGINT UNSIGNED NOT NULL,
  type VARCHAR(30) NOT NULL,
  from_status VARCHAR(20) NULL,
  to_status VARCHAR(20) NULL,
  data JSON NULL,
  user_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  KEY sse_org (organization_id, created_at),
  CONSTRAINT sse_sub_fk FOREIGN KEY (saas_subscription_id) REFERENCES saas_subscriptions(id),
  CONSTRAINT sse_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT sse_user_fk FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE support_tickets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  folio VARCHAR(20) NULL,
  type VARCHAR(20) NOT NULL DEFAULT 'ticket',
  subject VARCHAR(200) NOT NULL,
  priority VARCHAR(10) NOT NULL DEFAULT 'media',
  status VARCHAR(20) NOT NULL DEFAULT 'abierto',
  created_by BIGINT UNSIGNED NOT NULL,
  assigned_to BIGINT UNSIGNED NULL,
  closed_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY tickets_folio_unique (folio),
  KEY tickets_status (status, priority),
  CONSTRAINT tickets_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT tickets_creator_fk FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT tickets_assignee_fk FOREIGN KEY (assigned_to) REFERENCES users(id),
  CONSTRAINT tickets_type_chk CHECK (type IN ('ticket','incidencia')),
  CONSTRAINT tickets_priority_chk CHECK (priority IN ('baja','media','alta','critica')),
  CONSTRAINT tickets_status_chk CHECK (status IN ('abierto','en_proceso','esperando_cliente','resuelto','cerrado'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE support_ticket_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  support_ticket_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  is_internal TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL,
  CONSTRAINT stm_ticket_fk FOREIGN KEY (support_ticket_id) REFERENCES support_tickets(id) ON DELETE CASCADE,
  CONSTRAINT stm_user_fk FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NULL,
  branch_id BIGINT UNSIGNED NULL,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(60) NOT NULL,
  entity_type VARCHAR(60) NULL,
  entity_id VARCHAR(40) NULL,
  old_values JSON NULL,
  new_values JSON NULL,
  origin VARCHAR(10) NOT NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at TIMESTAMP(6) NOT NULL,
  prev_hash CHAR(64) NOT NULL,
  hash CHAR(64) NOT NULL,
  KEY audit_org (organization_id, created_at),
  KEY audit_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL,
  ip VARCHAR(45) NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  success TINYINT(1) NOT NULL,
  reason VARCHAR(30) NULL,
  created_at TIMESTAMP NOT NULL,
  KEY la_email (email, created_at),
  KEY la_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sessions (
  id VARCHAR(128) PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  payload MEDIUMTEXT NOT NULL,
  created_at INT UNSIGNED NOT NULL,
  last_activity INT UNSIGNED NOT NULL,
  KEY sessions_user (user_id),
  KEY sessions_activity (last_activity)
) ENGINE=InnoDB;

CREATE TABLE password_reset_tokens (
  user_id BIGINT UNSIGNED PRIMARY KEY,
  token_hash CHAR(64) NOT NULL,
  expires_at TIMESTAMP NOT NULL,
  created_at TIMESTAMP NOT NULL,
  CONSTRAINT prt_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE rate_limits (
  `key` VARCHAR(190) PRIMARY KEY,
  hits INT UNSIGNED NOT NULL,
  reset_at INT UNSIGNED NOT NULL
) ENGINE=InnoDB;

CREATE TABLE jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  queue VARCHAR(50) NOT NULL DEFAULT 'default',
  handler VARCHAR(150) NOT NULL,
  payload JSON NOT NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts INT UNSIGNED NOT NULL DEFAULT 3,
  available_at INT UNSIGNED NOT NULL,
  reserved_at INT UNSIGNED NULL,
  last_error TEXT NULL,
  failed_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL,
  KEY jobs_pick (queue, failed_at, reserved_at, available_at)
) ENGINE=InnoDB;

CREATE TABLE scheduled_runs (
  task VARCHAR(100) PRIMARY KEY,
  last_run_at TIMESTAMP NOT NULL
) ENGINE=InnoDB;
