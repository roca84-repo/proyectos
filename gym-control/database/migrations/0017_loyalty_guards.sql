-- El libro de puntos no se modifica ni se borra: los ajustes son movimientos nuevos.
-- @optional
CREATE TRIGGER loyalty_ledger_no_update BEFORE UPDATE ON loyalty_ledger
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de puntos no se modifican';
-- @statement
CREATE TRIGGER loyalty_ledger_no_delete BEFORE DELETE ON loyalty_ledger
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de puntos no se eliminan';
