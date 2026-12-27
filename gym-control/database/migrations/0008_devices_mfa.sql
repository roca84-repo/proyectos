-- Teléfonos asociados a un socio: tras registrarse una vez escribiendo su número, las siguientes veces solo escanea.
CREATE TABLE member_devices (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  label VARCHAR(120) NULL,
  created_at TIMESTAMP NOT NULL,
  last_used_at TIMESTAMP NULL,
  revoked_at TIMESTAMP NULL,
  UNIQUE KEY member_device_token_unique (token_hash),
  KEY member_device_member_idx (organization_id, member_id),
  CONSTRAINT member_device_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ajustes de la plataforma (por ahora: exigir verificación en dos pasos a superadministradores).
CREATE TABLE platform_settings (
  name VARCHAR(60) PRIMARY KEY,
  value VARCHAR(255) NOT NULL,
  updated_at TIMESTAMP NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
