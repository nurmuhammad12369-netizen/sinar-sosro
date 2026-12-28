-- =====================================================================
-- SINAR SOSRO - WAREHOUSE & TEMPERATURE MONITORING SYSTEM
-- PT. Sinar Sosro KPB Pandaan
-- database/schema.sql  (Tahap 2)  -- MySQL 5.7+/8.x atau MariaDB 10.4+ (XAMPP)
--
-- Prinsip:
--  * stock_movements = LEDGER append-only = sumber kebenaran stok.
--  * stock_balances  = saldo berjalan (diubah hanya dalam transaksi DB yang sama dengan ledger).
--  * stock_units     = isi aktual tiap PALLET / NICKTANNER.
--  * stock_daily_snapshots = cache performa, selalu dapat dibangun ulang dari ledger.
--  * Semua FK memakai RESTRICT (default): histori tidak hilang karena penghapusan master.
--  * Kuantitas DECIMAL(18,3), tidak ada FLOAT.
--  * Waktu disimpan sebagai DATETIME lokal Asia/Jakarta (aplikasi menjalankan SET time_zone='+07:00').
-- Setelah impor schema.sql, impor triggers.sql, lalu seed.sql.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS sinar_sosro_gudang
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE sinar_sosro_gudang;

-- ---------------------------------------------------------------------
-- 0. UTILITAS SISTEM
-- ---------------------------------------------------------------------
CREATE TABLE schema_migrations (
  version     VARCHAR(40)  NOT NULL,
  description VARCHAR(255) NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE app_settings (
  setting_key   VARCHAR(80)  NOT NULL,
  setting_value VARCHAR(500) NOT NULL,
  description   VARCHAR(255) NULL,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Penomoran dokumen atomik: SELECT ... FOR UPDATE pada (doc_type, period)
CREATE TABLE document_sequences (
  doc_type VARCHAR(20)  NOT NULL,
  period   CHAR(6)      NOT NULL COMMENT 'YYYYMM',
  last_no  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (doc_type, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 1. AKUN
-- ---------------------------------------------------------------------
CREATE TABLE admins (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  email                VARCHAR(190) NOT NULL,
  full_name            VARCHAR(120) NOT NULL,
  password_hash        VARCHAR(255) NOT NULL COMMENT 'password_hash() PHP, bukan plaintext',
  must_change_password TINYINT(1)   NOT NULL DEFAULT 1,
  is_active            TINYINT(1)   NOT NULL DEFAULT 1,
  failed_attempts      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until         DATETIME     NULL,
  last_login_at        DATETIME     NULL,
  password_changed_at  DATETIME     NULL,
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_admins_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email        VARCHAR(190) NOT NULL,
  ip_address   VARCHAR(45)  NOT NULL,
  success      TINYINT(1)   NOT NULL DEFAULT 0,
  attempted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_login_email_time (email, attempted_at),
  KEY ix_login_ip_time (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Petugas lapangan (akun API untuk aplikasi Flutter). Bukan akun web.
CREATE TABLE api_users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(60)  NOT NULL,
  full_name     VARCHAR(120) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  last_login_at DATETIME     NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_api_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE api_tokens (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  api_user_id  INT UNSIGNED NOT NULL,
  token_hash   CHAR(64)     NOT NULL COMMENT 'SHA-256 dari token; token asli tidak disimpan',
  device_label VARCHAR(100) NULL,
  ip_address   VARCHAR(45)  NULL,
  expires_at   DATETIME     NOT NULL,
  revoked_at   DATETIME     NULL,
  last_used_at DATETIME     NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_api_tokens_hash (token_hash),
  KEY ix_api_tokens_user (api_user_id),
  CONSTRAINT fk_api_tokens_user FOREIGN KEY (api_user_id) REFERENCES api_users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. AUDIT & NOTIFIKASI
-- ---------------------------------------------------------------------
-- Tanpa FK agar histori tidak ikut hilang. Jangan pernah mencatat password/token.
CREATE TABLE audit_logs (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_type  ENUM('ADMIN','API','SYSTEM') NOT NULL,
  actor_id    INT UNSIGNED NULL,
  actor_label VARCHAR(120) NULL,
  action      VARCHAR(60)  NOT NULL,
  entity_type VARCHAR(60)  NULL,
  entity_id   BIGINT UNSIGNED NULL,
  description VARCHAR(500) NULL,
  old_values  TEXT         NULL,
  new_values  TEXT         NULL,
  ip_address  VARCHAR(45)  NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_audit_time (created_at),
  KEY ix_audit_entity (entity_type, entity_id),
  KEY ix_audit_action (action),
  KEY ix_audit_actor (actor_type, actor_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  type       ENUM('JADWAL_TERLEWAT','SUHU_LUAR_BATAS','KELEMBAPAN_LUAR_BATAS','STOK_MINIMUM','BACKUP',
                  'STOK_TIDAK_CUKUP','OPNAME_SELISIH','KONFLIK_TRANSAKSI','SHIFT_TIDAK_TERCAKUP','SISTEM') NOT NULL,
  severity   ENUM('INFO','WARNING','CRITICAL') NOT NULL DEFAULT 'INFO',
  title      VARCHAR(150) NOT NULL,
  message    VARCHAR(500) NOT NULL,
  ref_type   VARCHAR(40)  NULL,
  ref_id     BIGINT UNSIGNED NULL,
  dedupe_key VARCHAR(120) NULL COMMENT 'mencegah notifikasi ganda untuk kejadian yang sama',
  is_read    TINYINT(1)   NOT NULL DEFAULT 0,
  read_at    DATETIME     NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_notif_dedupe (dedupe_key),
  KEY ix_notif_read (is_read, created_at),
  KEY ix_notif_type (type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Idempotensi: request ulang (mis. LAN putus) mengembalikan hasil yang sama, bukan transaksi baru.
CREATE TABLE idempotency_keys (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_id    VARCHAR(64)  NOT NULL,
  endpoint      VARCHAR(100) NOT NULL,
  request_hash  CHAR(64)     NOT NULL COMMENT 'hash payload; request_id sama + payload beda => 409',
  actor_type    ENUM('ADMIN','API') NOT NULL,
  actor_id      INT UNSIGNED NOT NULL,
  state         ENUM('PROCESSING','DONE') NOT NULL DEFAULT 'PROCESSING',
  http_status   SMALLINT UNSIGNED NULL,
  response_body MEDIUMTEXT   NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_idem_request (request_id),
  KEY ix_idem_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. MASTER DATA
-- ---------------------------------------------------------------------
CREATE TABLE warehouses (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code       VARCHAR(20)  NOT NULL,
  name       VARCHAR(100) NOT NULL,
  notes      VARCHAR(255) NULL,
  is_active  TINYINT(1)   NOT NULL DEFAULT 1,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_warehouses_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lokasi/rak: dicatat terpisah dari jenis wadah (PALLET/NICKTANNER).
CREATE TABLE locations (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  warehouse_id INT UNSIGNED NOT NULL,
  code         VARCHAR(30)  NOT NULL,
  name         VARCHAR(100) NULL,
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_locations_wh_code (warehouse_id, code),
  CONSTRAINT fk_locations_wh FOREIGN KEY (warehouse_id) REFERENCES warehouses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE material_categories (
  id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(30)  NOT NULL,
  name VARCHAR(80)  NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_matcat_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satuan isi (pcs, liter, roll, ...). Fleksibel, ditambah admin. Berbeda dari jenis wadah.
CREATE TABLE units (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code        VARCHAR(20)  NOT NULL,
  name        VARCHAR(60)  NOT NULL,
  decimals    TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'jumlah desimal yang diizinkan (0-3)',
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_units_code (code),
  CONSTRAINT chk_units_decimals CHECK (decimals <= 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jenis wadah stok: HANYA PALLET dan NICKTANNER (di-seed; UI tidak menyediakan penambahan).
CREATE TABLE container_types (
  id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(20)  NOT NULL,
  name VARCHAR(60)  NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_container_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE suppliers (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code       VARCHAR(30)  NOT NULL,
  name       VARCHAR(150) NOT NULL,
  address    VARCHAR(255) NULL,
  phone      VARCHAR(40)  NULL,
  is_active  TINYINT(1)   NOT NULL DEFAULT 1,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_suppliers_code (code),
  KEY ix_suppliers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shift boleh melewati tengah malam (start_time > end_time).
-- Perubahan jadwal = baris baru dengan effective_from baru; baris lama dinonaktifkan/dibatasi.
-- Transaksi menyimpan shift_id saat posting, jadi histori tidak berubah.
CREATE TABLE shifts (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  shift_no       TINYINT UNSIGNED NOT NULL COMMENT '1, 2, 3',
  name           VARCHAR(40)  NOT NULL,
  start_time     TIME         NOT NULL,
  end_time       TIME         NOT NULL COMMENT 'eksklusif; boleh < start_time (lintas tengah malam)',
  effective_from DATE         NOT NULL,
  effective_to   DATE         NULL COMMENT 'NULL = masih berlaku',
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shifts_no_from (shift_no, effective_from),
  CONSTRAINT chk_shifts_no CHECK (shift_no BETWEEN 1 AND 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE materials (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code               VARCHAR(40)  NOT NULL,
  name               VARCHAR(150) NOT NULL,
  category_id        INT UNSIGNED NOT NULL,
  primary_warehouse_id INT UNSIGNED NULL COMMENT 'gudang utama (tidak mengunci; bahan bisa disimpan di gudang lain)',
  unit_id            INT UNSIGNED NOT NULL,
  container_type_id  INT UNSIGNED NULL,
  container_capacity DECIMAL(18,3) NULL COMMENT 'kapasitas standar per wadah; wadah aktual boleh berbeda',
  min_stock          DECIMAL(18,3) NULL COMMENT 'batas minimum (opsional), dalam satuan bahan',
  max_stock          DECIMAL(18,3) NULL COMMENT 'batas maksimum (opsional), dalam satuan bahan',
  qr_code            VARCHAR(60)  NOT NULL COMMENT 'identifier stabil, TIDAK berisi saldo; 1 bahan = 1 QR',
  is_active          TINYINT(1)   NOT NULL DEFAULT 1,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_materials_code (code),
  UNIQUE KEY uq_materials_qr (qr_code),
  KEY ix_materials_name (name),
  KEY ix_materials_cat (category_id, is_active),
  CONSTRAINT fk_materials_cat  FOREIGN KEY (category_id) REFERENCES material_categories (id),
  CONSTRAINT fk_materials_wh   FOREIGN KEY (primary_warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT fk_materials_unit FOREIGN KEY (unit_id) REFERENCES units (id),
  CONSTRAINT fk_materials_ctype FOREIGN KEY (container_type_id) REFERENCES container_types (id),
  CONSTRAINT chk_materials_cap CHECK (container_capacity IS NULL OR container_capacity > 0),
  CONSTRAINT chk_materials_min CHECK (min_stock IS NULL OR min_stock >= 0),
  CONSTRAINT chk_materials_max CHECK (max_stock IS NULL OR max_stock >= 0),
  CONSTRAINT chk_materials_stock_range CHECK (min_stock IS NULL OR max_stock IS NULL OR max_stock >= min_stock)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 4. SALDO & WADAH
-- ---------------------------------------------------------------------
-- Satu baris per kombinasi bahan + supplier + gudang + lokasi + status mutu.
-- supplier_id / location_id NULL = tidak dirinci (tanpa membuat supplier palsu).
CREATE TABLE stock_balances (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  material_id    INT UNSIGNED NOT NULL,
  supplier_id    INT UNSIGNED NULL,
  warehouse_id   INT UNSIGNED NOT NULL,
  location_id    INT UNSIGNED NULL,
  quality_status ENUM('LAYAK','RUSAK') NOT NULL DEFAULT 'LAYAK',
  qty            DECIMAL(18,3) NOT NULL DEFAULT 0.000,
  supplier_key   INT UNSIGNED GENERATED ALWAYS AS (IFNULL(supplier_id, 0)) STORED,
  location_key   INT UNSIGNED GENERATED ALWAYS AS (IFNULL(location_id, 0)) STORED,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_balance_dim (material_id, supplier_key, warehouse_id, location_key, quality_status),
  KEY ix_balance_wh (warehouse_id, material_id),
  KEY ix_balance_supplier (supplier_id),
  CONSTRAINT fk_balance_mat FOREIGN KEY (material_id)  REFERENCES materials (id),
  CONSTRAINT fk_balance_sup FOREIGN KEY (supplier_id)  REFERENCES suppliers (id),
  CONSTRAINT fk_balance_wh  FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT fk_balance_loc FOREIGN KEY (location_id)  REFERENCES locations (id),
  CONSTRAINT chk_balance_qty CHECK (qty >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Isi aktual tiap pallet/nicktanner. Wadah tidak harus penuh.
CREATE TABLE stock_units (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  balance_id        BIGINT UNSIGNED NOT NULL,
  material_id       INT UNSIGNED NOT NULL,
  container_type_id INT UNSIGNED NOT NULL,
  label             VARCHAR(60)  NULL COMMENT 'penomoran wadah, mis. PLT-0001',
  qr_code           VARCHAR(80)  NOT NULL COMMENT 'identitas QR unik per unit wadah, bukan kode bahan',
  production_line   VARCHAR(40)  NULL,
  production_shift  VARCHAR(40)  NULL,
  formation_code    VARCHAR(40)  NULL,
  batch_no          VARCHAR(80)  NULL,
  production_date   DATE         NULL,
  coding_start      TIME         NULL,
  coding_end        TIME         NULL,
  qty_initial       DECIMAL(18,3) NOT NULL,
  qty_remaining     DECIMAL(18,3) NOT NULL,
  status            ENUM('ACTIVE','EMPTY','VOID') NOT NULL DEFAULT 'ACTIVE',
  source_type       ENUM('OPENING','RECEIPT','TRANSFER','REPACKING','ADJUSTMENT') NOT NULL,
  source_id         BIGINT UNSIGNED NOT NULL,
  packaging_note    VARCHAR(255) NULL COMMENT 'mis. rincian jerigen untuk bahan kimia (bukan jenis wadah)',
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_units_balance (balance_id, status),
  KEY ix_units_material (material_id, status),
  KEY ix_units_source (source_type, source_id),
  UNIQUE KEY uq_stock_units_qr (qr_code),
  CONSTRAINT fk_units_balance FOREIGN KEY (balance_id) REFERENCES stock_balances (id),
  CONSTRAINT fk_units_mat     FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_units_ctype   FOREIGN KEY (container_type_id) REFERENCES container_types (id),
  CONSTRAINT chk_units_qty CHECK (qty_initial > 0 AND qty_remaining >= 0 AND qty_remaining <= qty_initial)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. LEDGER (append-only; lihat triggers.sql)
-- ---------------------------------------------------------------------
-- qty_signed > 0 menambah saldo, < 0 mengurangi. Koreksi = baris REVERSAL / ADJUSTMENT baru.
CREATE TABLE stock_movements (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  movement_type  ENUM('OPENING','RECEIPT','ISSUE','TRANSFER_OUT','TRANSFER_IN','RETURN_PRODUCTION',
                      'REPACK_OUT','REPACK_IN','ADJUSTMENT','REVERSAL') NOT NULL,
  balance_id     BIGINT UNSIGNED NOT NULL,
  material_id    INT UNSIGNED NOT NULL,
  supplier_id    INT UNSIGNED NULL,
  warehouse_id   INT UNSIGNED NOT NULL,
  location_id    INT UNSIGNED NULL,
  quality_status ENUM('LAYAK','RUSAK') NOT NULL,
  unit_id        INT UNSIGNED NOT NULL,
  qty_signed     DECIMAL(18,3) NOT NULL,
  balance_after  DECIMAL(18,3) NOT NULL,
  effective_date DATE     NOT NULL COMMENT 'tanggal pembukuan (dasar saldo harian)',
  occurred_at    DATETIME NOT NULL COMMENT 'waktu kejadian menurut server saat posting',
  shift_id       INT UNSIGNED NULL COMMENT 'ditentukan server; NULL bila di luar cakupan shift',
  ref_type       ENUM('OPENING','RECEIPT','ISSUE','TRANSFER','REPACKING','ADJUSTMENT','OPNAME','REVERSAL') NOT NULL,
  ref_id         BIGINT UNSIGNED NOT NULL,
  reversal_of_id BIGINT UNSIGNED NULL,
  admin_id       INT UNSIGNED NULL,
  api_user_id    INT UNSIGNED NULL,
  notes          VARCHAR(500) NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mov_reversal (reversal_of_id),
  KEY ix_mov_date_mat (effective_date, material_id),
  KEY ix_mov_balance (balance_id, id),
  KEY ix_mov_mat_wh (material_id, warehouse_id, effective_date),
  KEY ix_mov_supplier (supplier_id, effective_date),
  KEY ix_mov_shift (shift_id, effective_date),
  KEY ix_mov_ref (ref_type, ref_id),
  KEY ix_mov_type_date (movement_type, effective_date),
  CONSTRAINT fk_mov_balance FOREIGN KEY (balance_id)  REFERENCES stock_balances (id),
  CONSTRAINT fk_mov_mat     FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_mov_sup     FOREIGN KEY (supplier_id) REFERENCES suppliers (id),
  CONSTRAINT fk_mov_wh      FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT fk_mov_loc     FOREIGN KEY (location_id) REFERENCES locations (id),
  CONSTRAINT fk_mov_unit    FOREIGN KEY (unit_id)     REFERENCES units (id),
  CONSTRAINT fk_mov_shift   FOREIGN KEY (shift_id)    REFERENCES shifts (id),
  CONSTRAINT fk_mov_rev     FOREIGN KEY (reversal_of_id) REFERENCES stock_movements (id),
  CONSTRAINT fk_mov_admin   FOREIGN KEY (admin_id)    REFERENCES admins (id),
  CONSTRAINT fk_mov_apiuser FOREIGN KEY (api_user_id) REFERENCES api_users (id),
  CONSTRAINT chk_mov_qty CHECK (qty_signed <> 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Alokasi per wadah untuk satu gerakan (mis. 1 pengeluaran memakai 2 pallet).
CREATE TABLE stock_movement_units (
  movement_id   BIGINT UNSIGNED NOT NULL,
  stock_unit_id BIGINT UNSIGNED NOT NULL,
  qty_signed    DECIMAL(18,3) NOT NULL,
  PRIMARY KEY (movement_id, stock_unit_id),
  KEY ix_mu_unit (stock_unit_id),
  CONSTRAINT fk_mu_mov  FOREIGN KEY (movement_id)   REFERENCES stock_movements (id),
  CONSTRAINT fk_mu_unit FOREIGN KEY (stock_unit_id) REFERENCES stock_units (id),
  CONSTRAINT chk_mu_qty CHECK (qty_signed <> 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6. SALDO AWAL / PEMBUKAAN
-- ---------------------------------------------------------------------
CREATE TABLE opening_balances (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  doc_no         VARCHAR(30)  NOT NULL,
  request_id     VARCHAR(64)  NOT NULL,
  effective_date DATE         NOT NULL COMMENT 'tanggal efektif saldo',
  entered_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'tanggal input (audit)',
  status         ENUM('DRAFT','POSTED') NOT NULL DEFAULT 'DRAFT',
  physical_check_ref VARCHAR(150) NULL COMMENT 'referensi pemeriksaan fisik',
  notes          VARCHAR(500) NULL,
  admin_id       INT UNSIGNED NOT NULL,
  posted_at      DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_opening_doc (doc_no),
  UNIQUE KEY uq_opening_req (request_id),
  KEY ix_opening_date (effective_date),
  CONSTRAINT fk_opening_admin FOREIGN KEY (admin_id) REFERENCES admins (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE opening_balance_items (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  opening_id        BIGINT UNSIGNED NOT NULL,
  material_id       INT UNSIGNED NOT NULL,
  supplier_id       INT UNSIGNED NULL,
  warehouse_id      INT UNSIGNED NOT NULL,
  location_id       INT UNSIGNED NULL,
  quality_status    ENUM('LAYAK','RUSAK') NOT NULL DEFAULT 'LAYAK',
  qty               DECIMAL(18,3) NOT NULL,
  unit_id           INT UNSIGNED NOT NULL,
  container_type_id INT UNSIGNED NULL,
  packaging_note    VARCHAR(255) NULL,
  is_posted         TINYINT(1) NULL COMMENT 'NULL saat draft, 1 saat diposting; unique key mencegah saldo awal ganda',
  supplier_key      INT UNSIGNED GENERATED ALWAYS AS (IFNULL(supplier_id, 0)) STORED,
  location_key      INT UNSIGNED GENERATED ALWAYS AS (IFNULL(location_id, 0)) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_opening_once (material_id, supplier_key, warehouse_id, location_key, quality_status, is_posted),
  KEY ix_obi_opening (opening_id),
  CONSTRAINT fk_obi_opening FOREIGN KEY (opening_id)  REFERENCES opening_balances (id),
  CONSTRAINT fk_obi_mat     FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_obi_sup     FOREIGN KEY (supplier_id) REFERENCES suppliers (id),
  CONSTRAINT fk_obi_wh      FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT fk_obi_loc     FOREIGN KEY (location_id) REFERENCES locations (id),
  CONSTRAINT fk_obi_unit    FOREIGN KEY (unit_id)     REFERENCES units (id),
  CONSTRAINT fk_obi_ctype   FOREIGN KEY (container_type_id) REFERENCES container_types (id),
  CONSTRAINT chk_obi_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE opening_balance_containers (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_id           BIGINT UNSIGNED NOT NULL,
  seq               INT UNSIGNED NOT NULL,
  container_type_id INT UNSIGNED NOT NULL,
  qty               DECIMAL(18,3) NOT NULL COMMENT 'isi aktual wadah',
  stock_unit_id     BIGINT UNSIGNED NULL COMMENT 'terisi saat diposting',
  PRIMARY KEY (id),
  UNIQUE KEY uq_obc_seq (item_id, seq),
  CONSTRAINT fk_obc_item  FOREIGN KEY (item_id) REFERENCES opening_balance_items (id),
  CONSTRAINT fk_obc_ctype FOREIGN KEY (container_type_id) REFERENCES container_types (id),
  CONSTRAINT fk_obc_unit  FOREIGN KEY (stock_unit_id) REFERENCES stock_units (id),
  CONSTRAINT chk_obc_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7. PENERIMAAN
-- ---------------------------------------------------------------------
CREATE TABLE receipts (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  receipt_no        VARCHAR(30)  NOT NULL,
  request_id        VARCHAR(64)  NOT NULL,
  received_at       DATETIME     NOT NULL,
  effective_date    DATE         NOT NULL,
  material_id       INT UNSIGNED NOT NULL,
  supplier_id       INT UNSIGNED NOT NULL,
  qty_total         DECIMAL(18,3) NOT NULL,
  unit_id           INT UNSIGNED NOT NULL,
  container_type_id INT UNSIGNED NOT NULL,
  container_capacity DECIMAL(18,3) NULL COMMENT 'kapasitas standar yang dipakai saat perhitungan',
  container_count   INT UNSIGNED NOT NULL DEFAULT 0,
  vehicle_no        VARCHAR(20)  NULL,
  do_no             VARCHAR(50)  NULL,
  sj_no             VARCHAR(50)  NULL,
  po_no             VARCHAR(50)  NULL,
  warehouse_id      INT UNSIGNED NOT NULL,
  location_id       INT UNSIGNED NULL,
  status            ENUM('DRAFT','POSTED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  notes             VARCHAR(500) NULL,
  admin_id          INT UNSIGNED NULL,
  api_user_id       INT UNSIGNED NULL,
  posted_at         DATETIME     NULL,
  cancelled_at      DATETIME     NULL,
  cancel_reason     VARCHAR(255) NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_receipts_no (receipt_no),
  UNIQUE KEY uq_receipts_req (request_id),
  KEY ix_receipts_date (effective_date),
  KEY ix_receipts_mat (material_id, effective_date),
  KEY ix_receipts_sup (supplier_id, effective_date),
  KEY ix_receipts_do (do_no),
  KEY ix_receipts_sj (sj_no),
  CONSTRAINT fk_receipts_mat   FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_receipts_sup   FOREIGN KEY (supplier_id) REFERENCES suppliers (id),
  CONSTRAINT fk_receipts_unit  FOREIGN KEY (unit_id) REFERENCES units (id),
  CONSTRAINT fk_receipts_ctype FOREIGN KEY (container_type_id) REFERENCES container_types (id),
  CONSTRAINT fk_receipts_wh    FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT fk_receipts_loc   FOREIGN KEY (location_id) REFERENCES locations (id),
  CONSTRAINT fk_receipts_admin FOREIGN KEY (admin_id) REFERENCES admins (id),
  CONSTRAINT fk_receipts_api   FOREIGN KEY (api_user_id) REFERENCES api_users (id),
  CONSTRAINT chk_receipts_qty CHECK (qty_total > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rincian isi aktual tiap wadah (mis. 29 x 300.000 + 1 x 50.000). Total harus = qty_total (divalidasi server).
CREATE TABLE receipt_containers (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  receipt_id        BIGINT UNSIGNED NOT NULL,
  seq               INT UNSIGNED NOT NULL,
  container_type_id INT UNSIGNED NOT NULL,
  qty               DECIMAL(18,3) NOT NULL,
  stock_unit_id     BIGINT UNSIGNED NULL COMMENT 'terisi saat diposting',
  PRIMARY KEY (id),
  UNIQUE KEY uq_rc_seq (receipt_id, seq),
  CONSTRAINT fk_rc_receipt FOREIGN KEY (receipt_id) REFERENCES receipts (id),
  CONSTRAINT fk_rc_ctype   FOREIGN KEY (container_type_id) REFERENCES container_types (id),
  CONSTRAINT fk_rc_unit    FOREIGN KEY (stock_unit_id) REFERENCES stock_units (id),
  CONSTRAINT chk_rc_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 8. PENGELUARAN KE PRODUKSI
-- ---------------------------------------------------------------------
CREATE TABLE issues (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  issue_no       VARCHAR(30)  NOT NULL,
  request_id     VARCHAR(64)  NOT NULL,
  material_id    INT UNSIGNED NOT NULL,
  unit_id        INT UNSIGNED NOT NULL,
  qty_total      DECIMAL(18,3) NOT NULL,
  occurred_at    DATETIME     NOT NULL COMMENT 'waktu server',
  effective_date DATE         NOT NULL,
  shift_id       INT UNSIGNED NULL COMMENT 'ditentukan server dari occurred_at',
  production_ref VARCHAR(100) NULL,
  notes          VARCHAR(500) NULL,
  status         ENUM('POSTED','REVERSED') NOT NULL DEFAULT 'POSTED',
  admin_id       INT UNSIGNED NULL,
  api_user_id    INT UNSIGNED NULL,
  reversed_at    DATETIME     NULL,
  reverse_reason VARCHAR(255) NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_issues_no (issue_no),
  UNIQUE KEY uq_issues_req (request_id),
  KEY ix_issues_date (effective_date),
  KEY ix_issues_mat (material_id, effective_date),
  KEY ix_issues_shift (shift_id, effective_date),
  CONSTRAINT fk_issues_mat   FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_issues_unit  FOREIGN KEY (unit_id) REFERENCES units (id),
  CONSTRAINT fk_issues_shift FOREIGN KEY (shift_id) REFERENCES shifts (id),
  CONSTRAINT fk_issues_admin FOREIGN KEY (admin_id) REFERENCES admins (id),
  CONSTRAINT fk_issues_api   FOREIGN KEY (api_user_id) REFERENCES api_users (id),
  CONSTRAINT chk_issues_qty CHECK (qty_total > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sumber stok yang dikurangi. Jumlah semua item = qty_total (tanpa hitung ganda).
CREATE TABLE issue_items (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  issue_id      BIGINT UNSIGNED NOT NULL,
  balance_id    BIGINT UNSIGNED NOT NULL COMMENT 'menentukan supplier + gudang + lokasi asal',
  stock_unit_id BIGINT UNSIGNED NULL COMMENT 'wadah yang dikurangi (bila dirinci)',
  qty           DECIMAL(18,3) NOT NULL,
  movement_id   BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY ix_ii_issue (issue_id),
  KEY ix_ii_balance (balance_id),
  CONSTRAINT fk_ii_issue    FOREIGN KEY (issue_id) REFERENCES issues (id),
  CONSTRAINT fk_ii_balance  FOREIGN KEY (balance_id) REFERENCES stock_balances (id),
  CONSTRAINT fk_ii_unit     FOREIGN KEY (stock_unit_id) REFERENCES stock_units (id),
  CONSTRAINT fk_ii_movement FOREIGN KEY (movement_id) REFERENCES stock_movements (id),
  CONSTRAINT chk_ii_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 9. TRANSFER & SISA PRODUKSI
-- ---------------------------------------------------------------------
CREATE TABLE transfers (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transfer_no     VARCHAR(30)  NOT NULL,
  request_id      VARCHAR(64)  NOT NULL,
  transfer_type   ENUM('INTERNAL','RETURN_PRODUCTION') NOT NULL DEFAULT 'INTERNAL'
                  COMMENT 'RETURN_PRODUCTION = sisa produksi kembali (bukan penerimaan supplier)',
  material_id     INT UNSIGNED NOT NULL,
  unit_id         INT UNSIGNED NOT NULL,
  to_warehouse_id INT UNSIGNED NOT NULL,
  to_location_id  INT UNSIGNED NULL,
  qty_total       DECIMAL(18,3) NOT NULL,
  occurred_at     DATETIME     NOT NULL,
  effective_date  DATE         NOT NULL,
  shift_id        INT UNSIGNED NULL,
  source_issue_id BIGINT UNSIGNED NULL COMMENT 'hubungan ke pengeluaran asal (sisa produksi)',
  production_ref  VARCHAR(100) NULL,
  notes           VARCHAR(500) NULL,
  status          ENUM('DRAFT','POSTED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  admin_id        INT UNSIGNED NULL,
  api_user_id     INT UNSIGNED NULL,
  posted_at       DATETIME     NULL,
  cancelled_at    DATETIME     NULL,
  cancel_reason   VARCHAR(255) NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_transfers_no (transfer_no),
  UNIQUE KEY uq_transfers_req (request_id),
  KEY ix_transfers_date (effective_date),
  KEY ix_transfers_mat (material_id, effective_date),
  CONSTRAINT fk_transfers_mat   FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_transfers_unit  FOREIGN KEY (unit_id) REFERENCES units (id),
  CONSTRAINT fk_transfers_towh  FOREIGN KEY (to_warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT fk_transfers_toloc FOREIGN KEY (to_location_id) REFERENCES locations (id),
  CONSTRAINT fk_transfers_shift FOREIGN KEY (shift_id) REFERENCES shifts (id),
  CONSTRAINT fk_transfers_issue FOREIGN KEY (source_issue_id) REFERENCES issues (id),
  CONSTRAINT fk_transfers_admin FOREIGN KEY (admin_id) REFERENCES admins (id),
  CONSTRAINT fk_transfers_api   FOREIGN KEY (api_user_id) REFERENCES api_users (id),
  CONSTRAINT chk_transfers_qty CHECK (qty_total > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE transfer_items (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transfer_id     BIGINT UNSIGNED NOT NULL,
  from_balance_id BIGINT UNSIGNED NULL COMMENT 'NULL untuk RETURN_PRODUCTION yang tidak berasal dari saldo gudang',
  to_balance_id   BIGINT UNSIGNED NULL COMMENT 'terisi saat diposting',
  stock_unit_id   BIGINT UNSIGNED NULL,
  qty             DECIMAL(18,3) NOT NULL,
  out_movement_id BIGINT UNSIGNED NULL,
  in_movement_id  BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY ix_ti_transfer (transfer_id),
  CONSTRAINT fk_ti_transfer FOREIGN KEY (transfer_id) REFERENCES transfers (id),
  CONSTRAINT fk_ti_from     FOREIGN KEY (from_balance_id) REFERENCES stock_balances (id),
  CONSTRAINT fk_ti_to       FOREIGN KEY (to_balance_id) REFERENCES stock_balances (id),
  CONSTRAINT fk_ti_unit     FOREIGN KEY (stock_unit_id) REFERENCES stock_units (id),
  CONSTRAINT fk_ti_outmov   FOREIGN KEY (out_movement_id) REFERENCES stock_movements (id),
  CONSTRAINT fk_ti_inmov    FOREIGN KEY (in_movement_id) REFERENCES stock_movements (id),
  CONSTRAINT chk_ti_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10. REPACKING
-- ---------------------------------------------------------------------
-- Memindahkan kuantitas antar status mutu (mis. RUSAK -> LAYAK). Tidak menciptakan stok baru.
-- qty_loss = qty_before - qty_good - qty_remaining_bad; bila <> 0 wajib loss_reason + ADJUSTMENT.
CREATE TABLE repackings (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  repack_no         VARCHAR(30)  NOT NULL,
  request_id        VARCHAR(64)  NOT NULL,
  material_id       INT UNSIGNED NOT NULL,
  supplier_id       INT UNSIGNED NULL,
  warehouse_id      INT UNSIGNED NOT NULL,
  location_id       INT UNSIGNED NULL,
  source_quality    ENUM('LAYAK','RUSAK') NOT NULL DEFAULT 'RUSAK',
  target_quality    ENUM('LAYAK','RUSAK') NOT NULL DEFAULT 'LAYAK',
  unit_id           INT UNSIGNED NOT NULL,
  qty_before        DECIMAL(18,3) NOT NULL,
  qty_good          DECIMAL(18,3) NOT NULL COMMENT 'layak pakai setelah proses',
  qty_remaining_bad DECIMAL(18,3) NOT NULL DEFAULT 0.000 COMMENT 'rusak/sisa yang tetap di status asal',
  qty_loss          DECIMAL(18,3) GENERATED ALWAYS AS (qty_before - qty_good - qty_remaining_bad) STORED,
  loss_reason       VARCHAR(255) NULL,
  conversion_factor DECIMAL(18,6) NULL COMMENT 'wajib bila ada perubahan satuan; dicatat eksplisit',
  occurred_at       DATETIME     NOT NULL,
  effective_date    DATE         NOT NULL,
  notes             VARCHAR(500) NULL,
  status            ENUM('DRAFT','POSTED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  admin_id          INT UNSIGNED NULL,
  api_user_id       INT UNSIGNED NULL,
  posted_at         DATETIME     NULL,
  cancelled_at      DATETIME     NULL,
  cancel_reason     VARCHAR(255) NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_repack_no (repack_no),
  UNIQUE KEY uq_repack_req (request_id),
  KEY ix_repack_date (effective_date),
  KEY ix_repack_mat (material_id, effective_date),
  CONSTRAINT fk_repack_mat   FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_repack_sup   FOREIGN KEY (supplier_id) REFERENCES suppliers (id),
  CONSTRAINT fk_repack_wh    FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT fk_repack_loc   FOREIGN KEY (location_id) REFERENCES locations (id),
  CONSTRAINT fk_repack_unit  FOREIGN KEY (unit_id) REFERENCES units (id),
  CONSTRAINT fk_repack_admin FOREIGN KEY (admin_id) REFERENCES admins (id),
  CONSTRAINT fk_repack_api   FOREIGN KEY (api_user_id) REFERENCES api_users (id),
  CONSTRAINT chk_repack_qty CHECK (qty_before > 0 AND qty_good >= 0 AND qty_remaining_bad >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hubungan wadah sebelum -> sesudah repacking.
CREATE TABLE repacking_links (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  repacking_id      BIGINT UNSIGNED NOT NULL,
  from_stock_unit_id BIGINT UNSIGNED NULL,
  qty_before        DECIMAL(18,3) NOT NULL,
  to_stock_unit_id  BIGINT UNSIGNED NULL,
  qty_after         DECIMAL(18,3) NOT NULL DEFAULT 0.000,
  PRIMARY KEY (id),
  KEY ix_rl_repack (repacking_id),
  CONSTRAINT fk_rl_repack FOREIGN KEY (repacking_id) REFERENCES repackings (id),
  CONSTRAINT fk_rl_from   FOREIGN KEY (from_stock_unit_id) REFERENCES stock_units (id),
  CONSTRAINT fk_rl_to     FOREIGN KEY (to_stock_unit_id) REFERENCES stock_units (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 11. PENYESUAIAN & STOCK OPNAME
-- ---------------------------------------------------------------------
CREATE TABLE stock_adjustments (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  adj_no        VARCHAR(30)  NOT NULL,
  request_id    VARCHAR(64)  NOT NULL,
  reason_type   ENUM('OPNAME','KOREKSI','SELISIH_REPACKING','LAINNYA') NOT NULL,
  balance_id    BIGINT UNSIGNED NOT NULL,
  qty_delta     DECIMAL(18,3) NOT NULL COMMENT 'positif menambah, negatif mengurangi',
  reason        VARCHAR(500) NOT NULL,
  effective_date DATE        NOT NULL,
  occurred_at   DATETIME     NOT NULL,
  ref_type      VARCHAR(30)  NULL,
  ref_id        BIGINT UNSIGNED NULL,
  status        ENUM('POSTED','REVERSED') NOT NULL DEFAULT 'POSTED',
  admin_id      INT UNSIGNED NULL,
  api_user_id   INT UNSIGNED NULL COMMENT 'pelaku dari aplikasi petugas (mis. selisih repacking)',
  approved_by_admin_id INT UNSIGNED NULL,
  movement_id   BIGINT UNSIGNED NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_adj_no (adj_no),
  UNIQUE KEY uq_adj_req (request_id),
  KEY ix_adj_date (effective_date),
  KEY ix_adj_ref (ref_type, ref_id),
  CONSTRAINT fk_adj_balance  FOREIGN KEY (balance_id) REFERENCES stock_balances (id),
  CONSTRAINT fk_adj_admin    FOREIGN KEY (admin_id) REFERENCES admins (id),
  CONSTRAINT fk_adj_api      FOREIGN KEY (api_user_id) REFERENCES api_users (id),
  CONSTRAINT fk_adj_approver FOREIGN KEY (approved_by_admin_id) REFERENCES admins (id),
  CONSTRAINT fk_adj_movement FOREIGN KEY (movement_id) REFERENCES stock_movements (id),
  CONSTRAINT chk_adj_delta CHECK (qty_delta <> 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_opname_sessions (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_no    VARCHAR(30)  NOT NULL,
  warehouse_id  INT UNSIGNED NOT NULL,
  status        ENUM('DRAFT','COUNTING','PENDING_APPROVAL','APPROVED','CANCELLED') NOT NULL DEFAULT 'DRAFT',
  counted_by    VARCHAR(120) NULL COMMENT 'petugas pemeriksa',
  counted_at    DATETIME     NULL,
  notes         VARCHAR(500) NULL,
  admin_id      INT UNSIGNED NULL,
  api_user_id   INT UNSIGNED NULL COMMENT 'petugas aplikasi pembuat sesi',
  approved_by_admin_id INT UNSIGNED NULL,
  approved_at   DATETIME     NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_opname_no (session_no),
  KEY ix_opname_wh (warehouse_id, status),
  CONSTRAINT fk_opname_wh       FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT fk_opname_admin    FOREIGN KEY (admin_id) REFERENCES admins (id),
  CONSTRAINT fk_opname_api_user FOREIGN KEY (api_user_id) REFERENCES api_users (id),
  CONSTRAINT fk_opname_approver FOREIGN KEY (approved_by_admin_id) REFERENCES admins (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_opname_items (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id    BIGINT UNSIGNED NOT NULL,
  balance_id    BIGINT UNSIGNED NOT NULL,
  system_qty    DECIMAL(18,3) NOT NULL COMMENT 'snapshot saldo sistem saat sesi dibuat',
  physical_qty  DECIMAL(18,3) NULL COMMENT 'NULL = belum dihitung',
  diff_qty      DECIMAL(18,3) GENERATED ALWAYS AS (physical_qty - system_qty) STORED,
  reason        VARCHAR(500) NULL COMMENT 'wajib bila ada selisih',
  adjustment_id BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_opitem (session_id, balance_id),
  CONSTRAINT fk_opitem_session FOREIGN KEY (session_id) REFERENCES stock_opname_sessions (id),
  CONSTRAINT fk_opitem_balance FOREIGN KEY (balance_id) REFERENCES stock_balances (id),
  CONSTRAINT fk_opitem_adj     FOREIGN KEY (adjustment_id) REFERENCES stock_adjustments (id),
  CONSTRAINT chk_opitem_phys CHECK (physical_qty IS NULL OR physical_qty >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 12. SNAPSHOT HARIAN (cache; dibangun ulang dari ledger)
-- ---------------------------------------------------------------------
-- Sumber kebenaran tetap stock_movements. Snapshot hanya untuk kecepatan tampilan master stok.
CREATE TABLE stock_daily_snapshots (
  snapshot_date  DATE NOT NULL,
  material_id    INT UNSIGNED NOT NULL,
  warehouse_id   INT UNSIGNED NOT NULL,
  quality_status ENUM('LAYAK','RUSAK') NOT NULL,
  opening_qty    DECIMAL(18,3) NOT NULL DEFAULT 0.000,
  in_qty         DECIMAL(18,3) NOT NULL DEFAULT 0.000 COMMENT 'penerimaan + saldo pembukaan hari itu',
  out_shift1     DECIMAL(18,3) NOT NULL DEFAULT 0.000,
  out_shift2     DECIMAL(18,3) NOT NULL DEFAULT 0.000,
  out_shift3     DECIMAL(18,3) NOT NULL DEFAULT 0.000,
  out_no_shift   DECIMAL(18,3) NOT NULL DEFAULT 0.000 COMMENT 'keluar di luar cakupan shift',
  transfer_in    DECIMAL(18,3) NOT NULL DEFAULT 0.000,
  transfer_out   DECIMAL(18,3) NOT NULL DEFAULT 0.000,
  adjustment_qty DECIMAL(18,3) NOT NULL DEFAULT 0.000 COMMENT 'opname/koreksi/repacking (bertanda)',
  closing_qty    DECIMAL(18,3) NOT NULL DEFAULT 0.000,
  built_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (snapshot_date, material_id, warehouse_id, quality_status),
  KEY ix_snap_mat (material_id, snapshot_date),
  KEY ix_snap_wh (warehouse_id, snapshot_date),
  CONSTRAINT fk_snap_mat FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_snap_wh  FOREIGN KEY (warehouse_id) REFERENCES warehouses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 13. MONITORING SUHU
-- ---------------------------------------------------------------------
-- Ambang per kategori/lokasi. AMAN: nilai <= *_warn; WASPADA: *_warn < nilai <= *_max; BAHAYA: nilai > *_max.
CREATE TABLE temp_standards (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code      VARCHAR(30)  NOT NULL,
  name      VARCHAR(100) NOT NULL,
  temp_warn DECIMAL(5,2) NOT NULL,
  temp_max  DECIMAL(5,2) NOT NULL,
  hum_warn  DECIMAL(5,2) NOT NULL,
  hum_max   DECIMAL(5,2) NOT NULL,
  notes     VARCHAR(255) NULL,
  is_active TINYINT(1)   NOT NULL DEFAULT 1,
  created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tstd_code (code),
  CONSTRAINT chk_tstd_temp CHECK (temp_warn <= temp_max),
  CONSTRAINT chk_tstd_hum  CHECK (hum_warn <= hum_max AND hum_max <= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Identitas QR alat suhu terpisah dari QR bahan (awalan ALT-).
CREATE TABLE temp_devices (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code         VARCHAR(30)  NOT NULL,
  name         VARCHAR(100) NOT NULL,
  qr_code      VARCHAR(60)  NOT NULL,
  warehouse_id INT UNSIGNED NOT NULL,
  location_id  INT UNSIGNED NULL,
  standard_id  INT UNSIGNED NOT NULL,
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  notes        VARCHAR(255) NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tdev_code (code),
  UNIQUE KEY uq_tdev_qr (qr_code),
  KEY ix_tdev_wh (warehouse_id),
  CONSTRAINT fk_tdev_wh  FOREIGN KEY (warehouse_id) REFERENCES warehouses (id),
  CONSTRAINT fk_tdev_loc FOREIGN KEY (location_id) REFERENCES locations (id),
  CONSTRAINT fk_tdev_std FOREIGN KEY (standard_id) REFERENCES temp_standards (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jadwal. Jendela pemenuhan: [jam - early_minutes, jam + missed_after_minutes].
-- Setelah jam + grace_minutes tanpa pemeriksaan -> TERLAMBAT (masih bisa dipenuhi).
-- Setelah jam + missed_after_minutes -> TERLEWAT (ditutup).
CREATE TABLE temp_schedules (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name                VARCHAR(60)  NOT NULL,
  schedule_time       TIME         NOT NULL,
  early_enabled       TINYINT(1)   NOT NULL DEFAULT 1,
  early_minutes       SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  grace_minutes       SMALLINT UNSIGNED NOT NULL DEFAULT 15,
  missed_after_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  is_active           TINYINT(1)   NOT NULL DEFAULT 1,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tsch_time (schedule_time),
  CONSTRAINT chk_tsch_minutes CHECK (grace_minutes <= missed_after_minutes)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Alat/lokasi yang wajib diperiksa pada tiap jadwal.
CREATE TABLE temp_schedule_devices (
  schedule_id INT UNSIGNED NOT NULL,
  device_id   INT UNSIGNED NOT NULL,
  assigned_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'slot sebelum waktu ini tidak dibuat (cegah TERLEWAT retroaktif)',
  PRIMARY KEY (schedule_id, device_id),
  KEY ix_tsd_device (device_id),
  CONSTRAINT fk_tsd_sched  FOREIGN KEY (schedule_id) REFERENCES temp_schedules (id),
  CONSTRAINT fk_tsd_device FOREIGN KEY (device_id) REFERENCES temp_devices (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE temp_readings (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id        INT UNSIGNED NOT NULL,
  device_code      VARCHAR(30)  NOT NULL COMMENT 'snapshot kode alat saat pengukuran',
  measured_at      DATETIME     NOT NULL COMMENT 'waktu pengambilan data (dari aplikasi)',
  received_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'waktu diterima server',
  is_late_data     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'received_at - measured_at melewati batas pengaturan',
  source           ENUM('OCR','KOREKSI_MANUAL') NOT NULL DEFAULT 'OCR',
  ocr_temperature  DECIMAL(5,2) NULL COMMENT 'nilai OCR asli (tidak ditimpa)',
  ocr_humidity     DECIMAL(5,2) NULL,
  final_temperature DECIMAL(5,2) NULL COMMENT 'nilai final disetujui; NULL = belum valid',
  final_humidity   DECIMAL(5,2) NULL,
  temp_status      ENUM('AMAN','WASPADA','BAHAYA','PERLU_KOREKSI') NOT NULL,
  humidity_status  ENUM('AMAN','WASPADA','BAHAYA','PERLU_KOREKSI') NOT NULL,
  applied_temp_warn DECIMAL(5,2) NULL COMMENT 'ambang yang dipakai saat penilaian (audit)',
  applied_temp_max  DECIMAL(5,2) NULL,
  applied_hum_warn  DECIMAL(5,2) NULL,
  applied_hum_max   DECIMAL(5,2) NULL,
  schedule_id      INT UNSIGNED NULL,
  api_user_id      INT UNSIGNED NULL,
  correction_note  VARCHAR(500) NULL,
  corrected_at     DATETIME     NULL,
  request_id       VARCHAR(64)  NOT NULL,
  photo_ref        VARCHAR(255) NULL COMMENT 'opsional; mengikuti kebijakan penyimpanan di app_settings',
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_treading_req (request_id),
  KEY ix_treading_dev_time (device_id, measured_at),
  KEY ix_treading_time (measured_at),
  KEY ix_treading_status (temp_status, humidity_status),
  KEY ix_treading_sched (schedule_id),
  CONSTRAINT fk_treading_dev   FOREIGN KEY (device_id) REFERENCES temp_devices (id),
  CONSTRAINT fk_treading_sched FOREIGN KEY (schedule_id) REFERENCES temp_schedules (id),
  CONSTRAINT fk_treading_api   FOREIGN KEY (api_user_id) REFERENCES api_users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Riwayat koreksi manual (nilai lama -> baru + alasan).
CREATE TABLE temp_reading_corrections (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  reading_id  BIGINT UNSIGNED NOT NULL,
  old_temperature DECIMAL(5,2) NULL,
  old_humidity    DECIMAL(5,2) NULL,
  new_temperature DECIMAL(5,2) NULL,
  new_humidity    DECIMAL(5,2) NULL,
  reason      VARCHAR(500) NOT NULL,
  admin_id    INT UNSIGNED NULL,
  api_user_id INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_trc_reading (reading_id),
  CONSTRAINT fk_trc_reading FOREIGN KEY (reading_id) REFERENCES temp_readings (id),
  CONSTRAINT fk_trc_admin   FOREIGN KEY (admin_id) REFERENCES admins (id),
  CONSTRAINT fk_trc_api     FOREIGN KEY (api_user_id) REFERENCES api_users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Status pemenuhan per (jadwal, alat, tanggal). Dibuat oleh pemeriksa jadwal (cron/dashboard).
-- Pemenuhan terlambat: status SUDAH_DIPERIKSA tetapi late_flagged_at tetap terisi (riwayat tidak terhapus).
CREATE TABLE temp_schedule_status (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  schedule_id    INT UNSIGNED NOT NULL,
  device_id      INT UNSIGNED NOT NULL,
  check_date     DATE         NOT NULL,
  schedule_time  TIME         NOT NULL COMMENT 'snapshot jam jadwal saat baris dibuat',
  status         ENUM('BELUM_DIPERIKSA','SUDAH_DIPERIKSA','TERLAMBAT','TERLEWAT') NOT NULL DEFAULT 'BELUM_DIPERIKSA',
  reading_id     BIGINT UNSIGNED NULL,
  late_flagged_at DATETIME    NULL,
  fulfilled_at   DATETIME     NULL,
  missed_at      DATETIME     NULL,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tss_slot (schedule_id, device_id, check_date),
  UNIQUE KEY uq_tss_reading (reading_id),
  KEY ix_tss_date_status (check_date, status),
  KEY ix_tss_device (device_id, check_date),
  CONSTRAINT fk_tss_sched   FOREIGN KEY (schedule_id) REFERENCES temp_schedules (id),
  CONSTRAINT fk_tss_device  FOREIGN KEY (device_id) REFERENCES temp_devices (id),
  CONSTRAINT fk_tss_reading FOREIGN KEY (reading_id) REFERENCES temp_readings (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Alarm suhu/kelembapan (untuk rekap dan acknowledge).
CREATE TABLE temp_alarms (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  reading_id  BIGINT UNSIGNED NOT NULL,
  device_id   INT UNSIGNED NOT NULL,
  kind        ENUM('SUHU','KELEMBAPAN') NOT NULL,
  level       ENUM('WASPADA','BAHAYA') NOT NULL,
  value       DECIMAL(5,2) NOT NULL,
  threshold   DECIMAL(5,2) NOT NULL,
  occurred_at DATETIME NOT NULL,
  acknowledged_at DATETIME NULL,
  acknowledged_by_admin_id INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_talarm (reading_id, kind),
  KEY ix_talarm_time (occurred_at),
  KEY ix_talarm_dev (device_id, occurred_at),
  CONSTRAINT fk_talarm_reading FOREIGN KEY (reading_id) REFERENCES temp_readings (id),
  CONSTRAINT fk_talarm_device  FOREIGN KEY (device_id) REFERENCES temp_devices (id),
  CONSTRAINT fk_talarm_admin   FOREIGN KEY (acknowledged_by_admin_id) REFERENCES admins (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 14. VIEW REKONSILIASI (saldo berjalan vs ledger). diff harus selalu 0.
-- ---------------------------------------------------------------------
CREATE OR REPLACE VIEW v_stock_reconciliation AS
SELECT b.id AS balance_id,
       b.material_id,
       b.warehouse_id,
       b.supplier_id,
       b.quality_status,
       b.qty AS balance_qty,
       COALESCE(SUM(m.qty_signed), 0) AS ledger_qty,
       b.qty - COALESCE(SUM(m.qty_signed), 0) AS diff
FROM stock_balances b
LEFT JOIN stock_movements m ON m.balance_id = b.id
GROUP BY b.id, b.material_id, b.warehouse_id, b.supplier_id, b.quality_status, b.qty;

SET FOREIGN_KEY_CHECKS = 1;

INSERT INTO schema_migrations (version, description) VALUES
 ('2026.10.17.001', 'Skema awal Tahap 2'),
 ('2026.10.18.001', 'stock_adjustments: admin_id nullable + api_user_id; stock_units.source_type + ADJUSTMENT (migrasi 002 sudah termasuk)'),
 ('2026.10.19.001', 'temp_schedule_devices.assigned_at (migrasi 003 sudah termasuk)'),
 ('2026.10.26.001', 'QR unik per stock unit + metadata produksi unit (migrasi 004 sudah termasuk)'),
 ('2026.10.26.002', 'Batas maksimum stok pada master bahan (migrasi 005 sudah termasuk)');
