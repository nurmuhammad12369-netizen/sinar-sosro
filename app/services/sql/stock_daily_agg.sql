-- Agregasi harian ledger per (tanggal, bahan, gudang, mutu). {FILTERS} diganti pemanggil (AND m.material_id IN (...) dst).
-- Pembalikan (REVERSAL) dikelompokkan mengikuti jenis gerakan asalnya, jadi mengurangi kolom yang sama.
-- Parameter: tanggal_awal, tanggal_akhir, lalu parameter {FILTERS}.
SELECT m.effective_date AS d, m.material_id AS mid, m.warehouse_id AS wid, m.quality_status AS q,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'RECEIPT' THEN m.qty_signed ELSE 0 END) AS in_qty,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'ISSUE' AND sh.shift_no = 1 THEN -m.qty_signed ELSE 0 END) AS out_s1,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'ISSUE' AND sh.shift_no = 2 THEN -m.qty_signed ELSE 0 END) AS out_s2,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'ISSUE' AND sh.shift_no = 3 THEN -m.qty_signed ELSE 0 END) AS out_s3,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'ISSUE' AND m.shift_id IS NULL THEN -m.qty_signed ELSE 0 END) AS out_none,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) IN ('TRANSFER_IN','RETURN_PRODUCTION') THEN m.qty_signed ELSE 0 END) AS tin,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'TRANSFER_OUT' THEN -m.qty_signed ELSE 0 END) AS tout,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'ADJUSTMENT' THEN m.qty_signed ELSE 0 END) AS adj,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'REPACK_IN' THEN m.qty_signed ELSE 0 END) AS rin,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'REPACK_OUT' THEN -m.qty_signed ELSE 0 END) AS rout,
  SUM(m.qty_signed) AS net
FROM stock_movements m
LEFT JOIN stock_movements o ON o.id = m.reversal_of_id
LEFT JOIN shifts sh ON sh.id = m.shift_id
WHERE m.effective_date >= ? AND m.effective_date <= ? {FILTERS}
GROUP BY m.effective_date, m.material_id, m.warehouse_id, m.quality_status
ORDER BY m.effective_date, m.material_id, m.warehouse_id, m.quality_status
