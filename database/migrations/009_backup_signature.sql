-- Migrasi 009: jenis notifikasi backup, pengaturan tanda tangan laporan, dan pengaturan backup database.
-- Backup database sebelum menjalankan. Jalankan sekali saja.
USE sinar_sosro_gudang;

-- Bila migrasi 009 versi lama sempat dijalankan: buang notifikasi jenis yang sudah tidak dipakai.
DELETE FROM notifications WHERE type IN ('KEDALUWARSA', 'STOK_MAKSIMUM');

ALTER TABLE notifications
  MODIFY COLUMN type ENUM('JADWAL_TERLEWAT','SUHU_LUAR_BATAS','KELEMBAPAN_LUAR_BATAS','STOK_MINIMUM',
                          'STOK_TIDAK_CUKUP','OPNAME_SELISIH','KONFLIK_TRANSAKSI','SHIFT_TIDAK_TERCAKUP','BACKUP','SISTEM') NOT NULL;

INSERT IGNORE INTO app_settings (setting_key, setting_value, description) VALUES
  ('sign_role_1', 'Dibuat oleh', 'Judul kolom tanda tangan 1 pada laporan cetak'),
  ('sign_title_1', 'Admin / Petugas', 'Jabatan kolom tanda tangan 1'),
  ('sign_name_1', '', 'Nama penanda tangan 1 (kosong = garis titik-titik)'),
  ('sign_role_2', 'Diperiksa oleh', 'Judul kolom tanda tangan 2'),
  ('sign_title_2', 'Supervisor', 'Jabatan kolom tanda tangan 2'),
  ('sign_name_2', '', 'Nama penanda tangan 2'),
  ('sign_role_3', 'Disetujui oleh', 'Judul kolom tanda tangan 3'),
  ('sign_title_3', 'Kepala Gudang', 'Jabatan kolom tanda tangan 3'),
  ('sign_name_3', '', 'Nama penanda tangan 3'),
  ('backup_keep', '14', 'Jumlah file backup terbaru yang disimpan'),
  ('backup_dir', '', 'Folder backup (kosong = storage/backups). Disarankan folder di disk/flashdisk lain');

INSERT IGNORE INTO schema_migrations (version, description)
VALUES ('2026.11.02.001', 'Notifikasi backup, tanda tangan laporan, pengaturan backup');
