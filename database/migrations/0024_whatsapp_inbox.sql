-- Bandeja de WhatsApp: mensajes que los clientes escriben al número del gimnasio y respuestas del personal.
CREATE TABLE IF NOT EXISTS whatsapp_chats (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    wa_id VARCHAR(20) NOT NULL,
    contact_name VARCHAR(120) NULL,
    member_id BIGINT UNSIGNED NULL,
    last_message_at DATETIME NOT NULL,
    last_inbound_at DATETIME NULL,
    last_preview VARCHAR(200) NULL,
    unread INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY wch_org_wa (organization_id, wa_id),
    KEY wch_org_last (organization_id, last_message_at),
    CONSTRAINT wch_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    CONSTRAINT wch_member_fk FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS whatsapp_chat_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    organization_id BIGINT UNSIGNED NOT NULL,
    chat_id BIGINT UNSIGNED NOT NULL,
    direction VARCHAR(3) NOT NULL,
    type VARCHAR(20) NOT NULL DEFAULT 'text',
    body TEXT NULL,
    provider_message_id VARCHAR(128) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'received',
    error VARCHAR(500) NULL,
    user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY wcm_org_msg (organization_id, provider_message_id),
    KEY wcm_chat (chat_id, id),
    CONSTRAINT wcm_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    CONSTRAINT wcm_chat_fk FOREIGN KEY (chat_id) REFERENCES whatsapp_chats(id) ON DELETE CASCADE,
    CONSTRAINT wcm_dir_chk CHECK (direction IN ('in','out'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
