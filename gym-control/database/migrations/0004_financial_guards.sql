-- Reglas financieras inviolables a nivel base de datos (además de la aplicación).
-- Si el hosting no permite triggers, quedan las validaciones de la aplicación.
-- @optional
CREATE TRIGGER payments_no_delete BEFORE DELETE ON payments
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los pagos no se eliminan; usa un reverso autorizado';
-- @statement
CREATE TRIGGER payment_applications_no_delete BEFORE DELETE ON payment_applications
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las aplicaciones de pago no se eliminan';
-- @statement
CREATE TRIGGER payments_amount_locked BEFORE UPDATE ON payments
FOR EACH ROW BEGIN
  IF NEW.amount <> OLD.amount OR NEW.member_id <> OLD.member_id OR NEW.paid_at <> OLD.paid_at OR NEW.folio <> OLD.folio
     OR NEW.cash_session_id <> OLD.cash_session_id OR NEW.payment_method_id <> OLD.payment_method_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Un pago confirmado no se modifica';
  END IF;
  IF OLD.status = 'reversed' AND NEW.status <> 'reversed' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Un reverso no se deshace';
  END IF;
END;
-- @statement
CREATE TRIGGER cash_sessions_closed_locked BEFORE UPDATE ON cash_sessions
FOR EACH ROW BEGIN
  IF OLD.status = 'closed' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Un corte cerrado no se modifica';
  END IF;
END;
-- @statement
CREATE TRIGGER cash_movements_no_change BEFORE UPDATE ON cash_movements
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de caja no se modifican';
-- @statement
CREATE TRIGGER cash_movements_no_delete BEFORE DELETE ON cash_movements
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de caja no se eliminan';
-- @statement
CREATE TRIGGER cash_movements_closed_session BEFORE INSERT ON cash_movements
FOR EACH ROW BEGIN
  IF (SELECT status FROM cash_sessions WHERE id = NEW.cash_session_id) = 'closed' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No se registran movimientos en un corte cerrado';
  END IF;
END;
-- @statement
CREATE TRIGGER membership_periods_no_update BEFORE UPDATE ON membership_periods
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las vigencias históricas no se modifican';
-- @statement
CREATE TRIGGER membership_periods_no_delete BEFORE DELETE ON membership_periods
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las vigencias históricas no se eliminan';
