-- Stock opname dapat dibuat dan dihitung dari aplikasi (petugas); persetujuan tetap di website admin.
-- Jalankan SEKALI (backup database dulu).
USE sinar_sosro_gudang;

ALTER TABLE stock_opname_sessions
  MODIFY COLUMN admin_id INT UNSIGNED NULL,
  ADD COLUMN api_user_id INT UNSIGNED NULL COMMENT 'petugas aplikasi pembuat sesi' AFTER admin_id,
  ADD CONSTRAINT fk_opname_api_user FOREIGN KEY (api_user_id) REFERENCES api_users (id);

INSERT IGNORE INTO schema_migrations (version, description)
VALUES ('2026.11.03.001', 'Stock opname dari aplikasi');
