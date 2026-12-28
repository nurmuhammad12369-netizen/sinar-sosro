-- Migrasi 004: identitas QR unik per unit wadah. Backup database sebelum menjalankan.
-- Jalankan hanya jika 2026.10.26.001 belum tercatat di schema_migrations.
USE sinar_sosro_gudang;

ALTER TABLE stock_units
  ADD COLUMN qr_code VARCHAR(80) NULL COMMENT 'identitas QR unik per unit wadah, bukan kode bahan' AFTER label,
  ADD COLUMN production_line VARCHAR(40) NULL AFTER qr_code,
  ADD COLUMN production_shift VARCHAR(40) NULL AFTER production_line,
  ADD COLUMN formation_code VARCHAR(40) NULL AFTER production_shift,
  ADD COLUMN batch_no VARCHAR(80) NULL AFTER formation_code,
  ADD COLUMN production_date DATE NULL AFTER batch_no,
  ADD COLUMN coding_start TIME NULL AFTER production_date,
  ADD COLUMN coding_end TIME NULL AFTER coding_start;

-- Backfill identitas stabil untuk unit lama; prefix mengikuti jenis wadah, bukan supplier.
UPDATE stock_units su
JOIN container_types ct ON ct.id = su.container_type_id
SET su.qr_code = CONCAT(
  CASE WHEN UPPER(ct.code) = 'NICKTANNER' THEN 'NKT' WHEN UPPER(ct.code) = 'PALLET' THEN 'PAL' ELSE 'WDH' END,
  '-', LPAD(su.id, 10, '0')
)
WHERE su.qr_code IS NULL OR su.qr_code = '';

ALTER TABLE stock_units
  MODIFY COLUMN qr_code VARCHAR(80) NOT NULL COMMENT 'identitas QR unik per unit wadah, bukan kode bahan',
  ADD UNIQUE KEY uq_stock_units_qr (qr_code);

INSERT INTO schema_migrations (version, description)
VALUES ('2026.10.26.001', 'QR unik per stock unit + metadata produksi unit');
