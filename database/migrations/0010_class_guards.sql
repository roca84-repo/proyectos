-- Los consumos de sesiones no se modifican ni se borran: si hubo un error, recepción devuelve la sesión con un ajuste auditado.
-- @optional
CREATE TRIGGER class_consumptions_no_update BEFORE UPDATE ON class_consumptions
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los consumos de sesiones no se modifican';
-- @statement
CREATE TRIGGER class_consumptions_no_delete BEFORE DELETE ON class_consumptions
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los consumos de sesiones no se eliminan';
