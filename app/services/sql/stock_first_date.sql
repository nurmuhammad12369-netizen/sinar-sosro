-- Tanggal gerakan pertama per (bahan, gudang, mutu) s.d. tanggal akhir. Parameter: tanggal_akhir, lalu {FILTERS}.
SELECT m.material_id AS mid, m.warehouse_id AS wid, m.quality_status AS q, MIN(m.effective_date) AS first_date
FROM stock_movements m
WHERE m.effective_date <= ? {FILTERS}
GROUP BY m.material_id, m.warehouse_id, m.quality_status
