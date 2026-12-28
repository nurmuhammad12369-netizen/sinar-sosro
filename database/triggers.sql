-- =====================================================================
-- database/triggers.sql  -- impor SETELAH schema.sql
-- Menjaga ledger dan audit log bersifat append-only (tidak bisa UPDATE/DELETE),
-- bahkan dari phpMyAdmin atau bug aplikasi.
-- Catatan phpMyAdmin: file ini memakai DELIMITER; pakai tab "Impor" (bukan kotak SQL),
-- atau isi kolom "Delimiter" pada tab SQL dengan $$ bila menempel manual.
-- =====================================================================
USE sinar_sosro_gudang;

DROP TRIGGER IF EXISTS trg_stock_movements_no_update;
DROP TRIGGER IF EXISTS trg_stock_movements_no_delete;
DROP TRIGGER IF EXISTS trg_audit_logs_no_update;
DROP TRIGGER IF EXISTS trg_audit_logs_no_delete;

DELIMITER $$

CREATE TRIGGER trg_stock_movements_no_update BEFORE UPDATE ON stock_movements
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements bersifat append-only: gunakan REVERSAL/ADJUSTMENT';
END$$

CREATE TRIGGER trg_stock_movements_no_delete BEFORE DELETE ON stock_movements
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements bersifat append-only: gunakan REVERSAL/ADJUSTMENT';
END$$

CREATE TRIGGER trg_audit_logs_no_update BEFORE UPDATE ON audit_logs
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs bersifat append-only';
END$$

CREATE TRIGGER trg_audit_logs_no_delete BEFORE DELETE ON audit_logs
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs bersifat append-only';
END$$

DELIMITER ;
