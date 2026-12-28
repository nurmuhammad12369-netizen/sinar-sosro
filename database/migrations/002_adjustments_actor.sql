-- Migrasi 002. HANYA untuk database yang SUDAH diimpor dari schema.sql versi Tahap 2 (sebelum 2026.10.18.001).
-- Database baru dari schema.sql terbaru TIDAK perlu (dan tidak boleh) menjalankan file ini.
-- Cek lebih dulu:  SELECT version FROM schema_migrations;   (bila ada '2026.10.18.001', lewati file ini)
USE sinar_sosro_gudang;
ALTER TABLE stock_adjustments
  MODIFY admin_id INT UNSIGNED NULL,
  ADD COLUMN api_user_id INT UNSIGNED NULL COMMENT 'pelaku dari aplikasi petugas (mis. selisih repacking)' AFTER admin_id,
  ADD CONSTRAINT fk_adj_api FOREIGN KEY (api_user_id) REFERENCES api_users (id);
ALTER TABLE stock_units
  MODIFY source_type ENUM('OPENING','RECEIPT','TRANSFER','REPACKING','ADJUSTMENT') NOT NULL;
INSERT INTO schema_migrations (version, description)
VALUES ('2026.10.18.001', 'stock_adjustments: admin_id nullable + api_user_id; stock_units.source_type + ADJUSTMENT');
