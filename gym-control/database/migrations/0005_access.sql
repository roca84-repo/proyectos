-- GYM CONTROL · Fase 3 · Control de acceso, asistencias y API

-- Credencial digital: enlace personal (secreto) con el que el socio muestra su QR dinámico.
CREATE TABLE member_access_links (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  last_seen_at TIMESTAMP NULL,
  revoked_at TIMESTAMP NULL,
  UNIQUE KEY mal_token_unique (token_hash),
  UNIQUE KEY mal_org_id_unique (organization_id, id),
  KEY mal_member (organization_id, member_id),
  CONSTRAINT mal_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id)
) ENGINE=InnoDB;

-- Cada QR escaneado se registra una sola vez (evita reutilización y duplicidad).
CREATE TABLE qr_token_uses (
  jti CHAR(16) NOT NULL PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  used_at TIMESTAMP NOT NULL,
  expires_at TIMESTAMP NOT NULL,
  KEY qtu_expires (expires_at)
) ENGINE=InnoDB;

CREATE TABLE api_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  abilities JSON NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  last_used_at TIMESTAMP NULL,
  revoked_at TIMESTAMP NULL,
  UNIQUE KEY api_token_unique (token_hash),
  UNIQUE KEY api_org_id_unique (organization_id, id),
  CONSTRAINT api_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Todos los intentos de acceso, autorizados y rechazados. Las asistencias son los eventos granted/authorized.
CREATE TABLE access_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NULL,
  member_membership_id BIGINT UNSIGNED NULL,
  method VARCHAR(10) NOT NULL,
  result VARCHAR(12) NOT NULL,
  reasons VARCHAR(500) NULL,
  user_id BIGINT UNSIGNED NULL,
  api_token_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL,
  KEY ae_org_date (organization_id, created_at),
  KEY ae_member (organization_id, member_id, created_at),
  KEY ae_branch_date (organization_id, branch_id, created_at),
  CONSTRAINT ae_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT ae_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id),
  CONSTRAINT ae_method_chk CHECK (method IN ('qr','manual','api')),
  CONSTRAINT ae_result_chk CHECK (result IN ('granted','denied','review','authorized','duplicate'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
