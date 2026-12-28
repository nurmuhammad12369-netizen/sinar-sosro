-- Tahap 8ar: simpan shift pada dokumen repacking.
-- Jalankan satu kali pada database yang sudah ada; backup terlebih dahulu.
ALTER TABLE repackings
  ADD COLUMN shift_id INT UNSIGNED NULL COMMENT 'Shift pilihan/otomatis saat posting' AFTER effective_date,
  ADD KEY ix_repack_shift (shift_id, effective_date),
  ADD CONSTRAINT fk_repack_shift FOREIGN KEY (shift_id) REFERENCES shifts (id);
