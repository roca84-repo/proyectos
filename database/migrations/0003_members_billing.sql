-- GYM CONTROL · Fase 2 · Socios, membresías, cobranza, caja y egresos
-- Todas las tablas llevan organization_id y FKs compuestas hacia entidades de la misma empresa.


-- Folios consecutivos por empresa (socios, pagos, cuentas, cortes). Se incrementan con bloqueo de fila.
CREATE TABLE sequences (
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(30) NOT NULL,
  value BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (organization_id, name),
  CONSTRAINT seq_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB;

CREATE TABLE members (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  member_number INT UNSIGNED NOT NULL,
  first_name VARCHAR(100) NOT NULL,
  last_name VARCHAR(150) NOT NULL,
  birth_date DATE NULL,
  phone VARCHAR(20) NULL,
  whatsapp VARCHAR(20) NULL,
  email VARCHAR(190) NULL,
  address VARCHAR(255) NULL,
  emergency_name VARCHAR(150) NULL,
  emergency_phone VARCHAR(20) NULL,
  photo_path VARCHAR(255) NULL,
  notes TEXT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'prospect',
  registered_on DATE NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY members_org_id_unique (organization_id, id),
  UNIQUE KEY members_number_unique (organization_id, member_number),
  KEY members_org_status (organization_id, status),
  KEY members_org_phone (organization_id, phone),
  KEY members_org_email (organization_id, email),
  KEY members_org_name (organization_id, last_name, first_name),
  CONSTRAINT members_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT members_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT members_status_chk CHECK (status IN ('prospect','active','expired','suspended','inactive','dropped'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE member_notes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL,
  CONSTRAINT mn_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT mn_user_fk FOREIGN KEY (organization_id, user_id) REFERENCES users(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE member_documents (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  path VARCHAR(255) NOT NULL,
  original_name VARCHAR(200) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  size INT UNSIGNED NOT NULL,
  uploaded_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  CONSTRAINT md_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT md_user_fk FOREIGN KEY (organization_id, uploaded_by) REFERENCES users(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE membership_plans (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  description VARCHAR(500) NULL,
  price DECIMAL(12,2) NOT NULL,
  duration_type VARCHAR(20) NOT NULL,
  duration_days INT UNSIGNED NULL,
  access_limit INT UNSIGNED NULL,
  session_limit INT UNSIGNED NULL,
  schedule_rules JSON NULL,
  all_branches TINYINT(1) NOT NULL DEFAULT 1,
  included_classes VARCHAR(500) NULL,
  freeze_policy JSON NULL,
  renewal_policy JSON NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY mp_org_id_unique (organization_id, id),
  UNIQUE KEY mp_org_name_unique (organization_id, name),
  CONSTRAINT mp_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT mp_price_chk CHECK (price >= 0),
  CONSTRAINT mp_type_chk CHECK (duration_type IN ('daily','weekly','biweekly','monthly','quarterly','semiannual','annual','visits','sessions','custom')),
  CONSTRAINT mp_status_chk CHECK (status IN ('active','inactive'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE membership_plan_branches (
  organization_id BIGINT UNSIGNED NOT NULL,
  membership_plan_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (membership_plan_id, branch_id),
  CONSTRAINT mpb_plan_fk FOREIGN KEY (organization_id, membership_plan_id) REFERENCES membership_plans(organization_id, id) ON DELETE CASCADE,
  CONSTRAINT mpb_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id)
) ENGINE=InnoDB;

-- Cuentas por cobrar: cada cargo al socio (membresía u otro concepto).
CREATE TABLE receivables (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  folio VARCHAR(20) NOT NULL,
  concept_type VARCHAR(20) NOT NULL,
  description VARCHAR(255) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  discount DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL,
  paid DECIMAL(12,2) NOT NULL DEFAULT 0,
  balance DECIMAL(12,2) NOT NULL,
  status VARCHAR(20) NOT NULL,
  due_on DATE NOT NULL,
  discount_authorized_by BIGINT UNSIGNED NULL,
  discount_reason VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  cancelled_by BIGINT UNSIGNED NULL,
  cancel_reason VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY rec_org_id_unique (organization_id, id),
  UNIQUE KEY rec_folio_unique (organization_id, folio),
  KEY rec_member (organization_id, member_id, status),
  KEY rec_status_due (organization_id, status, due_on),
  CONSTRAINT rec_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT rec_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT rec_type_chk CHECK (concept_type IN ('membership','product','other')),
  CONSTRAINT rec_status_chk CHECK (status IN ('pending','partial','paid','cancelled')),
  -- Integridad financiera: no se puede marcar pagada con saldo, ni pagar de más.
  CONSTRAINT rec_math_chk CHECK (total = amount - discount AND total >= 0 AND discount >= 0 AND paid >= 0 AND paid <= total AND balance = total - paid),
  CONSTRAINT rec_paid_chk CHECK (status <> 'paid' OR balance = 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE member_memberships (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  membership_plan_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  plan_snapshot JSON NOT NULL,
  status VARCHAR(20) NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  access_limit INT UNSIGNED NULL,
  session_limit INT UNSIGNED NULL,
  accesses_used INT UNSIGNED NOT NULL DEFAULT 0,
  sessions_used INT UNSIGNED NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NOT NULL,
  cancelled_at TIMESTAMP NULL,
  cancel_reason VARCHAR(255) NULL,
  replaced_by_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY mm_org_id_unique (organization_id, id),
  KEY mm_member (organization_id, member_id, status),
  KEY mm_ends (organization_id, status, ends_on),
  CONSTRAINT mm_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT mm_plan_fk FOREIGN KEY (organization_id, membership_plan_id) REFERENCES membership_plans(organization_id, id),
  CONSTRAINT mm_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT mm_status_chk CHECK (status IN ('active','frozen','expired','cancelled','replaced'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vigencias: cada venta, renovación o extensión es un periodo nuevo; nunca se editan.
CREATE TABLE membership_periods (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_membership_id BIGINT UNSIGNED NOT NULL,
  type VARCHAR(20) NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  price DECIMAL(12,2) NOT NULL DEFAULT 0,
  receivable_id BIGINT UNSIGNED NULL,
  notes VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  KEY mper_mm (organization_id, member_membership_id),
  CONSTRAINT mper_mm_fk FOREIGN KEY (organization_id, member_membership_id) REFERENCES member_memberships(organization_id, id),
  CONSTRAINT mper_rec_fk FOREIGN KEY (organization_id, receivable_id) REFERENCES receivables(organization_id, id),
  CONSTRAINT mper_type_chk CHECK (type IN ('initial','renewal','early_renewal','plan_change','freeze_extension','reactivation'))
) ENGINE=InnoDB;

CREATE TABLE membership_freezes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_membership_id BIGINT UNSIGNED NOT NULL,
  starts_on DATE NOT NULL,
  planned_days INT UNSIGNED NOT NULL,
  ended_on DATE NULL,
  days_used INT UNSIGNED NULL,
  reason VARCHAR(255) NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  CONSTRAINT mf_mm_fk FOREIGN KEY (organization_id, member_membership_id) REFERENCES member_memberships(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_methods (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  kind VARCHAR(20) NOT NULL,
  requires_reference TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  UNIQUE KEY pm_org_id_unique (organization_id, id),
  UNIQUE KEY pm_org_name_unique (organization_id, name),
  CONSTRAINT pm_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT pm_kind_chk CHECK (kind IN ('cash','transfer','card','terminal','other'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cash_registers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NULL,
  UNIQUE KEY cr_org_id_unique (organization_id, id),
  UNIQUE KEY cr_branch_name_unique (organization_id, branch_id, name),
  CONSTRAINT cr_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cash_sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  cash_register_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  folio VARCHAR(20) NOT NULL,
  opened_by BIGINT UNSIGNED NOT NULL,
  opened_at TIMESTAMP NOT NULL,
  opening_amount DECIMAL(12,2) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'open',
  -- Un solo turno abierto por caja: open_marker = 1 solo mientras está abierta.
  open_marker TINYINT(1) GENERATED ALWAYS AS (IF(status = 'open', 1, NULL)) STORED,
  closed_by BIGINT UNSIGNED NULL,
  closed_at TIMESTAMP NULL,
  expected_cash DECIMAL(12,2) NULL,
  counted_cash DECIMAL(12,2) NULL,
  difference DECIMAL(12,2) NULL,
  totals JSON NULL,
  notes VARCHAR(500) NULL,
  UNIQUE KEY cs_org_id_unique (organization_id, id),
  UNIQUE KEY cs_folio_unique (organization_id, folio),
  UNIQUE KEY cs_one_open (cash_register_id, open_marker),
  CONSTRAINT cs_register_fk FOREIGN KEY (organization_id, cash_register_id) REFERENCES cash_registers(organization_id, id),
  CONSTRAINT cs_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT cs_opened_fk FOREIGN KEY (organization_id, opened_by) REFERENCES users(organization_id, id),
  CONSTRAINT cs_status_chk CHECK (status IN ('open','closed')),
  CONSTRAINT cs_opening_chk CHECK (opening_amount >= 0)
) ENGINE=InnoDB;

CREATE TABLE payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  folio VARCHAR(20) NOT NULL,
  paid_at TIMESTAMP NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  applied_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  payment_method_id BIGINT UNSIGNED NOT NULL,
  method_kind VARCHAR(20) NOT NULL,
  reference VARCHAR(100) NULL,
  cash_session_id BIGINT UNSIGNED NOT NULL,
  received_by BIGINT UNSIGNED NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
  idempotency_key VARCHAR(64) NOT NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY pay_org_id_unique (organization_id, id),
  UNIQUE KEY pay_folio_unique (organization_id, folio),
  UNIQUE KEY pay_idem_unique (organization_id, idempotency_key),
  KEY pay_member (organization_id, member_id),
  KEY pay_date (organization_id, paid_at),
  CONSTRAINT pay_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT pay_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT pay_method_fk FOREIGN KEY (organization_id, payment_method_id) REFERENCES payment_methods(organization_id, id),
  CONSTRAINT pay_session_fk FOREIGN KEY (organization_id, cash_session_id) REFERENCES cash_sessions(organization_id, id),
  CONSTRAINT pay_user_fk FOREIGN KEY (organization_id, received_by) REFERENCES users(organization_id, id),
  CONSTRAINT pay_amount_chk CHECK (amount > 0 AND applied_amount >= 0 AND applied_amount <= amount),
  CONSTRAINT pay_status_chk CHECK (status IN ('confirmed','reversed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_applications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  payment_id BIGINT UNSIGNED NOT NULL,
  receivable_id BIGINT UNSIGNED NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  created_at TIMESTAMP NOT NULL,
  KEY pa_payment (organization_id, payment_id),
  KEY pa_receivable (organization_id, receivable_id),
  CONSTRAINT pa_payment_fk FOREIGN KEY (organization_id, payment_id) REFERENCES payments(organization_id, id),
  CONSTRAINT pa_rec_fk FOREIGN KEY (organization_id, receivable_id) REFERENCES receivables(organization_id, id),
  CONSTRAINT pa_amount_chk CHECK (amount > 0)
) ENGINE=InnoDB;

CREATE TABLE payment_reversals (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  payment_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(255) NOT NULL,
  requested_by BIGINT UNSIGNED NOT NULL,
  authorized_by BIGINT UNSIGNED NOT NULL,
  cash_session_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY prev_payment_unique (organization_id, payment_id),
  CONSTRAINT prev_payment_fk FOREIGN KEY (organization_id, payment_id) REFERENCES payments(organization_id, id),
  CONSTRAINT prev_session_fk FOREIGN KEY (organization_id, cash_session_id) REFERENCES cash_sessions(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cash_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  cash_session_id BIGINT UNSIGNED NOT NULL,
  type VARCHAR(20) NOT NULL,
  method_kind VARCHAR(20) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  description VARCHAR(255) NOT NULL,
  payment_id BIGINT UNSIGNED NULL,
  expense_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  KEY cm_session (organization_id, cash_session_id),
  CONSTRAINT cm_session_fk FOREIGN KEY (organization_id, cash_session_id) REFERENCES cash_sessions(organization_id, id),
  CONSTRAINT cm_type_chk CHECK (type IN ('opening','payment','reversal','income','expense','withdrawal')),
  CONSTRAINT cm_amount_chk CHECK (amount <> 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cash_counts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  cash_session_id BIGINT UNSIGNED NOT NULL,
  expected DECIMAL(12,2) NOT NULL,
  counted DECIMAL(12,2) NOT NULL,
  difference DECIMAL(12,2) NOT NULL,
  notes VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  CONSTRAINT cc_session_fk FOREIGN KEY (organization_id, cash_session_id) REFERENCES cash_sessions(organization_id, id)
) ENGINE=InnoDB;

CREATE TABLE expense_categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  UNIQUE KEY ec_org_id_unique (organization_id, id),
  UNIQUE KEY ec_org_name_unique (organization_id, name),
  CONSTRAINT ec_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE suppliers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  rfc VARCHAR(13) NULL,
  phone VARCHAR(20) NULL,
  UNIQUE KEY sup_org_id_unique (organization_id, id),
  UNIQUE KEY sup_org_name_unique (organization_id, name),
  CONSTRAINT sup_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expenses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  expense_category_id BIGINT UNSIGNED NOT NULL,
  supplier_id BIGINT UNSIGNED NULL,
  concept VARCHAR(200) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  expense_date DATE NOT NULL,
  method_kind VARCHAR(20) NOT NULL,
  cash_session_id BIGINT UNSIGNED NULL,
  receipt_path VARCHAR(255) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_by BIGINT UNSIGNED NOT NULL,
  cancelled_by BIGINT UNSIGNED NULL,
  cancel_reason VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY exp_org_id_unique (organization_id, id),
  KEY exp_date (organization_id, expense_date),
  CONSTRAINT exp_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT exp_cat_fk FOREIGN KEY (organization_id, expense_category_id) REFERENCES expense_categories(organization_id, id),
  CONSTRAINT exp_sup_fk FOREIGN KEY (organization_id, supplier_id) REFERENCES suppliers(organization_id, id),
  CONSTRAINT exp_session_fk FOREIGN KEY (organization_id, cash_session_id) REFERENCES cash_sessions(organization_id, id),
  CONSTRAINT exp_amount_chk CHECK (amount > 0),
  CONSTRAINT exp_status_chk CHECK (status IN ('active','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
