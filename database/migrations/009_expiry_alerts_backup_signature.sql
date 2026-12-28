-- Migrasi 009: kedaluwarsa (FEFO), notifikasi stok maksimum/kedaluwarsa/backup, pengaturan tanda tangan laporan.
-- Backup database sebelum menjalankan. Jalankan sekali saja.
USE sinar_sosro_gudang;

ALTER TABLE materials
  ADD COLUMN shelf_life_days SMALLINT UNSIGNED NULL COMMENT 'masa simpan (hari) sejak tanggal produksi; dipakai bila unit tidak punya tanggal kedaluwarsa' AFTER max_stock;

ALTER TABLE stock_units
  ADD COLUMN expiry_date DATE NULL COMMENT 'tanggal kedaluwarsa; NULL = hitung dari production_date + masa simpan bahan bila ada' AFTER production_date,
  ADD KEY ix_units_expiry (expiry_date);

ALTER TABLE notifications
  MODIFY COLUMN type ENUM('JADWAL_TERLEWAT','SUHU_LUAR_BATAS','KELEMBAPAN_LUAR_BATAS','STOK_MINIMUM','STOK_MAKSIMUM','KEDALUWARSA',
                          'STOK_TIDAK_CUKUP','OPNAME_SELISIH','KONFLIK_TRANSAKSI','SHIFT_TIDAK_TERCAKUP','BACKUP','SISTEM') NOT NULL;

INSERT IGNORE INTO app_settings (setting_key, setting_value, description) VALUES
  ('expiry_warning_days', '30', 'Peringatan kedaluwarsa: berapa hari sebelum tanggal kedaluwarsa'),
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

INSERT INTO schema_migrations (version, description)
VALUES ('2026.11.02.001', 'Kedaluwarsa/FEFO, notifikasi stok maks & kedaluwarsa & backup, tanda tangan laporan');
