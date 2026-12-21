-- Fase 5B: WhatsApp Business Platform (API oficial de Meta) y cobro en línea con Mercado Pago.

-- Credenciales por empresa. Los secretos (tokens) se guardan cifrados con la llave de la aplicación.
CREATE TABLE organization_integrations (
  organization_id BIGINT UNSIGNED NOT NULL,
  provider VARCHAR(20) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  settings JSON NULL,
  secrets TEXT NULL,
  webhook_key CHAR(32) NOT NULL,
  verified_at TIMESTAMP NULL,
  last_error VARCHAR(500) NULL,
  updated_by BIGINT UNSIGNED NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (organization_id, provider),
  UNIQUE KEY oint_webhook_unique (webhook_key),
  CONSTRAINT oint_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT oint_provider_chk CHECK (provider IN ('whatsapp','mercadopago'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Consentimiento y preferencias de comunicación del socio.
ALTER TABLE members
  ADD COLUMN whatsapp_opt_in TINYINT(1) NOT NULL DEFAULT 0 AFTER whatsapp,
  ADD COLUMN whatsapp_opt_in_at TIMESTAMP NULL AFTER whatsapp_opt_in,
  ADD COLUMN whatsapp_opt_in_source VARCHAR(20) NULL AFTER whatsapp_opt_in_at,
  ADD COLUMN comm_prefs JSON NULL AFTER whatsapp_opt_in_source;

-- Plantillas aprobadas en Meta: cada empresa indica el nombre de su plantilla por tipo de mensaje.
CREATE TABLE message_templates (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  `key` VARCHAR(30) NOT NULL,
  meta_name VARCHAR(120) NULL,
  language VARCHAR(10) NOT NULL DEFAULT 'es_MX',
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY mt_org_key_unique (organization_id, `key`),
  CONSTRAINT mt_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registro de mensajes: cada envío con su estado, errores y reintentos. dedupe_key evita mandar dos veces el mismo aviso.
CREATE TABLE messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NULL,
  channel VARCHAR(10) NOT NULL DEFAULT 'whatsapp',
  template_key VARCHAR(30) NOT NULL,
  to_phone VARCHAR(20) NOT NULL,
  params JSON NULL,
  preview VARCHAR(1000) NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'queued',
  dedupe_key VARCHAR(120) NULL,
  scheduled_for TIMESTAMP NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at TIMESTAMP NULL,
  provider_message_id VARCHAR(120) NULL,
  error VARCHAR(500) NULL,
  cancel_reason VARCHAR(255) NULL,
  related_type VARCHAR(30) NULL,
  related_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  sent_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY msg_org_id_unique (organization_id, id),
  UNIQUE KEY msg_dedupe_unique (organization_id, dedupe_key),
  UNIQUE KEY msg_provider_unique (provider_message_id),
  KEY msg_due (status, scheduled_for),
  KEY msg_member (organization_id, member_id, status),
  KEY msg_created (organization_id, created_at),
  CONSTRAINT msg_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT msg_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT msg_status_chk CHECK (status IN ('queued','sending','sent','delivered','read','failed','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Planes que se ofrecen en la liga de pago.
ALTER TABLE membership_plans ADD COLUMN online_sale TINYINT(1) NOT NULL DEFAULT 0 AFTER status;

-- Pagos en línea: no pasan por la caja física (no tienen turno de caja).
ALTER TABLE payments MODIFY cash_session_id BIGINT UNSIGNED NULL;
ALTER TABLE payments ADD COLUMN channel VARCHAR(10) NOT NULL DEFAULT 'desk' AFTER cash_session_id;
ALTER TABLE payments ADD CONSTRAINT pay_channel_chk CHECK (channel IN ('desk','online') AND (channel = 'online' OR cash_session_id IS NOT NULL));
ALTER TABLE payment_methods DROP CONSTRAINT pm_kind_chk;
ALTER TABLE payment_methods ADD CONSTRAINT pm_kind_chk CHECK (kind IN ('cash','transfer','card','terminal','other','online'));
ALTER TABLE payment_reversals MODIFY cash_session_id BIGINT UNSIGNED NULL;

-- Liga de pago personal del socio (se envía en los recordatorios). El socio elige el plan y paga en Mercado Pago.
CREATE TABLE payment_links (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  token CHAR(40) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'active',
  expires_at TIMESTAMP NOT NULL,
  source VARCHAR(20) NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  used_at TIMESTAMP NULL,
  UNIQUE KEY pl_org_id_unique (organization_id, id),
  UNIQUE KEY pl_token_unique (token),
  KEY pl_member (organization_id, member_id, status),
  CONSTRAINT pl_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT pl_status_chk CHECK (status IN ('active','paid','expired','cancelled'))
) ENGINE=InnoDB;

-- Cada intento de pago (preferencia de Checkout Pro). mp_payment_id único: un aviso repetido no registra dos cobros.
CREATE TABLE online_checkouts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  payment_link_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  membership_plan_id BIGINT UNSIGNED NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  external_reference CHAR(32) NOT NULL,
  preference_id VARCHAR(120) NULL,
  init_point VARCHAR(500) NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  mp_payment_id VARCHAR(40) NULL,
  mp_status VARCHAR(30) NULL,
  mp_status_detail VARCHAR(80) NULL,
  payment_id BIGINT UNSIGNED NULL,
  result_note VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL,
  updated_at TIMESTAMP NULL,
  UNIQUE KEY oc_org_id_unique (organization_id, id),
  UNIQUE KEY oc_ref_unique (external_reference),
  UNIQUE KEY oc_mp_payment_unique (organization_id, mp_payment_id),
  KEY oc_member (organization_id, member_id),
  CONSTRAINT oc_link_fk FOREIGN KEY (organization_id, payment_link_id) REFERENCES payment_links(organization_id, id),
  CONSTRAINT oc_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT oc_plan_fk FOREIGN KEY (organization_id, membership_plan_id) REFERENCES membership_plans(organization_id, id),
  CONSTRAINT oc_payment_fk FOREIGN KEY (organization_id, payment_id) REFERENCES payments(organization_id, id),
  CONSTRAINT oc_status_chk CHECK (status IN ('pending','approved','rejected','cancelled','refunded','review'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
