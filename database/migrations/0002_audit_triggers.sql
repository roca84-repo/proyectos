-- Bitácora inmutable a nivel base de datos.
-- Si el hosting no concede el privilegio TRIGGER, el migrador registra una advertencia
-- y la protección queda en la aplicación + hash encadenado (ver docs/01-arquitectura.md §8).
-- @optional
CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs es de solo inserción';
-- @statement
CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs es de solo inserción';
