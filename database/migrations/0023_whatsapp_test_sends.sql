-- Resultado de los mensajes de prueba de WhatsApp (Meta reporta entregado/leído/falló por webhook).
CREATE TABLE IF NOT EXISTS whatsapp_test_sends (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    provider_message_id VARCHAR(128) NULL,
    phone_masked VARCHAR(20) NOT NULL,
    template VARCHAR(80) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'sent',
    error VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY wts_org (organization_id, id),
    KEY wts_msg (provider_message_id),
    CONSTRAINT wts_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
