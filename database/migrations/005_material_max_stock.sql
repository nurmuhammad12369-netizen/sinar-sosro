-- Migration 005: batas maksimum stok pada master bahan.
-- Backup database sebelum menjalankan. Aman dijalankan sekali pada schema tahap sebelumnya.
ALTER TABLE materials
  ADD COLUMN max_stock DECIMAL(18,3) NULL COMMENT 'batas maksimum stok (opsional), dalam satuan bahan' AFTER min_stock;

ALTER TABLE materials
  ADD CONSTRAINT chk_materials_max CHECK (max_stock IS NULL OR max_stock >= 0),
  ADD CONSTRAINT chk_materials_stock_range CHECK (min_stock IS NULL OR max_stock IS NULL OR max_stock >= min_stock);


INSERT INTO schema_migrations (version, description)
VALUES ('2026.10.26.002', 'Batas maksimum stok pada master bahan');
