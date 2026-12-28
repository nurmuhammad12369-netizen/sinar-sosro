-- Agregasi BULANAN ledger per (bulan 'YYYY-MM', bahan, gudang, mutu). Kolom sama dengan stock_daily_agg.sql.
-- Parameter: tanggal_awal, tanggal_akhir, lalu parameter {FILTERS}.
SELECT SUBSTR(CAST(m.effective_date AS CHAR), 1, 7) AS ym, m.material_id AS mid, m.warehouse_id AS wid, m.quality_status AS q,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'RECEIPT' THEN m.qty_signed ELSE 0 END) AS in_qty,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'ISSUE' THEN -m.qty_signed ELSE 0 END) AS out_qty,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) IN ('TRANSFER_IN','RETURN_PRODUCTION') THEN m.qty_signed ELSE 0 END) AS tin,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'TRANSFER_OUT' THEN -m.qty_signed ELSE 0 END) AS tout,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'ADJUSTMENT' THEN m.qty_signed ELSE 0 END) AS adj,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'REPACK_IN' THEN m.qty_signed ELSE 0 END) AS rin,
  SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'REPACK_OUT' THEN -m.qty_signed ELSE 0 END) AS rout,
  SUM(m.qty_signed) AS net
FROM stock_movements m
LEFT JOIN stock_movements o ON o.id = m.reversal_of_id
WHERE m.effective_date >= ? AND m.effective_date <= ? {FILTERS}
GROUP BY SUBSTR(CAST(m.effective_date AS CHAR), 1, 7), m.material_id, m.warehouse_id, m.quality_status
ORDER BY 1, m.material_id, m.warehouse_id, m.quality_status
