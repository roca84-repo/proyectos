-- El historial de accesos no se modifica ni se borra desde la aplicación.
-- @optional
CREATE TRIGGER access_events_no_update BEFORE UPDATE ON access_events
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El historial de accesos no se modifica';
-- @statement
CREATE TRIGGER access_events_no_delete BEFORE DELETE ON access_events
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El historial de accesos no se elimina';
