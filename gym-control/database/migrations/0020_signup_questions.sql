-- Pre-registro: la foto de la identificación con lectura automática es opcional por gimnasio (apagada de inicio),
-- y se agregan las preguntas de lesiones y de la razón por la que se inscribe.
ALTER TABLE organizations ADD COLUMN signup_id_scan TINYINT(1) NOT NULL DEFAULT 0 AFTER signup_key;
ALTER TABLE member_signups
  ADD COLUMN has_injury TINYINT(1) NULL AFTER health_notes,
  ADD COLUMN injury_notes VARCHAR(500) NULL AFTER has_injury,
  ADD COLUMN join_reasons VARCHAR(255) NULL AFTER injury_notes;
