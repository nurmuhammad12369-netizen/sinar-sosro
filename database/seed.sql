-- =====================================================================
-- database/seed.sql  -- impor SETELAH schema.sql dan triggers.sql
-- Hanya data referensi dan konfigurasi awal. TIDAK ada bahan, supplier, saldo,
-- transaksi, atau hasil suhu palsu.
-- =====================================================================
USE sinar_sosro_gudang;
SET NAMES utf8mb4;

-- Admin awal. Password awal SGSPANDAAN disimpan sebagai bcrypt (password_hash PHP).
-- must_change_password = 1: login pertama WAJIB mengganti password.
INSERT INTO admins (email, full_name, password_hash, must_change_password, is_active)
VALUES ('admin@sinarsosro.com', 'Administrator',
        '$2y$12$6eITh6KmmpQXHUUtmwKPH.Tf6FNkt09IuzIsq7LGXMV7/qUqKbnZq', 1, 1);

INSERT INTO warehouses (code, name) VALUES
 ('G1','Gudang 1'),('G2','Gudang 2'),('G3','Gudang 3'),
 ('G4','Gudang 4'),('G5','Gudang 5'),('G6','Gudang 6');

INSERT INTO material_categories (code, name) VALUES
 ('BAHAN_BAKU','BAHAN BAKU'),('BAHAN_PENDUKUNG','BAHAN PENDUKUNG');

INSERT INTO units (code, name, decimals) VALUES
 ('PCS','pcs',0),('LITER','liter',3),('ROLL','roll',0);

INSERT INTO container_types (code, name) VALUES
 ('PALLET','PALLET'),('NICKTANNER','NICKTANNER');

-- Shift contoh (dapat diubah admin). PERHATIAN: ada celah 05.00-08.00 yang tidak tercakup;
-- halaman Master Shift akan memperingatkan, dan transaksi di celah itu bertanda shift_id NULL.
INSERT INTO shifts (shift_no, name, start_time, end_time, effective_from) VALUES
 (1,'Shift 1','08:00:00','16:00:00','2000-01-01'),
 (2,'Shift 2','16:00:00','23:00:00','2000-01-01'),
 (3,'Shift 3','23:00:00','05:00:00','2000-01-01');

-- Standar awal (nilai MAKSIMUM dari kebutuhan; ambang WASPADA adalah asumsi, silakan ubah di menu).
INSERT INTO temp_standards (code, name, temp_warn, temp_max, hum_warn, hum_max, notes) VALUES
 ('STD-G2G3','G2 Preform & G3 Karton', 28.00, 30.00, 75.00, 80.00, 'Maks 30 C / 80% RH'),
 ('STD-G4',  'G4 Label & kelompok terkait', 33.00, 35.00, 75.00, 80.00, 'Maks 35 C / 80% RH');

INSERT INTO temp_schedules (name, schedule_time, early_enabled, early_minutes, grace_minutes, missed_after_minutes) VALUES
 ('Pemeriksaan 08.00','08:00:00',1,10,15,60),
 ('Pemeriksaan 12.00','12:00:00',1,10,15,60),
 ('Pemeriksaan 15.30','15:30:00',1,10,15,60);

INSERT INTO app_settings (setting_key, setting_value, description) VALUES
 ('app_name',              'SINAR SOSRO - WAREHOUSE & TEMPERATURE MONITORING SYSTEM', 'Nama aplikasi'),
 ('company_name',          'PT. Sinar Sosro KPB Pandaan', 'Nama perusahaan'),
 ('timezone',              'Asia/Jakarta', 'Zona waktu pabrik'),
 ('login_max_attempts',    '5',  'Gagal login maksimum sebelum dikunci'),
 ('login_lock_minutes',    '15', 'Lama penguncian login (menit)'),
 ('api_token_ttl_hours',   '12', 'Masa berlaku token petugas (jam)'),
 ('temp_late_data_minutes','30', 'Data suhu dianggap terlambat bila received_at - measured_at melebihi ini'),
 ('photo_storage_mode',    'NONE', 'NONE = foto tidak disimpan | TEMPORARY = simpan sementara | KEEP = simpan'),
 ('photo_retention_days',  '7',  'Retensi foto bila mode TEMPORARY'),
 ('photo_max_kb',          '1024','Ukuran foto maksimum (KB) bila upload diaktifkan'),
 ('low_stock_notifications','1', '1 = buat notifikasi stok di bawah minimum'),
 ('schedule_check_on_dashboard','1','1 = dashboard juga memicu pemeriksaan jadwal ringan');
