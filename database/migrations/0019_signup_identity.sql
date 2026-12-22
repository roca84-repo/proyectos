-- Pre-registro: foto del socio e imagen de su identificación (INE o credencial de estudiante).
-- Los archivos viven en storage/app/private y solo los ve el personal. Al aprobar pasan al expediente del socio;
-- al rechazar se borran.
ALTER TABLE member_signups
  ADD COLUMN photo_path VARCHAR(255) NULL AFTER health_notes,
  ADD COLUMN id_doc_path VARCHAR(255) NULL AFTER photo_path,
  ADD COLUMN id_doc_type VARCHAR(12) NULL AFTER id_doc_path,
  ADD COLUMN curp VARCHAR(18) NULL AFTER id_doc_type,
  ADD COLUMN ocr_fields JSON NULL AFTER curp,
  ADD CONSTRAINT msu_doc_type_chk CHECK (id_doc_type IS NULL OR id_doc_type IN ('ine','estudiante','otra'));
