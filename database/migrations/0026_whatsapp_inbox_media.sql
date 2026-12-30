-- Fotos, documentos, audios y videos recibidos en la Bandeja de WhatsApp (se descargan de Meta la primera vez que se ven).
ALTER TABLE whatsapp_chat_messages
    ADD COLUMN media_id VARCHAR(128) NULL AFTER body,
    ADD COLUMN media_mime VARCHAR(100) NULL AFTER media_id,
    ADD COLUMN media_name VARCHAR(200) NULL AFTER media_mime,
    ADD COLUMN media_path VARCHAR(255) NULL AFTER media_name,
    ADD COLUMN media_size INT UNSIGNED NULL AFTER media_path;
