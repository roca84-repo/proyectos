-- Inmutabilidad del kardex y de las ventas confirmadas (además de la aplicación).
-- @optional
CREATE TRIGGER inventory_movements_no_update BEFORE UPDATE ON inventory_movements
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El kardex no se modifica';
-- @statement
CREATE TRIGGER inventory_movements_no_delete BEFORE DELETE ON inventory_movements
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El kardex no se elimina';
-- @statement
CREATE TRIGGER sales_no_delete BEFORE DELETE ON sales
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las ventas no se eliminan; usa una devolución';
-- @statement
CREATE TRIGGER sales_locked BEFORE UPDATE ON sales
FOR EACH ROW BEGIN
  IF NEW.total <> OLD.total OR NEW.subtotal <> OLD.subtotal OR NEW.discount <> OLD.discount OR NEW.folio <> OLD.folio
     OR NEW.cash_session_id <> OLD.cash_session_id OR NEW.payment_method_id <> OLD.payment_method_id OR NEW.created_at <> OLD.created_at
     OR NEW.refunded < OLD.refunded THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Una venta confirmada no se modifica';
  END IF;
END;
-- @statement
CREATE TRIGGER sale_items_no_delete BEFORE DELETE ON sale_items
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las partidas de una venta no se eliminan';
-- @statement
CREATE TRIGGER sale_returns_no_change BEFORE UPDATE ON sale_returns
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las devoluciones no se modifican';
-- @statement
CREATE TRIGGER sale_returns_no_delete BEFORE DELETE ON sale_returns
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las devoluciones no se eliminan';
