-- Pre-registro en línea: el gimnasio comparte una liga (o QR); la persona llena sus datos
-- y la solicitud queda en revisión hasta que el personal la aprueba (se crea el socio) o la rechaza.

ALTER TABLE organizations
  ADD COLUMN signup_enabled TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN signup_key CHAR(32) NULL,
  ADD UNIQUE KEY org_signup_key_unique (signup_key);

CREATE TABLE member_signups (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  first_name VARCHAR(100) NOT NULL,
  last_name VARCHAR(150) NOT NULL,
  birth_date DATE NULL,
  phone VARCHAR(20) NULL,
  whatsapp VARCHAR(20) NULL,
  email VARCHAR(190) NULL,
  address VARCHAR(255) NULL,
  emergency_name VARCHAR(150) NULL,
  emergency_phone VARCHAR(20) NULL,
  health_notes VARCHAR(1000) NULL,
  how_found VARCHAR(40) NULL,
  membership_plan_id BIGINT UNSIGNED NULL,
  whatsapp_opt_in TINYINT(1) NOT NULL DEFAULT 0,
  privacy_accepted_at TIMESTAMP NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'pending',
  member_id BIGINT UNSIGNED NULL,
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at TIMESTAMP NULL,
  reject_reason VARCHAR(255) NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL,
  UNIQUE KEY msu_org_id_unique (organization_id, id),
  KEY msu_org_status (organization_id, status, created_at),
  CONSTRAINT msu_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT msu_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT msu_plan_fk FOREIGN KEY (organization_id, membership_plan_id) REFERENCES membership_plans(organization_id, id),
  CONSTRAINT msu_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT msu_status_chk CHECK (status IN ('pending','approved','rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
