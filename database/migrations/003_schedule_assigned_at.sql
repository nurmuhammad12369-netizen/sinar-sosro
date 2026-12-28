-- Migrasi 003. HANYA untuk database yang SUDAH diimpor sebelum versi 2026.10.19.001 (jalankan 002 lebih dulu bila belum).
-- Database baru dari schema.sql terbaru TIDAK perlu (dan tidak boleh) menjalankan file ini.
-- Cek:  SELECT version FROM schema_migrations;   (bila ada '2026.10.19.001', lewati file ini)
USE sinar_sosro_gudang;
ALTER TABLE temp_schedule_devices
  ADD COLUMN assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'slot sebelum waktu ini tidak dibuat (cegah TERLEWAT retroaktif)';
INSERT INTO schema_migrations (version, description) VALUES ('2026.10.19.001', 'temp_schedule_devices.assigned_at');
