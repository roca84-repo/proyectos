-- Fase 3b: pantalla de registro de entrada (kiosco) por sucursal.
-- El token de la pantalla se guarda como hash (para validar) y cifrado con APP_KEY (para volver a abrirla).
CREATE TABLE kiosks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  token_enc TEXT NOT NULL,
  qr_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  allow_phone TINYINT(1) NOT NULL DEFAULT 1,
  title VARCHAR(80) NULL,
  subtitle VARCHAR(160) NULL,
  accent_color CHAR(7) NULL,
  background_path VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL,
  last_seen_at TIMESTAMP NULL,
  revoked_at TIMESTAMP NULL,
  UNIQUE KEY kiosk_token_unique (token_hash),
  UNIQUE KEY kiosk_org_id_unique (organization_id, id),
  CONSTRAINT kiosk_branch_fk FOREIGN KEY (organization_id, branch_id) REFERENCES branches(organization_id, id),
  CONSTRAINT kiosk_qr_chk CHECK (qr_seconds BETWEEN 15 AND 120)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nuevos medios de registro: 'kiosk' (teléfono tecleado en la pantalla) y 'self' (el socio escanea la pantalla con su celular).
ALTER TABLE access_events DROP CONSTRAINT ae_method_chk;
ALTER TABLE access_events ADD CONSTRAINT ae_method_chk CHECK (method IN ('qr','manual','api','kiosk','self'));
ALTER TABLE access_events ADD COLUMN kiosk_id BIGINT UNSIGNED NULL AFTER api_token_id;
