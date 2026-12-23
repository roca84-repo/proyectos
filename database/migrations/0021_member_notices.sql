-- Avisos por WhatsApp enviados a mano (liga wa.me desde el celular del gimnasio, sin costo).
CREATE TABLE member_notices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  member_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(20) NOT NULL,
  sent_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY notices_member (organization_id, member_id, kind, created_at),
  CONSTRAINT notices_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT notices_member_fk FOREIGN KEY (organization_id, member_id) REFERENCES members(organization_id, id) ON DELETE CASCADE,
  CONSTRAINT notices_kind_chk CHECK (kind IN ('por_vencer','vencidos','cumple'))
) ENGINE=InnoDB;

ALTER TABLE organizations ADD COLUMN notice_templates JSON NULL;
