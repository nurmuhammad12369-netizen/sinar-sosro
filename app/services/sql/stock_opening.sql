-- Saldo sebelum tanggal tertentu per (bahan, gudang, mutu). Parameter: tanggal, lalu {FILTERS}.
SELECT m.material_id AS mid, m.warehouse_id AS wid, m.quality_status AS q, SUM(m.qty_signed) AS qty
FROM stock_movements m
WHERE m.effective_date < ? {FILTERS}
GROUP BY m.material_id, m.warehouse_id, m.quality_status
