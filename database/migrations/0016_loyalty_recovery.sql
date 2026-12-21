-- Fase 5C y 5D: fidelización (puntos, recompensas, cupones, referidos, reconocimientos) y recuperación de socios.

ALTER TABLE members ADD COLUMN referred_by_member_id BIGINT UNSIGNED NULL AFTER comm_prefs;

-- Libro de puntos: cada movimiento es un renglón inmutable. dedupe_key impide otorgar dos veces el mismo beneficio.
CREATE TABLE loyalty_ledger (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  points INT NOT NULL,
  type VARCHAR(20) NOT NULL,
  dedupe_key VARCHAR(100) NULL,
  source_type VARCHAR(30) NULL,
  source_id BIGINT UNSIGNED NULL,
  note VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY ll_dedupe_unique (organization_id, dedupe_key),
  KEY ll_member (organization_id, member_id, id),
  CONSTRAINT ll_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT ll_points_chk CHECK (points <> 0),
  CONSTRAINT ll_type_chk CHECK (type IN ('payment','visit','renewal','referral','birthday','seniority','bonus','redeem','refund','reversal','expire','adjust'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rewards (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  description VARCHAR(500) NULL,
  points_cost INT UNSIGNED NOT NULL,
  stock INT UNSIGNED NULL,
  once_per_member TINYINT(1) NOT NULL DEFAULT 0,
  valid_until DATE NULL,
  redeem_days INT UNSIGNED NOT NULL DEFAULT 30,
  status VARCHAR(10) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY rw_org_id_unique (organization_id, id),
  CONSTRAINT rw_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT rw_chk CHECK (points_cost > 0 AND status IN ('active','inactive'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reward_redemptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  reward_id BIGINT UNSIGNED NOT NULL,
  points INT UNSIGNED NOT NULL,
  code CHAR(8) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'issued',
  expires_on DATE NOT NULL,
  issued_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  used_at TIMESTAMP NULL,
  used_by BIGINT UNSIGNED NULL,
  -- Recompensas de una sola vez por socio: un único canje vigente o usado.
  once_marker BIGINT UNSIGNED NULL,
  UNIQUE KEY rr_org_id_unique (organization_id, id),
  UNIQUE KEY rr_code_unique (organization_id, code),
  UNIQUE KEY rr_once_unique (organization_id, reward_id, once_marker),
  KEY rr_member (organization_id, member_id),
  CONSTRAINT rr_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT rr_reward_fk FOREIGN KEY (organization_id, reward_id) REFERENCES rewards(organization_id, id),
  CONSTRAINT rr_status_chk CHECK (status IN ('issued','used','cancelled','expired'))
) ENGINE=InnoDB;

CREATE TABLE coupons (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  code VARCHAR(30) NOT NULL,
  description VARCHAR(255) NULL,
  discount_type VARCHAR(10) NOT NULL,
  value DECIMAL(12,2) NOT NULL,
  applies_to VARCHAR(12) NOT NULL DEFAULT 'pos',
  max_uses INT UNSIGNED NULL,
  per_member INT UNSIGNED NOT NULL DEFAULT 1,
  uses INT UNSIGNED NOT NULL DEFAULT 0,
  valid_from DATE NULL,
  valid_until DATE NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'active',
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NULL,
  UNIQUE KEY cp_org_id_unique (organization_id, id),
  UNIQUE KEY cp_code_unique (organization_id, code),
  CONSTRAINT cp_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT cp_chk CHECK (discount_type IN ('amount','percent') AND value > 0 AND (discount_type = 'amount' OR value <= 100)
    AND applies_to IN ('pos','membership','any') AND status IN ('active','inactive') AND (max_uses IS NULL OR uses <= max_uses))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE coupon_uses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  coupon_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NULL,
  sale_id BIGINT UNSIGNED NULL,
  receivable_id BIGINT UNSIGNED NULL,
  discount DECIMAL(12,2) NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  KEY cu_coupon (organization_id, coupon_id, member_id),
  CONSTRAINT cu_coupon_fk FOREIGN KEY (organization_id, coupon_id) REFERENCES coupons(organization_id, id),
  CONSTRAINT cu_sale_fk FOREIGN KEY (organization_id, sale_id) REFERENCES sales(organization_id, id)
) ENGINE=InnoDB;

ALTER TABLE sales ADD COLUMN coupon_id BIGINT UNSIGNED NULL AFTER discount_reason;

-- Recuperación de socios: tareas de seguimiento y registro de cada contacto.
CREATE TABLE recovery_tasks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(30) NOT NULL,
  risk VARCHAR(10) NOT NULL,
  assigned_to BIGINT UNSIGNED NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'open',
  due_on DATE NOT NULL,
  outcome VARCHAR(20) NULL,
  -- Una sola tarea abierta por socio.
  open_marker TINYINT(1) GENERATED ALWAYS AS (IF(status = 'open', 1, NULL)) STORED,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  closed_at TIMESTAMP NULL,
  UNIQUE KEY rt_org_id_unique (organization_id, id),
  UNIQUE KEY rt_one_open (organization_id, member_id, open_marker),
  KEY rt_status (organization_id, status, due_on),
  CONSTRAINT rt_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT rt_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT rt_status_chk CHECK (status IN ('open','done','discarded')),
  CONSTRAINT rt_risk_chk CHECK (risk IN ('high','medium','low'))
) ENGINE=InnoDB;

CREATE TABLE recovery_contacts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  task_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  contacted_at TIMESTAMP NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  channel VARCHAR(12) NOT NULL,
  result VARCHAR(20) NOT NULL,
  notes VARCHAR(500) NULL,
  next_action VARCHAR(255) NULL,
  next_action_on DATE NULL,
  KEY rc_task (organization_id, task_id),
  KEY rc_date (organization_id, contacted_at),
  CONSTRAINT rc_task_fk FOREIGN KEY (organization_id, task_id) REFERENCES recovery_tasks(organization_id, id),
  CONSTRAINT rc_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT rc_channel_chk CHECK (channel IN ('whatsapp','llamada','presencial','correo','sms')),
  CONSTRAINT rc_result_chk CHECK (result IN ('contactado','sin_respuesta','renovara','no_interesado','renovo','otro'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
