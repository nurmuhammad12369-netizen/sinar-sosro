<?php
declare(strict_types=1);

/**
 * Mesin laporan: satu definisi dipakai untuk tampilan layar, ekspor CSV, dan cetak/PDF (cetak dari browser).
 * Semua data diambil langsung dari database dan mengikuti filter. Tipe kolom: text, date, datetime, qty (DECIMAL 3 desimal),
 * dec2 (2 desimal), milli (bilangan bulat milli dari StockReport), int.
 */
final class ReportService
{
    public const MAX_EXPORT = 50000;

    public const FILTER_LABELS = ['from' => 'Dari tanggal', 'to' => 'Sampai tanggal', 'asof' => 'Posisi per tanggal', 'material_id' => 'Bahan', 'supplier_id' => 'Supplier/PT', 'warehouse_id' => 'Gudang',
        'category_id' => 'Kategori', 'shift' => 'Shift', 'device_id' => 'Alat suhu', 'month' => 'Bulan', 'year' => 'Tahun', 'status' => 'Status'];

    public static function readFilters(array $src): array
    {
        $d = fn($k) => valid_date(is_string($src[$k] ?? null) ? trim($src[$k]) : '');
        $i = fn($k) => (int)(is_scalar($src[$k] ?? null) ? $src[$k] : 0);
        $sh = (string)($src['shift'] ?? '');
        return ['from' => $d('from') ?: date('Y-m-01'), 'to' => $d('to') ?: date('Y-m-d'), 'asof' => $d('asof') ?: date('Y-m-d'), 'material_id' => $i('material_id'), 'supplier_id' => $i('supplier_id'),
                'warehouse_id' => $i('warehouse_id'), 'category_id' => $i('category_id'), 'shift' => in_array($sh, ['1', '2', '3', 'none'], true) ? $sh : '', 'device_id' => $i('device_id'),
                'month' => min(12, max(1, $i('month') ?: (int)date('n'))), 'year' => min(2100, max(2000, $i('year') ?: (int)date('Y'))), 'status' => is_string($src['status'] ?? null) ? mb_substr($src['status'], 0, 20) : ''];
    }

    /** Tambahkan kondisi umum; $map: kunci filter => ekspresi kolom. */
    private static function w(array $f, array $map, array &$where, array &$params): void
    {
        foreach ($map as $k => $expr) {
            if ($k === 'from' || $k === 'to') {
                $where[] = $expr . ($k === 'from' ? ' >= ?' : ' <= ?');
                $params[] = $f[$k];
            } elseif (!empty($f[$k])) {
                $where[] = $expr . ' = ?';
                $params[] = $f[$k];
            }
        }
    }

    /** @return array<string,array> */
    public static function defs(): array
    {
        $name = 'COALESCE(au.full_name, a.full_name)';
        return [
            'penerimaan' => ['title' => 'Laporan Barang Masuk (Penerimaan)', 'group' => 'Inventory', 'filters' => ['from', 'to', 'material_id', 'supplier_id', 'warehouse_id', 'category_id'],
                'cols' => ['d' => ['Tanggal', 'date'], 'no' => ['No. Penerimaan', 'text'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'supplier' => ['Supplier/PT', 'text'], 'qty' => ['Jumlah', 'qty'], 'satuan' => ['Satuan', 'text'],
                           'wadah' => ['Jml wadah', 'int'], 'gudang' => ['Gudang', 'text'], 'do' => ['No. DO', 'text'], 'sj' => ['No. SJ', 'text'], 'po' => ['No. PO', 'text'], 'plat' => ['Kendaraan', 'text'], 'status' => ['Status', 'text']],
                'sql' => function (array $f): array {
                    $w = []; $p = []; self::w($f, ['from' => 'r.effective_date', 'to' => 'r.effective_date', 'material_id' => 'r.material_id', 'supplier_id' => 'r.supplier_id', 'warehouse_id' => 'r.warehouse_id', 'category_id' => 'm.category_id'], $w, $p);
                    return ['select' => 'r.effective_date AS d, r.receipt_no AS no, m.code AS kode, m.name AS bahan, s.name AS supplier, r.qty_total AS qty, u.code AS satuan, r.container_count AS wadah, w.code AS gudang, r.do_no AS do, r.sj_no AS sj, r.po_no AS po, r.vehicle_no AS plat, r.status AS status',
                            'from' => 'receipts r JOIN materials m ON m.id = r.material_id JOIN suppliers s ON s.id = r.supplier_id JOIN units u ON u.id = r.unit_id JOIN warehouses w ON w.id = r.warehouse_id',
                            'where' => $w, 'params' => $p, 'order' => 'r.effective_date, r.id'];
                }],
            'pengeluaran' => ['title' => 'Laporan Barang Keluar ke Produksi', 'group' => 'Inventory', 'filters' => ['from', 'to', 'material_id', 'category_id', 'shift'],
                'cols' => ['d' => ['Tanggal', 'date'], 'waktu' => ['Waktu', 'datetime'], 'no' => ['No. Pengeluaran', 'text'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'qty' => ['Jumlah', 'qty'], 'satuan' => ['Satuan', 'text'],
                           'shift' => ['Shift', 'text'], 'ref' => ['Ref. produksi', 'text'], 'petugas' => ['Petugas', 'text'], 'status' => ['Status', 'text']],
                'sql' => function (array $f) use ($name): array {
                    $w = []; $p = []; self::w($f, ['from' => 'i.effective_date', 'to' => 'i.effective_date', 'material_id' => 'i.material_id', 'category_id' => 'm.category_id'], $w, $p);
                    if (in_array($f['shift'], ['1', '2', '3'], true)) { $w[] = 'sh.shift_no = ?'; $p[] = (int)$f['shift']; } elseif ($f['shift'] === 'none') { $w[] = 'i.shift_id IS NULL'; }
                    return ['select' => "i.effective_date AS d, i.occurred_at AS waktu, i.issue_no AS no, m.code AS kode, m.name AS bahan, i.qty_total AS qty, u.code AS satuan, COALESCE(sh.name, 'Luar shift') AS shift, i.production_ref AS ref, $name AS petugas, i.status AS status",
                            'from' => 'issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id LEFT JOIN shifts sh ON sh.id = i.shift_id LEFT JOIN admins a ON a.id = i.admin_id LEFT JOIN api_users au ON au.id = i.api_user_id',
                            'where' => $w, 'params' => $p, 'order' => 'i.occurred_at, i.id'];
                }],
            'saldo' => ['title' => 'Laporan Stok: Saldo per Supplier/PT, Gudang, Lokasi', 'group' => 'Inventory', 'filters' => ['asof', 'material_id', 'supplier_id', 'warehouse_id', 'category_id'],
                'cols' => ['kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'supplier' => ['Supplier/PT', 'text'], 'gudang' => ['Gudang', 'text'], 'lokasi' => ['Lokasi', 'text'], 'mutu' => ['Mutu', 'text'], 'qty' => ['Jumlah', 'qty'], 'satuan' => ['Satuan', 'text']],
                'sql' => function (array $f): array {
                    $w = ['m.effective_date <= ?']; $p = [$f['asof']]; self::w($f, ['material_id' => 'm.material_id', 'supplier_id' => 'm.supplier_id', 'warehouse_id' => 'm.warehouse_id', 'category_id' => 'mt.category_id'], $w, $p);
                    return ['select' => "mt.code AS kode, mt.name AS bahan, COALESCE(s.name, '(tanpa rincian)') AS supplier, w.code AS gudang, COALESCE(l.code, '-') AS lokasi, m.quality_status AS mutu, SUM(m.qty_signed) AS qty, u.code AS satuan",
                            'from' => 'stock_movements m JOIN materials mt ON mt.id = m.material_id LEFT JOIN suppliers s ON s.id = m.supplier_id JOIN warehouses w ON w.id = m.warehouse_id LEFT JOIN locations l ON l.id = m.location_id JOIN units u ON u.id = m.unit_id',
                            'where' => $w, 'params' => $p, 'group' => 'mt.id, mt.code, mt.name, s.id, s.name, w.id, w.code, l.id, l.code, m.quality_status, u.id, u.code', 'having' => 'SUM(m.qty_signed) <> 0', 'order' => 'mt.code, s.name, w.code, l.code'];
                }],
            'rekonsiliasi' => ['title' => 'Rekonsiliasi Saldo Stok vs Buku Mutasi', 'group' => 'Inventory', 'filters' => ['material_id', 'supplier_id', 'warehouse_id', 'category_id'],
                'cols' => ['kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'supplier' => ['Supplier/PT', 'text'], 'gudang' => ['Gudang', 'text'], 'lokasi' => ['Lokasi', 'text'], 'mutu' => ['Mutu', 'text'], 'saldo' => ['Saldo saat ini', 'qty'], 'ledger' => ['Jumlah buku mutasi', 'qty'], 'selisih' => ['Selisih', 'qty'], 'mutasi' => ['Jml mutasi', 'int'], 'satuan' => ['Satuan', 'text']],
                'sql' => function (array $f): array {
                    $w = ['1=1']; $p = []; self::w($f, ['material_id' => 'b.material_id', 'supplier_id' => 'b.supplier_id', 'warehouse_id' => 'b.warehouse_id', 'category_id' => 'mt.category_id'], $w, $p);
                    return ['select' => "mt.code AS kode, mt.name AS bahan, COALESCE(s.name, '(tanpa rincian)') AS supplier, wh.code AS gudang, COALESCE(l.code, '-') AS lokasi, b.quality_status AS mutu, b.qty AS saldo, COALESCE(SUM(sm.qty_signed), 0) AS ledger, b.qty - COALESCE(SUM(sm.qty_signed), 0) AS selisih, COUNT(sm.id) AS mutasi, u.code AS satuan",
                            'from' => 'stock_balances b JOIN materials mt ON mt.id = b.material_id JOIN units u ON u.id = mt.unit_id JOIN warehouses wh ON wh.id = b.warehouse_id LEFT JOIN suppliers s ON s.id = b.supplier_id LEFT JOIN locations l ON l.id = b.location_id LEFT JOIN stock_movements sm ON sm.balance_id = b.id',
                            'where' => $w, 'params' => $p, 'group' => 'b.id, mt.code, mt.name, s.name, wh.code, l.code, b.quality_status, b.qty, u.code', 'having' => 'ABS(b.qty - COALESCE(SUM(sm.qty_signed), 0)) >= 0.001', 'order' => 'mt.code, wh.code, b.id'];
                }],
            'pallet' => ['title' => 'Laporan Stok per Pallet/Nicktanner (kondisi saat ini)', 'group' => 'Inventory', 'filters' => ['material_id', 'supplier_id', 'warehouse_id', 'category_id'],
                'cols' => ['label' => ['Label wadah', 'text'], 'jenis' => ['Jenis', 'text'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'supplier' => ['Supplier/PT', 'text'], 'gudang' => ['Gudang', 'text'], 'lokasi' => ['Lokasi', 'text'],
                           'awal' => ['Isi awal', 'qty'], 'sisa' => ['Isi sisa', 'qty'], 'satuan' => ['Satuan', 'text'], 'asal' => ['Asal', 'text']],
                'sql' => function (array $f): array {
                    $w = ["su.status = 'ACTIVE'", 'su.qty_remaining > 0']; $p = []; self::w($f, ['material_id' => 'su.material_id', 'supplier_id' => 'b.supplier_id', 'warehouse_id' => 'b.warehouse_id', 'category_id' => 'mt.category_id'], $w, $p);
                    return ['select' => "su.label AS label, ct.name AS jenis, mt.code AS kode, mt.name AS bahan, COALESCE(s.name, '-') AS supplier, w.code AS gudang, COALESCE(l.code, '-') AS lokasi, su.qty_initial AS awal, su.qty_remaining AS sisa, u.code AS satuan, su.source_type AS asal",
                            'from' => 'stock_units su JOIN stock_balances b ON b.id = su.balance_id JOIN materials mt ON mt.id = su.material_id JOIN units u ON u.id = mt.unit_id JOIN container_types ct ON ct.id = su.container_type_id LEFT JOIN suppliers s ON s.id = b.supplier_id JOIN warehouses w ON w.id = b.warehouse_id LEFT JOIN locations l ON l.id = b.location_id',
                            'where' => $w, 'params' => $p, 'order' => 'mt.code, w.code, su.id'];
                }],
            'stok_harian' => ['title' => 'Laporan Pergerakan Stok Harian (satu bulan)', 'group' => 'Inventory', 'filters' => ['month', 'year', 'material_id', 'supplier_id', 'warehouse_id', 'category_id'],
                'cols' => ['d' => ['Tanggal', 'date'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'gudang' => ['Gudang', 'text'], 'awal' => ['Saldo awal', 'milli'], 'masuk' => ['Masuk', 'milli'],
                           's1' => ['Keluar S1', 'milli'], 's2' => ['Keluar S2', 'milli'], 's3' => ['Keluar S3', 'milli'], 'luar' => ['Keluar luar shift', 'milli'], 'tin' => ['Transfer masuk', 'milli'], 'tout' => ['Transfer keluar', 'milli'],
                           'rin' => ['Repacking masuk (+)', 'milli'], 'rout' => ['Repacking keluar (-)', 'milli'], 'adj' => ['Penyesuaian', 'milli'], 'akhir' => ['Saldo akhir', 'milli'], 'satuan' => ['Satuan', 'text']],
                'rows' => function (array $f): array { return self::stockRows($f, false); }],
            'rekap_bulanan' => ['title' => 'Laporan Rekap Stok Bulanan (satu tahun)', 'group' => 'Inventory', 'filters' => ['year', 'material_id', 'warehouse_id', 'category_id'],
                'cols' => ['bulan' => ['Bulan', 'text'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'gudang' => ['Gudang', 'text'], 'awal' => ['Saldo awal', 'milli'], 'masuk' => ['Masuk', 'milli'],
                           'keluar' => ['Keluar', 'milli'], 'tin' => ['Transfer masuk', 'milli'], 'tout' => ['Transfer keluar', 'milli'], 'rin' => ['Repacking masuk (+)', 'milli'], 'rout' => ['Repacking keluar (-)', 'milli'], 'adj' => ['Penyesuaian', 'milli'], 'akhir' => ['Saldo akhir', 'milli'], 'satuan' => ['Satuan', 'text']],
                'rows' => function (array $f): array { return self::stockRows($f, true); }],
            'transfer' => ['title' => 'Laporan Transfer Bahan / Sisa Produksi', 'group' => 'Inventory', 'filters' => ['from', 'to', 'material_id', 'category_id'],
                'cols' => ['d' => ['Tanggal', 'date'], 'no' => ['No. Transfer', 'text'], 'jenis' => ['Jenis', 'text'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'qty' => ['Jumlah', 'qty'], 'satuan' => ['Satuan', 'text'], 'tujuan' => ['Gudang tujuan', 'text'], 'ref' => ['Ref. produksi', 'text'], 'petugas' => ['Petugas', 'text']],
                'sql' => function (array $f) use ($name): array {
                    $w = ["t.status = 'POSTED'"]; $p = []; self::w($f, ['from' => 't.effective_date', 'to' => 't.effective_date', 'material_id' => 't.material_id', 'category_id' => 'm.category_id'], $w, $p);
                    return ['select' => "t.effective_date AS d, t.transfer_no AS no, CASE WHEN t.transfer_type = 'INTERNAL' THEN 'Internal' ELSE 'Sisa produksi' END AS jenis, m.code AS kode, m.name AS bahan, t.qty_total AS qty, u.code AS satuan, w.code AS tujuan, t.production_ref AS ref, $name AS petugas",
                            'from' => 'transfers t JOIN materials m ON m.id = t.material_id JOIN units u ON u.id = t.unit_id JOIN warehouses w ON w.id = t.to_warehouse_id LEFT JOIN admins a ON a.id = t.admin_id LEFT JOIN api_users au ON au.id = t.api_user_id',
                            'where' => $w, 'params' => $p, 'order' => 't.effective_date, t.id'];
                }],
            'repacking' => ['title' => 'Laporan Repacking', 'group' => 'Inventory', 'filters' => ['from', 'to', 'material_id', 'warehouse_id', 'category_id'],
                'cols' => ['d' => ['Tanggal', 'date'], 'no' => ['No. Repacking', 'text'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'gudang' => ['Gudang', 'text'], 'proses' => ['Proses', 'text'], 'sebelum' => ['Sebelum', 'qty'], 'layak' => ['Hasil', 'qty'],
                           'sisa' => ['Sisa', 'qty'], 'selisih' => ['Selisih', 'qty'], 'satuan' => ['Satuan', 'text'], 'alasan' => ['Alasan selisih', 'text'], 'petugas' => ['Petugas', 'text']],
                'sql' => function (array $f) use ($name): array {
                    $w = ["r.status = 'POSTED'"]; $p = []; self::w($f, ['from' => 'r.effective_date', 'to' => 'r.effective_date', 'material_id' => 'r.material_id', 'warehouse_id' => 'r.warehouse_id', 'category_id' => 'm.category_id'], $w, $p);
                    return ['select' => "r.effective_date AS d, r.repack_no AS no, m.code AS kode, m.name AS bahan, w.code AS gudang, CONCAT(r.source_quality, ' → ', r.target_quality) AS proses, r.qty_before AS sebelum, r.qty_good AS layak, r.qty_remaining_bad AS sisa, r.qty_loss AS selisih, u.code AS satuan, r.loss_reason AS alasan, $name AS petugas",
                            'from' => 'repackings r JOIN materials m ON m.id = r.material_id JOIN units u ON u.id = r.unit_id JOIN warehouses w ON w.id = r.warehouse_id LEFT JOIN admins a ON a.id = r.admin_id LEFT JOIN api_users au ON au.id = r.api_user_id',
                            'where' => $w, 'params' => $p, 'order' => 'r.effective_date, r.id'];
                }],
            'opname' => ['title' => 'Laporan Stock Opname', 'group' => 'Inventory', 'filters' => ['from', 'to', 'warehouse_id', 'material_id', 'category_id'],
                'cols' => ['sesi' => ['No. Sesi', 'text'], 'gudang' => ['Gudang', 'text'], 'status' => ['Status', 'text'], 'dibuat' => ['Dibuat', 'datetime'], 'disetujui' => ['Disetujui', 'datetime'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'supplier' => ['Supplier/PT', 'text'],
                           'mutu' => ['Mutu', 'text'], 'sistem' => ['Saldo sistem', 'qty'], 'fisik' => ['Hitung fisik', 'qty'], 'selisih' => ['Selisih', 'qty'], 'satuan' => ['Satuan', 'text'], 'alasan' => ['Alasan', 'text'], 'adj' => ['No. penyesuaian', 'text']],
                'sql' => function (array $f): array {
                    $w = []; $p = []; self::w($f, ['warehouse_id' => 's.warehouse_id', 'material_id' => 'b.material_id', 'category_id' => 'm.category_id'], $w, $p);
                    $w[] = 's.created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; $w[] = 's.created_at < DATE_ADD(?, INTERVAL 1 DAY)'; $p[] = $f['to'];
                    return ['select' => "s.session_no AS sesi, w.code AS gudang, s.status AS status, s.created_at AS dibuat, s.approved_at AS disetujui, m.code AS kode, m.name AS bahan, COALESCE(sp.name, '-') AS supplier, b.quality_status AS mutu, i.system_qty AS sistem, i.physical_qty AS fisik, i.diff_qty AS selisih, u.code AS satuan, i.reason AS alasan, adj.adj_no AS adj",
                            'from' => 'stock_opname_items i JOIN stock_opname_sessions s ON s.id = i.session_id JOIN stock_balances b ON b.id = i.balance_id JOIN materials m ON m.id = b.material_id JOIN units u ON u.id = m.unit_id JOIN warehouses w ON w.id = s.warehouse_id LEFT JOIN suppliers sp ON sp.id = b.supplier_id LEFT JOIN stock_adjustments adj ON adj.id = i.adjustment_id',
                            'where' => $w, 'params' => $p, 'order' => 's.id, m.code'];
                }],
            'suhu' => ['title' => 'Laporan Suhu & Kelembapan', 'group' => 'Monitoring Suhu', 'filters' => ['from', 'to', 'device_id', 'warehouse_id', 'status'], 'status_opts' => ['AMAN', 'WASPADA', 'BAHAYA', 'PERLU_KOREKSI'],
                'cols' => ['ukur' => ['Waktu ukur', 'datetime'], 'terima' => ['Waktu terima', 'datetime'], 'alat' => ['Alat', 'text'], 'gudang' => ['Gudang', 'text'], 'suhu' => ['Suhu (°C)', 'dec2'], 'st' => ['Status suhu', 'text'], 'rh' => ['Kelembapan (%)', 'dec2'], 'sr' => ['Status RH', 'text'],
                           'sumber' => ['Sumber', 'text'], 'ocr_t' => ['Suhu OCR asli', 'dec2'], 'ocr_h' => ['RH OCR asli', 'dec2'], 'jadwal' => ['Jadwal', 'text'], 'terlambat' => ['Data terlambat', 'text'], 'petugas' => ['Petugas', 'text'], 'catatan' => ['Catatan koreksi', 'text']],
                'sql' => function (array $f): array {
                    $w = ['r.measured_at >= ?', 'r.measured_at < DATE_ADD(?, INTERVAL 1 DAY)']; $p = [$f['from'] . ' 00:00:00', $f['to']]; self::w($f, ['device_id' => 'r.device_id', 'warehouse_id' => 'd.warehouse_id'], $w, $p);
                    if (in_array($f['status'], ['AMAN', 'WASPADA', 'BAHAYA', 'PERLU_KOREKSI'], true)) { $w[] = '(r.temp_status = ? OR r.humidity_status = ?)'; array_push($p, $f['status'], $f['status']); }
                    return ['select' => "r.measured_at AS ukur, r.received_at AS terima, r.device_code AS alat, wh.code AS gudang, r.final_temperature AS suhu, r.temp_status AS st, r.final_humidity AS rh, r.humidity_status AS sr, r.source AS sumber, r.ocr_temperature AS ocr_t, r.ocr_humidity AS ocr_h, COALESCE(sc.name, 'tambahan') AS jadwal, CASE WHEN r.is_late_data = 1 THEN 'ya' ELSE 'tidak' END AS terlambat, au.full_name AS petugas, r.correction_note AS catatan",
                            'from' => 'temp_readings r JOIN temp_devices d ON d.id = r.device_id JOIN warehouses wh ON wh.id = d.warehouse_id LEFT JOIN temp_schedules sc ON sc.id = r.schedule_id LEFT JOIN api_users au ON au.id = r.api_user_id',
                            'where' => $w, 'params' => $p, 'order' => 'r.measured_at, r.id'];
                }],
            'alarm' => ['title' => 'Laporan Rekap Status Alarm Suhu', 'group' => 'Monitoring Suhu', 'filters' => ['from', 'to', 'device_id', 'warehouse_id'],
                'cols' => ['d' => ['Tanggal', 'text'], 'alat' => ['Alat', 'text'], 'kind' => ['Jenis', 'text'], 'level' => ['Tingkat', 'text'], 'jumlah' => ['Jumlah alarm', 'int'], 'diakui' => ['Sudah diakui', 'int']],
                'sql' => function (array $f): array {
                    $w = ['a.occurred_at >= ?', 'a.occurred_at < DATE_ADD(?, INTERVAL 1 DAY)']; $p = [$f['from'] . ' 00:00:00', $f['to']]; self::w($f, ['device_id' => 'a.device_id', 'warehouse_id' => 'd.warehouse_id'], $w, $p);
                    return ['select' => "SUBSTR(CAST(a.occurred_at AS CHAR), 1, 10) AS d, d.code AS alat, a.kind AS kind, a.level AS level, COUNT(*) AS jumlah, SUM(CASE WHEN a.acknowledged_at IS NOT NULL THEN 1 ELSE 0 END) AS diakui",
                            'from' => 'temp_alarms a JOIN temp_devices d ON d.id = a.device_id', 'where' => $w, 'params' => $p, 'group' => 'SUBSTR(CAST(a.occurred_at AS CHAR), 1, 10), d.code, a.kind, a.level', 'order' => '1, d.code'];
                }],
            'jadwal' => ['title' => 'Laporan Rekap Jadwal Pemeriksaan Suhu', 'group' => 'Monitoring Suhu', 'filters' => ['from', 'to', 'device_id', 'warehouse_id', 'status'], 'status_opts' => ['BELUM_DIPERIKSA', 'SUDAH_DIPERIKSA', 'TERLAMBAT', 'TERLEWAT'],
                'cols' => ['d' => ['Tanggal', 'date'], 'jam' => ['Jam jadwal', 'text'], 'jadwal' => ['Jadwal', 'text'], 'alat' => ['Alat', 'text'], 'status' => ['Status', 'text'], 'diperiksa' => ['Waktu pemenuhan', 'datetime'], 'jejak' => ['Pernah terlambat', 'text']],
                'sql' => function (array $f): array {
                    $w = ['st.check_date >= ?', 'st.check_date <= ?']; $p = [$f['from'], $f['to']]; self::w($f, ['device_id' => 'st.device_id', 'warehouse_id' => 'd.warehouse_id'], $w, $p);
                    if (in_array($f['status'], ['BELUM_DIPERIKSA', 'SUDAH_DIPERIKSA', 'TERLAMBAT', 'TERLEWAT'], true)) { $w[] = 'st.status = ?'; $p[] = $f['status']; }
                    return ['select' => "st.check_date AS d, st.schedule_time AS jam, s.name AS jadwal, d.code AS alat, st.status AS status, st.fulfilled_at AS diperiksa, CASE WHEN st.late_flagged_at IS NOT NULL THEN 'ya' ELSE 'tidak' END AS jejak",
                            'from' => 'temp_schedule_status st JOIN temp_schedules s ON s.id = st.schedule_id JOIN temp_devices d ON d.id = st.device_id', 'where' => $w, 'params' => $p, 'order' => 'st.check_date, st.schedule_time, d.code'];
                }],
            // ===== Laporan tambahan (revisi 2 Nov 2026) =====
            'kartu_stok' => ['title' => 'Kartu Stok per Bahan (mutasi & saldo berjalan)', 'group' => 'Inventory', 'filters' => ['from', 'to', 'material_id', 'warehouse_id', 'supplier_id'],
                'cols' => ['d' => ['Tanggal', 'date'], 'waktu' => ['Waktu', 'datetime'], 'jenis' => ['Jenis mutasi', 'text'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'gudang' => ['Gudang', 'text'], 'supplier' => ['Supplier/PT', 'text'], 'mutu' => ['Mutu', 'text'],
                           'masuk' => ['Masuk', 'qty'], 'keluar' => ['Keluar', 'qty'], 'saldo' => ['Saldo baris setelah mutasi', 'qty'], 'satuan' => ['Satuan', 'text'], 'ket' => ['Keterangan', 'text']],
                'sql' => function (array $f): array {
                    $w = []; $p = []; self::w($f, ['from' => 'm.effective_date', 'to' => 'm.effective_date', 'material_id' => 'm.material_id', 'warehouse_id' => 'm.warehouse_id', 'supplier_id' => 'm.supplier_id'], $w, $p);
                    return ['select' => "m.effective_date AS d, m.occurred_at AS waktu, m.movement_type AS jenis, mt.code AS kode, mt.name AS bahan, w.code AS gudang, COALESCE(s.name, '-') AS supplier, m.quality_status AS mutu, CASE WHEN m.qty_signed > 0 THEN m.qty_signed ELSE 0 END AS masuk, CASE WHEN m.qty_signed < 0 THEN -m.qty_signed ELSE 0 END AS keluar, m.balance_after AS saldo, u.code AS satuan, m.notes AS ket",
                            'from' => 'stock_movements m JOIN materials mt ON mt.id = m.material_id JOIN units u ON u.id = m.unit_id JOIN warehouses w ON w.id = m.warehouse_id LEFT JOIN suppliers s ON s.id = m.supplier_id',
                            'where' => $w, 'params' => $p, 'order' => 'mt.code, m.warehouse_id, m.balance_id, m.id'];
                }],
            'stok_minmax' => ['title' => 'Laporan Stok di Bawah Minimum / di Atas Maksimum', 'group' => 'Inventory', 'filters' => ['material_id', 'category_id', 'status'], 'status_opts' => ['DI_BAWAH_MINIMUM', 'DI_ATAS_MAKSIMUM', 'NORMAL'],
                'cols' => ['kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'kategori' => ['Kategori', 'text'], 'total' => ['Stok layak saat ini', 'qty'], 'mn' => ['Batas minimum', 'qty'], 'mx' => ['Batas maksimum', 'qty'], 'selisih' => ['Kurang (-) / Lebih (+)', 'qty'], 'satuan' => ['Satuan', 'text'], 'status' => ['Status', 'text']],
                'sql' => function (array $f): array {
                    $w = []; $p = []; self::w($f, ['material_id' => 'q.id', 'category_id' => 'q.category_id'], $w, $p);
                    if (in_array($f['status'], ['DI_BAWAH_MINIMUM', 'DI_ATAS_MAKSIMUM', 'NORMAL'], true)) { $w[] = 'q.status = ?'; $p[] = $f['status']; }
                    return ['select' => 'q.kode, q.bahan, q.kategori, q.total, q.mn, q.mx, q.selisih, q.satuan, q.status',
                            'from' => "(SELECT mt.id, mt.category_id, mt.code AS kode, mt.name AS bahan, mc.name AS kategori, COALESCE(b.tot, 0) AS total, mt.min_stock AS mn, mt.max_stock AS mx, u.code AS satuan,
                                CASE WHEN mt.min_stock IS NOT NULL AND COALESCE(b.tot, 0) < mt.min_stock THEN COALESCE(b.tot, 0) - mt.min_stock
                                     WHEN mt.max_stock IS NOT NULL AND COALESCE(b.tot, 0) > mt.max_stock THEN COALESCE(b.tot, 0) - mt.max_stock ELSE 0 END AS selisih,
                                CASE WHEN mt.min_stock IS NOT NULL AND COALESCE(b.tot, 0) < mt.min_stock THEN 'DI_BAWAH_MINIMUM'
                                     WHEN mt.max_stock IS NOT NULL AND COALESCE(b.tot, 0) > mt.max_stock THEN 'DI_ATAS_MAKSIMUM' ELSE 'NORMAL' END AS status
                                FROM materials mt JOIN units u ON u.id = mt.unit_id JOIN material_categories mc ON mc.id = mt.category_id
                                LEFT JOIN (SELECT material_id, SUM(qty) AS tot FROM stock_balances WHERE quality_status = 'LAYAK' GROUP BY material_id) b ON b.material_id = mt.id
                                WHERE mt.is_active = 1 AND (mt.min_stock IS NOT NULL OR mt.max_stock IS NOT NULL)) q",
                            'where' => $w, 'params' => $p, 'order' => "FIELD(q.status, 'DI_BAWAH_MINIMUM', 'DI_ATAS_MAKSIMUM', 'NORMAL'), q.kode"];
                }],
            'pemakaian' => ['title' => 'Laporan Pemakaian Bahan per Hari & per Shift', 'group' => 'Inventory', 'filters' => ['from', 'to', 'material_id', 'category_id'],
                'cols' => ['d' => ['Tanggal', 'date'], 'kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 's1' => ['Shift 1', 'qty'], 's2' => ['Shift 2', 'qty'], 's3' => ['Shift 3', 'qty'], 'luar' => ['Luar shift', 'qty'], 'total' => ['Total', 'qty'], 'satuan' => ['Satuan', 'text']],
                'sql' => function (array $f): array {
                    $w = ["i.status = 'POSTED'"]; $p = []; self::w($f, ['from' => 'i.effective_date', 'to' => 'i.effective_date', 'material_id' => 'i.material_id', 'category_id' => 'm.category_id'], $w, $p);
                    return ['select' => "i.effective_date AS d, m.code AS kode, m.name AS bahan, SUM(CASE WHEN sh.shift_no = 1 THEN i.qty_total ELSE 0 END) AS s1, SUM(CASE WHEN sh.shift_no = 2 THEN i.qty_total ELSE 0 END) AS s2, SUM(CASE WHEN sh.shift_no = 3 THEN i.qty_total ELSE 0 END) AS s3, SUM(CASE WHEN sh.shift_no IS NULL THEN i.qty_total ELSE 0 END) AS luar, SUM(i.qty_total) AS total, u.code AS satuan",
                            'from' => 'issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id LEFT JOIN shifts sh ON sh.id = i.shift_id',
                            'where' => $w, 'params' => $p, 'group' => 'i.effective_date, m.id, m.code, m.name, u.code', 'order' => 'i.effective_date, m.code'];
                }],
            'pemakaian_rata' => ['title' => 'Laporan Ringkasan Pemakaian Bahan & Rata-rata per Hari', 'group' => 'Inventory', 'filters' => ['from', 'to', 'material_id', 'category_id'],
                'cols' => ['kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 's1' => ['Shift 1', 'qty'], 's2' => ['Shift 2', 'qty'], 's3' => ['Shift 3', 'qty'], 'luar' => ['Luar shift', 'qty'], 'total' => ['Total pemakaian', 'qty'], 'hari' => ['Hari ada pemakaian', 'int'], 'rata' => ['Rata-rata per hari kalender', 'dec2'], 'satuan' => ['Satuan', 'text']],
                'sql' => function (array $f): array {
                    $w = ["i.status = 'POSTED'"]; $p = []; self::w($f, ['from' => 'i.effective_date', 'to' => 'i.effective_date', 'material_id' => 'i.material_id', 'category_id' => 'm.category_id'], $w, $p);
                    $days = max(1, (int)((strtotime($f['to']) - strtotime($f['from'])) / 86400) + 1);
                    return ['select' => "m.code AS kode, m.name AS bahan, SUM(CASE WHEN sh.shift_no = 1 THEN i.qty_total ELSE 0 END) AS s1, SUM(CASE WHEN sh.shift_no = 2 THEN i.qty_total ELSE 0 END) AS s2, SUM(CASE WHEN sh.shift_no = 3 THEN i.qty_total ELSE 0 END) AS s3, SUM(CASE WHEN sh.shift_no IS NULL THEN i.qty_total ELSE 0 END) AS luar, SUM(i.qty_total) AS total, COUNT(DISTINCT i.effective_date) AS hari, ROUND(SUM(i.qty_total) / $days, 2) AS rata, u.code AS satuan",
                            'from' => 'issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id LEFT JOIN shifts sh ON sh.id = i.shift_id',
                            'where' => $w, 'params' => $p, 'group' => 'm.id, m.code, m.name, u.code', 'order' => 'm.code'];
                }],
            'rekap_supplier' => ['title' => 'Laporan Rekap Kedatangan per Supplier/PT', 'group' => 'Inventory', 'filters' => ['from', 'to', 'supplier_id', 'material_id', 'category_id'],
                'cols' => ['supplier' => ['Supplier/PT', 'text'], 'kali' => ['Jumlah kedatangan', 'int'], 'bahan' => ['Jenis bahan', 'int'], 'wadah' => ['Total wadah', 'int'], 'qty' => ['Total volume', 'qty'], 'satuan' => ['Satuan', 'text'], 'pertama' => ['Kedatangan pertama', 'date'], 'terakhir' => ['Kedatangan terakhir', 'date']],
                'sql' => function (array $f): array {
                    $w = ["r.status = 'POSTED'"]; $p = []; self::w($f, ['from' => 'r.effective_date', 'to' => 'r.effective_date', 'supplier_id' => 'r.supplier_id', 'material_id' => 'r.material_id', 'category_id' => 'm.category_id'], $w, $p);
                    return ['select' => 's.name AS supplier, COUNT(*) AS kali, COUNT(DISTINCT r.material_id) AS bahan, SUM(r.container_count) AS wadah, SUM(r.qty_total) AS qty, u.code AS satuan, MIN(r.effective_date) AS pertama, MAX(r.effective_date) AS terakhir',
                            'from' => 'receipts r JOIN suppliers s ON s.id = r.supplier_id JOIN materials m ON m.id = r.material_id JOIN units u ON u.id = r.unit_id',
                            'where' => $w, 'params' => $p, 'group' => 's.id, s.name, u.id, u.code', 'order' => 's.name, u.code'];
                }],
            'selisih_opname' => ['title' => 'Laporan Selisih Stock Opname per Bahan', 'group' => 'Inventory', 'filters' => ['from', 'to', 'warehouse_id', 'material_id', 'category_id'],
                'cols' => ['kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'gudang' => ['Gudang', 'text'], 'kali' => ['Jumlah item opname', 'int'], 'berselisih' => ['Item berselisih', 'int'], 'plus' => ['Total lebih (+)', 'qty'], 'minus' => ['Total kurang (-)', 'qty'], 'net' => ['Selisih bersih', 'qty'], 'satuan' => ['Satuan', 'text']],
                'sql' => function (array $f): array {
                    $w = ["s.status = 'APPROVED'", 'i.physical_qty IS NOT NULL']; $p = []; self::w($f, ['warehouse_id' => 's.warehouse_id', 'material_id' => 'b.material_id', 'category_id' => 'm.category_id'], $w, $p);
                    $w[] = 's.created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; $w[] = 's.created_at < DATE_ADD(?, INTERVAL 1 DAY)'; $p[] = $f['to'];
                    return ['select' => 'm.code AS kode, m.name AS bahan, w.code AS gudang, COUNT(*) AS kali, SUM(CASE WHEN i.diff_qty <> 0 THEN 1 ELSE 0 END) AS berselisih, SUM(CASE WHEN i.diff_qty > 0 THEN i.diff_qty ELSE 0 END) AS plus, SUM(CASE WHEN i.diff_qty < 0 THEN -i.diff_qty ELSE 0 END) AS minus, SUM(i.diff_qty) AS net, u.code AS satuan',
                            'from' => 'stock_opname_items i JOIN stock_opname_sessions s ON s.id = i.session_id JOIN stock_balances b ON b.id = i.balance_id JOIN materials m ON m.id = b.material_id JOIN units u ON u.id = m.unit_id JOIN warehouses w ON w.id = s.warehouse_id',
                            'where' => $w, 'params' => $p, 'group' => 'm.id, m.code, m.name, w.id, w.code, u.code', 'order' => 'ABS(SUM(i.diff_qty)) DESC, m.code'];
                }],
            'hasil_repacking' => ['title' => 'Laporan Hasil Repacking: Persentase Layak & Rusak', 'group' => 'Inventory', 'filters' => ['from', 'to', 'material_id', 'warehouse_id', 'category_id'],
                'cols' => ['kode' => ['Kode', 'text'], 'bahan' => ['Bahan', 'text'], 'gudang' => ['Gudang', 'text'], 'kali' => ['Jumlah proses', 'int'], 'sebelum' => ['Total sebelum', 'qty'], 'layak' => ['Total hasil layak', 'qty'], 'sisa' => ['Total sisa rusak', 'qty'], 'loss' => ['Total selisih', 'qty'], 'pl' => ['% Layak', 'dec2'], 'pr' => ['% Rusak + selisih', 'dec2'], 'satuan' => ['Satuan', 'text']],
                'sql' => function (array $f): array {
                    $w = ["r.status = 'POSTED'"]; $p = []; self::w($f, ['from' => 'r.effective_date', 'to' => 'r.effective_date', 'material_id' => 'r.material_id', 'warehouse_id' => 'r.warehouse_id', 'category_id' => 'm.category_id'], $w, $p);
                    return ['select' => 'm.code AS kode, m.name AS bahan, w.code AS gudang, COUNT(*) AS kali, SUM(r.qty_before) AS sebelum, SUM(r.qty_good) AS layak, SUM(r.qty_remaining_bad) AS sisa, SUM(r.qty_loss) AS loss, ROUND(100 * SUM(r.qty_good) / NULLIF(SUM(r.qty_before), 0), 2) AS pl, ROUND(100 - 100 * SUM(r.qty_good) / NULLIF(SUM(r.qty_before), 0), 2) AS pr, u.code AS satuan',
                            'from' => 'repackings r JOIN materials m ON m.id = r.material_id JOIN units u ON u.id = r.unit_id JOIN warehouses w ON w.id = r.warehouse_id',
                            'where' => $w, 'params' => $p, 'group' => 'm.id, m.code, m.name, w.id, w.code, u.code', 'order' => 'm.code, w.code'];
                }],
            'kepatuhan_jadwal' => ['title' => 'Laporan Kepatuhan Jadwal Cek Suhu per Alat', 'group' => 'Monitoring Suhu', 'filters' => ['from', 'to', 'device_id', 'warehouse_id'],
                'cols' => ['alat' => ['Alat', 'text'], 'gudang' => ['Gudang', 'text'], 'total' => ['Total jadwal', 'int'], 'tepat' => ['Sudah diperiksa', 'int'], 'telat' => ['Terlambat', 'int'], 'lewat' => ['Terlewat', 'int'], 'belum' => ['Belum diperiksa', 'int'], 'pct' => ['% Dipenuhi (tepat + terlambat)', 'dec2']],
                'sql' => function (array $f): array {
                    $w = ['st.check_date >= ?', 'st.check_date <= ?']; $p = [$f['from'], $f['to']]; self::w($f, ['device_id' => 'st.device_id', 'warehouse_id' => 'd.warehouse_id'], $w, $p);
                    return ['select' => "d.code AS alat, wh.code AS gudang, COUNT(*) AS total, SUM(CASE WHEN st.status = 'SUDAH_DIPERIKSA' THEN 1 ELSE 0 END) AS tepat, SUM(CASE WHEN st.status = 'TERLAMBAT' THEN 1 ELSE 0 END) AS telat, SUM(CASE WHEN st.status = 'TERLEWAT' THEN 1 ELSE 0 END) AS lewat, SUM(CASE WHEN st.status = 'BELUM_DIPERIKSA' THEN 1 ELSE 0 END) AS belum, ROUND(100 * SUM(CASE WHEN st.status IN ('SUDAH_DIPERIKSA','TERLAMBAT') THEN 1 ELSE 0 END) / COUNT(*), 2) AS pct",
                            'from' => 'temp_schedule_status st JOIN temp_devices d ON d.id = st.device_id JOIN warehouses wh ON wh.id = d.warehouse_id', 'where' => $w, 'params' => $p, 'group' => 'd.id, d.code, wh.code', 'order' => 'd.code'];
                }],
            'suhu_luar_batas' => ['title' => 'Laporan Frekuensi Suhu/Kelembapan di Luar Batas per Hari', 'group' => 'Monitoring Suhu', 'filters' => ['from', 'to', 'device_id', 'warehouse_id'],
                'cols' => ['d' => ['Tanggal', 'date'], 'alat' => ['Alat', 'text'], 'gudang' => ['Gudang', 'text'], 'baca' => ['Jumlah pembacaan', 'int'], 'luar' => ['Pembacaan di luar batas', 'int'], 'pct' => ['% di luar batas', 'dec2'], 'tmax' => ['Suhu tertinggi (°C)', 'dec2'], 'hmax' => ['RH tertinggi (%)', 'dec2'], 'awal' => ['Pertama di luar batas', 'datetime'], 'akhir' => ['Terakhir di luar batas', 'datetime'], 'rentang' => ['Rentang (menit)', 'int']],
                'sql' => function (array $f): array {
                    $w = ['r.measured_at >= ?', 'r.measured_at < DATE_ADD(?, INTERVAL 1 DAY)', 'r.final_temperature IS NOT NULL']; $p = [$f['from'] . ' 00:00:00', $f['to']]; self::w($f, ['device_id' => 'r.device_id', 'warehouse_id' => 'd.warehouse_id'], $w, $p);
                    $out = "(r.temp_status IN ('WASPADA','BAHAYA') OR r.humidity_status IN ('WASPADA','BAHAYA'))";
                    return ['select' => "DATE(r.measured_at) AS d, d.code AS alat, wh.code AS gudang, COUNT(*) AS baca, SUM(CASE WHEN $out THEN 1 ELSE 0 END) AS luar, ROUND(100 * SUM(CASE WHEN $out THEN 1 ELSE 0 END) / COUNT(*), 2) AS pct, MAX(r.final_temperature) AS tmax, MAX(r.final_humidity) AS hmax, MIN(CASE WHEN $out THEN r.measured_at END) AS awal, MAX(CASE WHEN $out THEN r.measured_at END) AS akhir, COALESCE(TIMESTAMPDIFF(MINUTE, MIN(CASE WHEN $out THEN r.measured_at END), MAX(CASE WHEN $out THEN r.measured_at END)), 0) AS rentang",
                            'from' => 'temp_readings r JOIN temp_devices d ON d.id = r.device_id JOIN warehouses wh ON wh.id = d.warehouse_id', 'where' => $w, 'params' => $p, 'group' => 'DATE(r.measured_at), d.id, d.code, wh.code', 'order' => '1, d.code'];
                }],
            'audit' => ['title' => 'Laporan Aktivitas Admin (Audit Log)', 'group' => 'Sistem', 'filters' => ['from', 'to'],
                'cols' => ['waktu' => ['Waktu', 'datetime'], 'tipe' => ['Pelaku', 'text'], 'label' => ['Akun', 'text'], 'aksi' => ['Aksi', 'text'], 'entitas' => ['Entitas', 'text'], 'ket' => ['Keterangan', 'text'], 'ip' => ['IP', 'text']],
                'sql' => function (array $f): array {
                    return ['select' => "created_at AS waktu, actor_type AS tipe, actor_label AS label, action AS aksi, CONCAT(COALESCE(entity_type, ''), CASE WHEN entity_id IS NULL THEN '' ELSE CONCAT(' #', entity_id) END) AS entitas, description AS ket, ip_address AS ip",
                            'from' => 'audit_logs', 'where' => ['created_at >= ?', 'created_at < DATE_ADD(?, INTERVAL 1 DAY)'], 'params' => [$f['from'] . ' 00:00:00', $f['to']], 'order' => 'id'];
                }],
        ];
    }

    /** Baris dari StockReport (harian/bulanan) diratakan dengan nama bahan/gudang. Hanya satuan yang sama yang berbaris, tidak dijumlahkan. */
    private static function stockRows(array $f, bool $yearly): array
    {
        $ids = null;
        if ($f['material_id'] > 0 || $f['category_id'] > 0) {
            $w = ['1=1']; $p = [];
            if ($f['material_id'] > 0) { $w[] = 'id = ?'; $p[] = $f['material_id']; }
            if ($f['category_id'] > 0) { $w[] = 'category_id = ?'; $p[] = $f['category_id']; }
            $ids = array_map('intval', array_column(Database::fetchAll('SELECT id FROM materials WHERE ' . implode(' AND ', $w), $p), 'id'));
        }
        $flt = ['material_ids' => $ids, 'warehouse_id' => $f['warehouse_id'] ?: null, 'supplier_id' => $f['supplier_id'] ?: null];
        $mats = [];
        foreach (Database::fetchAll('SELECT m.id, m.code, m.name, u.code AS ucode FROM materials m JOIN units u ON u.id = m.unit_id') as $m) { $mats[(int)$m['id']] = $m; }
        $whs = array_column(Database::fetchAll('SELECT id, code FROM warehouses'), 'code', 'id');
        $out = [];
        if (!$yearly) {
            foreach (StockReport::month($f['year'], $f['month'], $flt) as $r) {
                $m = $mats[$r['material_id']];
                $out[] = ['d' => $r['date'], 'kode' => $m['code'], 'bahan' => $m['name'], 'gudang' => $whs[$r['warehouse_id']] ?? '?', 'awal' => $r['opening'], 'masuk' => $r['in'], 's1' => $r['s1'], 's2' => $r['s2'],
                          's3' => $r['s3'], 'luar' => $r['none'], 'tin' => $r['tin'], 'tout' => $r['tout'], 'rin' => $r['rin'], 'rout' => $r['rout'], 'adj' => $r['adj'], 'akhir' => $r['closing'], 'satuan' => $m['ucode']];
            }
            usort($out, fn($a, $b) => [$a['d'], $a['kode'], $a['gudang']] <=> [$b['d'], $b['kode'], $b['gudang']]);   // urut tanggal, lalu bahan
        } else {
            foreach (StockReport::year($f['year'], $flt) as $key => $months) {
                [$mid, $wid, $q] = explode('|', $key);
                $m = $mats[(int)$mid];
                foreach ($months as $mo => $r) {
                    if ($r['status'] !== 'OK') { continue; }   // bulan tanpa data / belum berjalan tidak dibuat barisnya
                    $out[] = ['bulan' => month_name($mo) . ' ' . $f['year'], 'kode' => $m['code'], 'bahan' => $m['name'], 'gudang' => $whs[(int)$wid] ?? '?', 'awal' => $r['opening'], 'masuk' => $r['in'], 'keluar' => $r['out'],
                              'tin' => $r['tin'], 'tout' => $r['tout'], 'rin' => $r['rin'], 'rout' => $r['rout'], 'adj' => $r['adj'], 'akhir' => $r['closing'], 'satuan' => $m['ucode']];
                }
            }
        }
        return $out;
    }

    private static function build(array $def, array $f): array
    {
        $q = $def['sql']($f);
        $sql = 'SELECT ' . $q['select'] . ' FROM ' . $q['from'] . ($q['where'] ? ' WHERE ' . implode(' AND ', $q['where']) : '')
             . (!empty($q['group']) ? ' GROUP BY ' . $q['group'] : '') . (!empty($q['having']) ? ' HAVING ' . $q['having'] : '');
        return [$sql, $q['order'], $q['params']];
    }

    /** @return array{rows:array,total:int} (limit null = semua, maksimum MAX_EXPORT) */
    public static function run(string $key, array $f, ?int $limit = null, int $offset = 0): array
    {
        $defs = self::defs();
        if (!isset($defs[$key])) {
            throw new InvalidArgumentException('Laporan tidak dikenal.');
        }
        $def = $defs[$key];
        if (isset($def['rows'])) {
            $all = $def['rows']($f);
            return ['rows' => $limit === null ? array_slice($all, 0, self::MAX_EXPORT) : array_slice($all, $offset, $limit), 'total' => count($all)];
        }
        [$sql, $order, $params] = self::build($def, $f);
        $total = (int)Database::fetchValue('SELECT COUNT(*) FROM (' . $sql . ') q', $params);
        $lim = $limit === null ? self::MAX_EXPORT : $limit;
        $rows = Database::fetchAll($sql . ' ORDER BY ' . $order . ' LIMIT ' . (int)$lim . ' OFFSET ' . (int)$offset, $params);
        return ['rows' => $rows, 'total' => $total];
    }

    /** Format sel. $csv=true: angka berkoma desimal tanpa pemisah ribuan (terbaca Excel Indonesia), tanggal ISO, cegah injeksi formula. */
    public static function cell($v, string $type, bool $csv)
    {
        if ($v === null || $v === '') {
            return $csv ? '' : '-';
        }
        switch ($type) {
            case 'qty':
            case 'milli':
                $m = $type === 'milli' ? (int)$v : Qty::milli($v);
                if (!$csv) { return Qty::fmt($m); }
                $s = Qty::dec($m);
                return str_replace('.', ',', rtrim(rtrim($s, '0'), '.'));
            case 'dec2':
                return $csv ? str_replace('.', ',', (string)$v) : fmt_number($v, 2);
            case 'int':
                return $csv ? (string)(int)$v : fmt_number($v);
            case 'date':
                return $csv ? substr((string)$v, 0, 10) : fmt_date((string)$v);
            case 'datetime':
                return $csv ? substr((string)$v, 0, 19) : fmt_datetime((string)$v);
            default:
                $s = (string)$v;
                return ($csv && preg_match('/^[=+\-@\t\r]/', $s)) ? "'" . $s : $s;
        }
    }
}
