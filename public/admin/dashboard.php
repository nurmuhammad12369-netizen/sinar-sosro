<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';
require_once APP_PATH . '/core/temp_ui.php';

if ((int)Settings::get('schedule_check_on_dashboard', 1) === 1) {
    try { TempService::refreshStatuses(); } catch (Throwable $e) { log_error($e); }
}
$today = date('Y-m-d');
$kpi = ['issues' => 0, 'alarms' => 0];
$to    = valid_date(input_str('to', 10, 'get')) ?: $today;
$from  = valid_date(input_str('from', 10, 'get')) ?: date('Y-m-d', strtotime($to . ' -29 days'));
if ($from > $to) { $from = $to; }
if ((strtotime($to) - strtotime($from)) > 92 * 86400) { $from = date('Y-m-d', strtotime($to . ' -92 days')); }   // batas grafik 93 hari
$wh   = (int)($_GET['warehouse_id'] ?? 0);
$cat  = (int)($_GET['category_id'] ?? 0);
$unit = (int)($_GET['unit_id'] ?? 0);
if ($unit === 0) {   // satuan bawaan: yang paling banyak memiliki saldo (stok berbeda satuan tidak pernah dijumlahkan)
    $unit = (int)Database::fetchValue('SELECT m.unit_id FROM stock_balances b JOIN materials m ON m.id = b.material_id WHERE b.qty > 0 GROUP BY m.unit_id ORDER BY COUNT(*) DESC LIMIT 1')
         ?: (int)Database::fetchValue('SELECT id FROM units WHERE is_active = 1 ORDER BY id LIMIT 1');
}
$unitRow  = Database::fetchOne('SELECT code FROM units WHERE id = ?', [$unit]);
$unitCode = $unitRow['code'] ?? '';

// Bahan yang lolos filter kategori + satuan (grafik stok hanya untuk SATU satuan).
$mw = ['unit_id = ?'];
$mp = [$unit];
if ($cat > 0) { $mw[] = 'category_id = ?'; $mp[] = $cat; }
$matIds = array_map('intval', array_column(Database::fetchAll('SELECT id FROM materials WHERE ' . implode(' AND ', $mw), $mp), 'id'));
$in = $matIds ? implode(',', $matIds) : '0';
$whSql = $wh > 0 ? ' AND m.warehouse_id = ' . (int)$wh : '';

// ---------------- kartu ringkasan ----------------
$tom = date('Y-m-d', strtotime('+1 day'));
// Gabungkan KPI/count sederhana jadi 1 round-trip (lebih ringan di koneksi DB remote/Vercel).
$sumRow = Database::fetchOne(
    "SELECT
        (SELECT COUNT(*) FROM issues WHERE effective_date = ? AND status = 'POSTED') AS issues,
        (SELECT COUNT(*) FROM temp_alarms WHERE acknowledged_at IS NULL) AS alarms,
        (SELECT COUNT(*) FROM materials WHERE is_active = 1) AS nmat,
        (SELECT COUNT(*) FROM transfers WHERE status = 'POSTED' AND effective_date = ?) AS ntrf,
        (SELECT COUNT(*) FROM repackings WHERE status = 'POSTED' AND effective_date = ?) AS nrep,
        (SELECT COUNT(*) FROM temp_devices WHERE is_active = 1) AS ndev,
        (SELECT COUNT(*) FROM temp_readings WHERE measured_at >= ? AND measured_at < ?) AS nchk",
    [$today, $today, $today, $today, $tom]
) ?? [];
$kpi = ['issues' => (int)($sumRow['issues'] ?? 0), 'alarms' => (int)($sumRow['alarms'] ?? 0)];
$nMat  = (int)($sumRow['nmat'] ?? 0);
$byCat = Database::fetchAll("SELECT c.name AS cat, u.code AS ucode, SUM(b.qty) AS qty FROM stock_balances b JOIN materials m ON m.id = b.material_id JOIN material_categories c ON c.id = m.category_id
    JOIN units u ON u.id = m.unit_id WHERE b.quality_status = 'LAYAK' AND b.qty > 0 GROUP BY c.id, c.name, u.id, u.code ORDER BY c.id, u.code");
$byWh  = Database::fetchAll("SELECT w.code AS wcode, u.code AS ucode, SUM(b.qty) AS qty FROM stock_balances b JOIN materials m ON m.id = b.material_id JOIN warehouses w ON w.id = b.warehouse_id
    JOIN units u ON u.id = m.unit_id WHERE b.quality_status = 'LAYAK' AND b.qty > 0 GROUP BY w.id, w.code, u.id, u.code ORDER BY w.code, u.code");
$todayMoves = Database::fetchAll("SELECT CASE WHEN m.movement_type = 'RECEIPT' THEN 'IN' ELSE 'OUT' END AS dir, u.code AS ucode,
        SUM(CASE WHEN m.movement_type = 'RECEIPT' THEN m.qty_signed ELSE -m.qty_signed END) AS qty,
        COUNT(DISTINCT m.ref_id) AS n
    FROM stock_movements m JOIN units u ON u.id = m.unit_id
    WHERE m.movement_type IN ('RECEIPT','ISSUE') AND m.effective_date = ?
    GROUP BY dir, u.id, u.code", [$today]);
$todayIn = []; $todayOut = [];
foreach ($todayMoves as $r) { if (($r['dir'] ?? '') === 'IN') { $todayIn[] = $r; } else { $todayOut[] = $r; } }
$nTrf = (int)($sumRow['ntrf'] ?? 0);
$nRep = (int)($sumRow['nrep'] ?? 0);
$nDev = (int)($sumRow['ndev'] ?? 0);
$nChk = (int)($sumRow['nchk'] ?? 0);
$slot = ['SUDAH_DIPERIKSA' => 0, 'BELUM_DIPERIKSA' => 0, 'TERLAMBAT' => 0, 'TERLEWAT' => 0];
foreach (Database::fetchAll('SELECT status, COUNT(*) AS n FROM temp_schedule_status WHERE check_date = ? GROUP BY status', [$today]) as $r) { $slot[$r['status']] = (int)$r['n']; }
$worst = ['AMAN' => 0, 'WASPADA' => 0, 'BAHAYA' => 0, 'PERLU_KOREKSI' => 0];
foreach (Database::fetchAll("SELECT w, COUNT(*) AS n FROM (SELECT CASE WHEN temp_status = 'BAHAYA' OR humidity_status = 'BAHAYA' THEN 'BAHAYA' WHEN temp_status = 'WASPADA' OR humidity_status = 'WASPADA' THEN 'WASPADA'
    WHEN temp_status = 'PERLU_KOREKSI' OR humidity_status = 'PERLU_KOREKSI' THEN 'PERLU_KOREKSI' ELSE 'AMAN' END AS w FROM temp_readings WHERE measured_at >= ? AND measured_at < ?) x GROUP BY w", [$today, $tom]) as $r) { $worst[$r['w']] = (int)$r['n']; }
$low = Database::fetchAll("SELECT m.code, m.name, u.code AS ucode, m.min_stock, COALESCE(SUM(b.qty), 0) AS total FROM materials m JOIN units u ON u.id = m.unit_id
    LEFT JOIN stock_balances b ON b.material_id = m.id AND b.quality_status = 'LAYAK' WHERE m.is_active = 1 AND m.min_stock IS NOT NULL GROUP BY m.id, m.code, m.name, u.code, m.min_stock
    HAVING COALESCE(SUM(b.qty), 0) < m.min_stock ORDER BY m.code LIMIT 10");
$over = Database::fetchAll("SELECT m.code, m.name, u.code AS ucode, m.max_stock, COALESCE(SUM(b.qty), 0) AS total FROM materials m JOIN units u ON u.id = m.unit_id
    LEFT JOIN stock_balances b ON b.material_id = m.id AND b.quality_status = 'LAYAK' WHERE m.is_active = 1 AND m.max_stock IS NOT NULL GROUP BY m.id, m.code, m.name, u.code, m.max_stock
    HAVING COALESCE(SUM(b.qty), 0) > m.max_stock ORDER BY m.code LIMIT 10");
$notif  = Database::fetchAll('SELECT title, severity, created_at FROM notifications WHERE is_read = 0 ORDER BY id DESC LIMIT 6');
$recent = Database::fetchAll('SELECT created_at, actor_label, actor_type, action, description FROM audit_logs ORDER BY id DESC LIMIT 8');

// ---------------- data grafik (nilai hanya untuk tampilan visual) ----------------
$J = fn(array $c): string => (string)json_encode($c, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PRESERVE_ZERO_FRACTION);
$days = [];
for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) { $days[] = date('Y-m-d', $d); }
$dayLbl = fn(string $d): string => (int)substr($d, 8, 2) . ' ' . month_name((int)substr($d, 5, 2), true);

// 1) pergerakan stok harian = saldo akhir per hari (satu satuan); hari sebelum gerakan pertama tidak digambar
$open = Qty::milli(Database::fetchValue("SELECT COALESCE(SUM(m.qty_signed), 0) FROM stock_movements m WHERE m.material_id IN ($in) AND m.effective_date < ?$whSql", [$from]));
$firstMv = Database::fetchValue("SELECT MIN(m.effective_date) FROM stock_movements m WHERE m.material_id IN ($in) AND m.effective_date <= ?$whSql", [$to]);
$net = [];
foreach (Database::fetchAll("SELECT m.effective_date AS d, SUM(m.qty_signed) AS n FROM stock_movements m WHERE m.material_id IN ($in) AND m.effective_date >= ? AND m.effective_date <= ?$whSql GROUP BY m.effective_date", [$from, $to]) as $r) {
    $net[$r['d']] = Qty::milli($r['n']);
}
$pts = [];
$run = $open;
foreach ($days as $d) {
    $run += $net[$d] ?? 0;
    if ($firstMv !== null && $d >= $firstMv && $d <= $today) { $pts[] = [(int)strtotime($d . ' 12:00:00'), $run / 1000]; }
}
$c1 = ['unit' => $unitCode, 'series' => $pts ? [['name' => 'Saldo akhir harian', 'color' => '#d2181e', 'points' => $pts]] : []];

// 2) masuk vs keluar (penerimaan vs pengeluaran; pembalikan mengikuti jenis asalnya)
$inV = array_fill_keys($days, 0);
$outV = $inV;
foreach (Database::fetchAll("SELECT m.effective_date AS d, SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'RECEIPT' THEN m.qty_signed ELSE 0 END) AS i,
        SUM(CASE WHEN COALESCE(o.movement_type, m.movement_type) = 'ISSUE' THEN -m.qty_signed ELSE 0 END) AS x FROM stock_movements m LEFT JOIN stock_movements o ON o.id = m.reversal_of_id
        WHERE m.material_id IN ($in) AND m.effective_date >= ? AND m.effective_date <= ?$whSql GROUP BY m.effective_date", [$from, $to]) as $r) {
    $inV[$r['d']] = Qty::milli($r['i']) / 1000;
    $outV[$r['d']] = Qty::milli($r['x']) / 1000;
}
$c2 = ['type' => 'bar', 'unit' => $unitCode, 'categories' => array_map($dayLbl, $days),
       'series' => [['name' => 'Barang masuk', 'color' => '#15803d', 'values' => array_values($inV)], ['name' => 'Barang keluar', 'color' => '#d2181e', 'values' => array_values($outV)]]];

// 3) transaksi pengeluaran per shift (jumlah dokumen)
$shiftCnt = ['Shift 1' => 0, 'Shift 2' => 0, 'Shift 3' => 0, 'Luar shift' => 0];
foreach (Database::fetchAll("SELECT s.shift_no AS sn, COUNT(*) AS n FROM issues i LEFT JOIN shifts s ON s.id = i.shift_id WHERE i.status = 'POSTED' AND i.effective_date >= ? AND i.effective_date <= ? GROUP BY s.shift_no", [$from, $to]) as $r) {
    $shiftCnt[$r['sn'] === null ? 'Luar shift' : 'Shift ' . (int)$r['sn']] = (int)$r['n'];
}
$c3 = ['type' => 'bar', 'unit' => 'transaksi', 'categories' => array_keys($shiftCnt), 'series' => [['name' => 'Pengeluaran', 'color' => '#d2181e', 'values' => array_values($shiftCnt)]]];

// 4) komposisi stok per gudang, 5) bahan baku vs pendukung (stok layak saat ini, satu satuan)
$palette = ['#d2181e', '#2563eb', '#15803d', '#7c3aed', '#d97706', '#0891b2', '#be185d', '#4b5563'];
$sl4 = [];
foreach (Database::fetchAll("SELECT w.code AS k, SUM(b.qty) AS q FROM stock_balances b JOIN warehouses w ON w.id = b.warehouse_id WHERE b.material_id IN ($in) AND b.quality_status = 'LAYAK' AND b.qty > 0 GROUP BY w.id, w.code ORDER BY w.code") as $i => $r) {
    $sl4[] = ['label' => 'Gudang ' . $r['k'], 'value' => Qty::milli($r['q']) / 1000, 'color' => $palette[$i % 8]];
}
$c4 = ['type' => 'donut', 'unit' => $unitCode, 'slices' => $sl4];
$sl5 = [];
foreach (Database::fetchAll("SELECT c.name AS k, SUM(b.qty) AS q FROM stock_balances b JOIN materials m ON m.id = b.material_id JOIN material_categories c ON c.id = m.category_id
    WHERE b.material_id IN ($in) AND b.quality_status = 'LAYAK' AND b.qty > 0" . ($wh > 0 ? ' AND b.warehouse_id = ' . (int)$wh : '') . ' GROUP BY c.id, c.name ORDER BY c.id') as $i => $r) {
    $sl5[] = ['label' => $r['k'], 'value' => Qty::milli($r['q']) / 1000, 'color' => $palette[($i * 3) % 8]];
}
$c5 = ['type' => 'donut', 'unit' => $unitCode, 'slices' => $sl5];

// 6-7) suhu dan kelembapan harian: rata-rata per alat per hari (alat tidak digabung) + garis standar
$tw = ['r.measured_at >= ?', 'r.measured_at < DATE_ADD(?, INTERVAL 1 DAY)'];
$tp = [$from . ' 00:00:00', $to];
if ($wh > 0) { $tw[] = 'd.warehouse_id = ?'; $tp[] = $wh; }
$tser = [];
$hser = [];
$col = [];
$ci = 0;
$stds = [];
foreach (Database::fetchAll('SELECT r.device_code AS dc, SUBSTR(CAST(r.measured_at AS CHAR), 1, 10) AS d, AVG(r.final_temperature) AS t, AVG(r.final_humidity) AS h, s.id AS sid, s.name AS sname, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max
    FROM temp_readings r JOIN temp_devices d ON d.id = r.device_id JOIN temp_standards s ON s.id = d.standard_id WHERE ' . implode(' AND ', $tw)
    . ' GROUP BY r.device_code, SUBSTR(CAST(r.measured_at AS CHAR), 1, 10), s.id, s.name, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max ORDER BY 2', $tp) as $r) {
    if (!isset($col[$r['dc']])) { $col[$r['dc']] = $palette[$ci++ % 8]; }
    $x = (int)strtotime($r['d'] . ' 12:00:00');
    if ($r['t'] !== null) { $tser[$r['dc']][] = [$x, round((float)$r['t'], 2)]; }
    if ($r['h'] !== null) { $hser[$r['dc']][] = [$x, round((float)$r['h'], 2)]; }
    $stds[$r['sid']] = $r;
}
$mkTemp = function (array $ser, string $k, string $unit) use ($col, $stds, $J): string {
    $series = [];
    foreach ($ser as $n => $p) { $series[] = ['name' => $n, 'color' => $col[$n], 'points' => $p]; }
    $lines = [];
    if ($series) {
        foreach (array_slice($stds, 0, 3) as $s) {
            $sfx = count($stds) > 1 ? ' (' . $s['sname'] . ')' : '';
            $lines[] = ['label' => 'Waspada' . $sfx, 'value' => (float)$s[$k . '_warn'], 'color' => '#d97706'];
            $lines[] = ['label' => 'Maks' . $sfx, 'value' => (float)$s[$k . '_max'], 'color' => '#b91c1c'];
        }
    }
    return $J(['unit' => $unit, 'series' => $series, 'lines' => $lines]);
};
$j6 = $mkTemp($tser, 'temp', '°C');
$j7 = $mkTemp($hser, 'hum', '% RH');

// 8) jumlah pemeriksaan berdasarkan jadwal (status slot), 9) alarm per hari
$stColor = ['SUDAH_DIPERIKSA' => '#15803d', 'BELUM_DIPERIKSA' => '#9ca3af', 'TERLAMBAT' => '#d97706', 'TERLEWAT' => '#b91c1c'];
$stLabel = ['SUDAH_DIPERIKSA' => 'Sudah diperiksa', 'BELUM_DIPERIKSA' => 'Belum diperiksa', 'TERLAMBAT' => 'Terlambat', 'TERLEWAT' => 'Terlewat'];
$sch = [];
$schNames = [];
foreach (Database::fetchAll('SELECT s.id, s.name, s.schedule_time, st.status, COUNT(*) AS n FROM temp_schedule_status st JOIN temp_schedules s ON s.id = st.schedule_id WHERE st.check_date >= ? AND st.check_date <= ?
    GROUP BY s.id, s.name, s.schedule_time, st.status ORDER BY s.schedule_time', [$from, $to]) as $r) {
    $schNames[$r['id']] = $r['name'];
    $sch[$r['status']][$r['id']] = (int)$r['n'];
}
$c8 = ['type' => 'bar', 'stacked' => true, 'unit' => 'pemeriksaan', 'categories' => array_values($schNames),
       'series' => array_map(fn($st) => ['name' => $stLabel[$st], 'color' => $stColor[$st], 'values' => array_map(fn($id) => $sch[$st][$id] ?? 0, array_keys($schNames))], array_keys($stLabel))];
$alW = array_fill_keys($days, 0);
$alB = $alW;
foreach (Database::fetchAll('SELECT SUBSTR(CAST(occurred_at AS CHAR), 1, 10) AS d, level, COUNT(*) AS n FROM temp_alarms WHERE occurred_at >= ? AND occurred_at < DATE_ADD(?, INTERVAL 1 DAY)
    GROUP BY SUBSTR(CAST(occurred_at AS CHAR), 1, 10), level', [$from . ' 00:00:00', $to]) as $r) {
    if ($r['level'] === 'BAHAYA') { $alB[$r['d']] = (int)$r['n']; } else { $alW[$r['d']] = (int)$r['n']; }
}
$c9 = ['type' => 'bar', 'stacked' => true, 'unit' => 'alarm', 'categories' => array_map($dayLbl, $days),
       'series' => [['name' => 'WASPADA', 'color' => '#d97706', 'values' => array_values($alW)], ['name' => 'BAHAYA', 'color' => '#b91c1c', 'values' => array_values($alB)]]];

$qtyList = function (array $rows): string {
    if (!$rows) { return '<span class="muted">-</span>'; }
    return implode('<br>', array_map(fn($r) => e(Qty::fmt(Qty::milli($r['qty']))) . ' ' . e($r['ucode']), $rows));
};

// 10) status wadah (pallet/nicktanner): utuh / sebagian terpakai / kosong, dihitung dari unit wadah nyata
$st10 = ['Utuh' => 0, 'Sebagian terpakai' => 0, 'Kosong' => 0];
foreach (Database::fetchAll("SELECT CASE WHEN su.status = 'EMPTY' OR su.qty_remaining <= 0 THEN 'Kosong' WHEN su.qty_remaining >= su.qty_initial THEN 'Utuh' ELSE 'Sebagian terpakai' END AS k, COUNT(*) AS n
        FROM stock_units su JOIN stock_balances b ON b.id = su.balance_id WHERE su.status IN ('ACTIVE','EMPTY')" . ($wh > 0 ? ' AND b.warehouse_id = ' . (int)$wh : '') . " GROUP BY k") as $r) {
    $st10[$r['k']] = (int)$r['n'];
}
$c10 = ['type' => 'donut', 'unit' => 'wadah', 'slices' => [['label' => 'Utuh', 'value' => $st10['Utuh'], 'color' => '#15803d'], ['label' => 'Sebagian terpakai', 'value' => $st10['Sebagian terpakai'], 'color' => '#d97706'], ['label' => 'Kosong', 'value' => $st10['Kosong'], 'color' => '#9ca3af']]];

// 11) stok layak terbesar per bahan (satu satuan terpilih; satuan berbeda tidak dijumlahkan)
$k11 = []; $v11 = [];
foreach (Database::fetchAll("SELECT m.code AS k, SUM(b.qty) AS q FROM stock_balances b JOIN materials m ON m.id = b.material_id WHERE b.material_id IN ($in) AND b.quality_status = 'LAYAK' AND b.qty > 0" . ($wh > 0 ? ' AND b.warehouse_id = ' . (int)$wh : '') . " GROUP BY m.id, m.code ORDER BY SUM(b.qty) DESC LIMIT 8") as $r) {
    $k11[] = $r['k']; $v11[] = Qty::milli($r['q']) / 1000;
}
$c11 = ['type' => 'bar', 'unit' => $unitCode, 'categories' => $k11, 'series' => [['name' => 'Stok layak', 'color' => '#d2181e', 'values' => $v11]]];

// 12) pergerakan transaksi 7 hari terakhir (jumlah dokumen) agar admin melihat aktivitas gudang
$d7 = []; for ($i = 6; $i >= 0; $i--) { $d7[] = date('Y-m-d', strtotime($today . " -$i days")); }
$cnt = fn(string $sql) => array_column(Database::fetchAll($sql, [$d7[0], $today]), 'n', 'd');
$rcp = $cnt('SELECT effective_date AS d, COUNT(*) AS n FROM receipts WHERE status = \'POSTED\' AND effective_date >= ? AND effective_date <= ? GROUP BY effective_date');
$iss = $cnt('SELECT effective_date AS d, COUNT(*) AS n FROM issues WHERE status = \'POSTED\' AND effective_date >= ? AND effective_date <= ? GROUP BY effective_date');
$trf = $cnt('SELECT effective_date AS d, COUNT(*) AS n FROM transfers WHERE status = \'POSTED\' AND effective_date >= ? AND effective_date <= ? GROUP BY effective_date');
$c12 = ['type' => 'bar', 'unit' => 'transaksi', 'categories' => array_map($dayLbl, $d7), 'series' => [
    ['name' => 'Penerimaan', 'color' => '#15803d', 'values' => array_map(fn($d) => (int)($rcp[$d] ?? 0), $d7)],
    ['name' => 'Pengeluaran', 'color' => '#d2181e', 'values' => array_map(fn($d) => (int)($iss[$d] ?? 0), $d7)],
    ['name' => 'Transfer', 'color' => '#2563eb', 'values' => array_map(fn($d) => (int)($trf[$d] ?? 0), $d7)]]];

// ---------------- data tampilan dashboard (kartu, donat, gauge, aktivitas) ----------------
$range = in_array((int)($_GET['range'] ?? 7), [7, 14, 30], true) ? (int)($_GET['range'] ?? 7) : 7;
$yesterday = date('Y-m-d', strtotime('-1 day'));


/** Angka ringkas Indonesia: 12.580.000 -> "12,58 jt", 18.100 -> "18,1 rb". */
$trimDec = function (float $x, int $d): string {
    $s = number_format($x, $d, ',', '.');
    return strpos($s, ',') !== false ? rtrim(rtrim($s, '0'), ',') : $s;
};
$compact = function (float $v) use ($trimDec): string {
    $a = abs($v);
    if ($a >= 1e6) { return $trimDec($v / 1e6, 2) . ' jt'; }
    if ($a >= 1e3) { return $trimDec($v / 1e3, 1) . ' rb'; }
    return $trimDec($v, 0);
};
$pct = function (float $part, float $base): ?float { return $base > 0 ? round($part / $base * 100, 1) : null; };

// ---------- kartu ringkasan ----------
$total = Qty::milli(Database::fetchValue("SELECT COALESCE(SUM(b.qty), 0) FROM stock_balances b JOIN materials m ON m.id = b.material_id WHERE m.unit_id = ? AND b.quality_status = 'LAYAK' AND b.qty > 0", [$unit])) / 1000;
$netToday = Qty::milli(Database::fetchValue("SELECT COALESCE(SUM(m.qty_signed), 0) FROM stock_movements m JOIN materials mt ON mt.id = m.material_id WHERE mt.unit_id = ? AND m.quality_status = 'LAYAK' AND m.effective_date = ?", [$unit, $today])) / 1000;
$dStock = $pct($netToday, $total - $netToday);

$nPallet = (int)Database::fetchValue("SELECT COUNT(*) FROM stock_units WHERE status = 'ACTIVE' AND qty_remaining > 0");
$newPallet = (int)Database::fetchValue("SELECT COUNT(*) FROM stock_units WHERE status = 'ACTIVE' AND qty_remaining > 0 AND DATE(created_at) = ?", [$today]);
$dPallet = $pct((float)$newPallet, (float)($nPallet - $newPallet));

$trx = function (string $d): int {
    return (int)Database::fetchValue("SELECT (SELECT COUNT(*) FROM receipts WHERE status = 'POSTED' AND effective_date = ?) + (SELECT COUNT(*) FROM issues WHERE status = 'POSTED' AND effective_date = ?)
        + (SELECT COUNT(*) FROM transfers WHERE status = 'POSTED' AND effective_date = ?) + (SELECT COUNT(*) FROM repackings WHERE status = 'POSTED' AND effective_date = ?)", [$d, $d, $d, $d]);
};
$nTrx = $trx($today);
$nYes = $trx($yesterday);
$dTrx = $pct((float)($nTrx - $nYes), (float)$nYes);

// ---------- suhu & kelembapan: bacaan terakhir tiap alat aktif dalam 24 jam ----------
$lat = Database::fetchAll("SELECT r.final_temperature AS t, r.final_humidity AS h, r.temp_status, r.humidity_status, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max
    FROM temp_readings r JOIN (SELECT device_id, MAX(measured_at) AS mx FROM temp_readings WHERE measured_at >= DATE_SUB(NOW(), INTERVAL 1 DAY) GROUP BY device_id) l ON l.device_id = r.device_id AND r.measured_at = l.mx
    JOIN temp_devices d ON d.id = r.device_id JOIN temp_standards s ON s.id = d.standard_id WHERE d.is_active = 1");
$tv = array_filter(array_column($lat, 't'), fn($x) => $x !== null);
$hv = array_filter(array_column($lat, 'h'), fn($x) => $x !== null);
$tAvg = $tv ? array_sum($tv) / count($tv) : null;
$hAvg = $hv ? array_sum($hv) / count($hv) : null;
$rank = ['AMAN' => 0, 'PERLU_KOREKSI' => 1, 'WASPADA' => 2, 'BAHAYA' => 3];
$worstOf = function (string $k) use ($lat, $rank): ?string {
    $w = null;
    foreach ($lat as $r) { if ($r[$k] !== null && ($w === null || $rank[$r[$k]] > $rank[$w])) { $w = $r[$k]; } }
    return $w;
};
$tSt = $worstOf('temp_status');
$hSt = $worstOf('humidity_status');
$overall = ($rank[$tSt ?? 'AMAN'] ?? 0) >= ($rank[$hSt ?? 'AMAN'] ?? 0) ? $tSt : $hSt;
$overall = $overall ?? ($tSt ?? $hSt);
$std = $lat[0] ?? null;
$tsLabel = ['AMAN' => 'Normal', 'WASPADA' => 'Waspada', 'BAHAYA' => 'Bahaya', 'PERLU_KOREKSI' => 'Perlu koreksi'];
$tsCls = ['AMAN' => 'ok', 'WASPADA' => 'warn', 'BAHAYA' => 'bad', 'PERLU_KOREKSI' => 'gray'];

// ---------- persediaan: komposisi per bahan + grafik saldo harian ----------
$mat = Database::fetchAll("SELECT m.id, m.code, m.name, SUM(b.qty) AS q FROM stock_balances b JOIN materials m ON m.id = b.material_id
    WHERE m.unit_id = ? AND b.quality_status = 'LAYAK' AND b.qty > 0 GROUP BY m.id, m.code, m.name ORDER BY q DESC", [$unit]);
$sumAll = 0.0;
foreach ($mat as $r) { $sumAll += Qty::milli($r['q']) / 1000; }
$slices = []; $rest = $sumAll;
foreach (array_slice($mat, 0, 3) as $r) { $v = Qty::milli($r['q']) / 1000; $slices[] = ['label' => $r['name'], 'value' => $v]; $rest -= $v; }
if (count($mat) > 3 && $rest > 0) { $slices[] = ['label' => 'Lainnya', 'value' => $rest]; }
$sliceCol = ['#e30613', '#ff4d58', '#a50f14', '#f7a7ad'];

$rDays = [];
for ($i = $range - 1; $i >= 0; $i--) { $rDays[] = date('Y-m-d', strtotime("$today -$i days")); }
$rOpen = Qty::milli(Database::fetchValue("SELECT COALESCE(SUM(m.qty_signed), 0) FROM stock_movements m JOIN materials mt ON mt.id = m.material_id WHERE mt.unit_id = ? AND m.quality_status = 'LAYAK' AND m.effective_date < ?", [$unit, $rDays[0]])) / 1000;
$rFirst = Database::fetchValue("SELECT MIN(m.effective_date) FROM stock_movements m JOIN materials mt ON mt.id = m.material_id WHERE mt.unit_id = ? AND m.quality_status = 'LAYAK'", [$unit]);
$rNet = array_column(Database::fetchAll("SELECT m.effective_date AS d, SUM(m.qty_signed) AS n FROM stock_movements m JOIN materials mt ON mt.id = m.material_id
    WHERE mt.unit_id = ? AND m.quality_status = 'LAYAK' AND m.effective_date >= ? AND m.effective_date <= ? GROUP BY m.effective_date", [$unit, $rDays[0], $today]), 'n', 'd');
$rSeries = []; $rRun = $rOpen;
foreach ($rDays as $d) {
    $rRun += Qty::milli($rNet[$d] ?? 0) / 1000;
    $rSeries[] = [$d, ($rFirst !== null && $d >= $rFirst) ? $rRun : null];
}

// ---------- aktivitas terbaru ----------
$acts = [];
foreach (Database::fetchAll("SELECT r.posted_at AS at, m.name, r.qty_total AS q, u.code AS u FROM receipts r JOIN materials m ON m.id = r.material_id JOIN units u ON u.id = r.unit_id WHERE r.status = 'POSTED' ORDER BY r.id DESC LIMIT 4") as $r) {
    $acts[] = ['at' => $r['at'], 'ico' => 'truck', 'title' => 'Penerimaan Barang', 'sub' => $r['name'] . ' – ' . Qty::fmt(Qty::milli($r['q'])) . ' ' . $r['u'], 'href' => 'admin/inventory/penerimaan.php'];
}
foreach (Database::fetchAll("SELECT t.posted_at AS at, m.name, t.qty_total AS q, u.code AS u, t.transfer_type AS tt, w.code AS wc FROM transfers t JOIN materials m ON m.id = t.material_id JOIN units u ON u.id = t.unit_id JOIN warehouses w ON w.id = t.to_warehouse_id WHERE t.status = 'POSTED' ORDER BY t.id DESC LIMIT 4") as $r) {
    $acts[] = ['at' => $r['at'], 'ico' => 'transfer', 'title' => $r['tt'] === 'RETURN_PRODUCTION' ? 'Sisa Produksi' : 'Transfer Stok', 'sub' => $r['name'] . ' – ' . Qty::fmt(Qty::milli($r['q'])) . ' ' . $r['u'] . ' ke ' . $r['wc'], 'href' => 'admin/inventory/transfer.php'];
}
foreach (Database::fetchAll("SELECT i.occurred_at AS at, m.name, i.qty_total AS q, u.code AS u FROM issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id WHERE i.status = 'POSTED' ORDER BY i.id DESC LIMIT 4") as $r) {
    $acts[] = ['at' => $r['at'], 'ico' => 'box', 'title' => 'Pengeluaran Barang', 'sub' => $r['name'] . ' – ' . Qty::fmt(Qty::milli($r['q'])) . ' ' . $r['u'], 'href' => 'admin/inventory/pengeluaran.php'];
}
foreach (Database::fetchAll("SELECT r.posted_at AS at, m.name, r.qty_before AS q, u.code AS u FROM repackings r JOIN materials m ON m.id = r.material_id JOIN units u ON u.id = r.unit_id WHERE r.status = 'POSTED' ORDER BY r.id DESC LIMIT 4") as $r) {
    $acts[] = ['at' => $r['at'], 'ico' => 'repack', 'title' => 'Repacking', 'sub' => $r['name'] . ' – ' . Qty::fmt(Qty::milli($r['q'])) . ' ' . $r['u'], 'href' => 'admin/inventory/repacking.php'];
}
foreach (Database::fetchAll("SELECT r.measured_at AS at, r.device_code AS dc, r.final_temperature AS t FROM temp_readings r WHERE r.final_temperature IS NOT NULL ORDER BY r.id DESC LIMIT 4") as $r) {
    $acts[] = ['at' => $r['at'], 'ico' => 'thermo', 'title' => 'Update Suhu', 'sub' => 'Suhu ' . $r['dc'] . ': ' . $trimDec((float)$r['t'], 1) . ' °C', 'href' => 'admin/temperature/harian.php'];
}
usort($acts, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
$acts = array_slice($acts, 0, 4);

// ---------- stok terbanyak & QR terbaru ----------
$top = array_slice($mat, 0, 3);
$unitLast = Database::fetchOne("SELECT su.id, su.qr_code, su.label, su.qty_remaining, m.code AS mcode, m.name AS mname, u.code AS ucode, ct.name AS cname
    FROM stock_units su JOIN materials m ON m.id = su.material_id JOIN units u ON u.id = m.unit_id LEFT JOIN container_types ct ON ct.id = m.container_type_id
    WHERE su.status = 'ACTIVE' AND su.qty_remaining > 0 ORDER BY su.id DESC LIMIT 1");
$nMat = (int)Database::fetchValue('SELECT COUNT(*) FROM materials WHERE is_active = 1');

// ---------- gambar SVG sisi server (tanpa pustaka; aman terhadap CSP) ----------
$niceMax = function (float $v): float {
    if ($v <= 0) { return 1; }
    $p = 10 ** floor(log10($v)); $f = $v / $p;
    return ($f <= 1 ? 1 : ($f <= 2 ? 2 : ($f <= 2.5 ? 2.5 : ($f <= 5 ? 5 : 10)))) * $p;
};
$lineChart = function (array $rSeries) use ($niceMax, $compact): string {
    $vals = array_filter(array_column($rSeries, 1), fn($v) => $v !== null);
    if (!$vals) { return '<div class="dash-empty">Belum ada pergerakan stok pada periode ini.</div>'; }
    $W = 560; $H = 236; $L = 52; $R = 14; $T = 14; $B = 34;
    $rawMax = max(0.0001, (float)max($vals) * 1.03);
    $step = $niceMax($rawMax / 4) ; $step = ($step > 0 && $rawMax / $step > 5) ? $step * 2 : $step;   // langkah sumbu bulat (1/2/2,5/5 x 10^n)
    $max = ceil($rawMax / $step) * $step; $ticks = (int)round($max / $step); $n = count($rSeries);
    $x = fn(int $i): float => $L + ($n > 1 ? $i * ($W - $L - $R) / ($n - 1) : ($W - $L - $R) / 2);
    $y = fn(float $v): float => $T + ($H - $T - $B) * (1 - $v / $max);
    $g = '';
    for ($k = 0; $k <= $ticks; $k++) {
        $v = $step * $k; $yy = $y($v);
        $g .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . round($yy, 1) . '" y2="' . round($yy, 1) . '" class="gl"/><text x="' . ($L - 8) . '" y="' . round($yy + 4, 1) . '" class="ax" text-anchor="end">' . e($compact($v)) . '</text>';
    }
    $pts = []; $dots = '';
    foreach ($rSeries as $i => [$d, $v]) {
        if ($v === null) { continue; }
        $pts[] = [round($x($i), 1), round($y((float)$v), 1)];
        $dots .= '<circle cx="' . round($x($i), 1) . '" cy="' . round($y((float)$v), 1) . '" r="4" class="dt"/>';
    }
    $xs = max(1, (int)ceil($n / 8)); $xl = '';
    foreach ($rSeries as $i => [$d, $v]) {
        if ($i % $xs === 0 || $i === $n - 1) { $xl .= '<text x="' . round($x($i), 1) . '" y="' . ($H - 10) . '" class="ax" text-anchor="middle">' . e(substr($d, 8, 2) . '/' . substr($d, 5, 2)) . '</text>'; }
    }
    $line = implode(' ', array_map(fn($p) => $p[0] . ',' . $p[1], $pts));
    $area = count($pts) > 1 ? 'M' . $pts[0][0] . ',' . ($H - $B) . ' L' . implode(' L', array_map(fn($p) => $p[0] . ',' . $p[1], $pts)) . ' L' . end($pts)[0] . ',' . ($H - $B) . ' Z' : '';
    return '<svg class="dash-line" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Grafik saldo stok harian"><defs><linearGradient id="gArea" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#e30613" stop-opacity=".32"/><stop offset="1" stop-color="#e30613" stop-opacity=".02"/></linearGradient></defs>'
        . $g . ($area ? '<path d="' . $area . '" fill="url(#gArea)"/>' : '') . (count($pts) > 1 ? '<polyline points="' . $line . '" class="ln"/>' : '') . $dots . $xl . '</svg>';
};
$donut = function (array $slices, array $col, string $center, string $unit): string {
    $tot = array_sum(array_column($slices, 'value'));
    if ($tot <= 0) { return '<div class="dash-empty">Belum ada stok.</div>'; }
    $r = 62; $c = 2 * M_PI * $r; $off = 0.0; $arcs = '';
    foreach ($slices as $i => $s) {
        $len = $s['value'] / $tot * $c;
        $arcs .= '<circle cx="90" cy="90" r="' . $r . '" fill="none" stroke="' . $col[$i % 4] . '" stroke-width="28" stroke-dasharray="' . round($len, 2) . ' ' . round($c - $len, 2) . '" stroke-dashoffset="' . round(-$off, 2) . '" transform="rotate(-90 90 90)"/>';
        $off += $len;
    }
    return '<div class="dash-donut"><svg viewBox="0 0 180 180" role="img" aria-label="Komposisi stok per bahan">' . $arcs . '</svg><div class="dc"><strong>' . e($center) . '</strong><span>' . e($unit) . '</span></div></div>';
};
$gauge = function (?float $val, float $scaleMax, ?string $st, string $icon, string $text, string $range) use ($tsCls, $tsLabel): string {
    $p = ($val === null || $scaleMax <= 0) ? 0 : max(0, min(1, $val / $scaleMax));
    $cx = 100; $cy = 100; $r = 78;
    $pt = function (float $a) use ($cx, $cy, $r): string { return round($cx + $r * cos($a), 2) . ' ' . round($cy - $r * sin($a), 2); };
    $bg = 'M ' . $pt(M_PI) . ' A ' . $r . ' ' . $r . ' 0 0 1 ' . $pt(0.0);
    $fg = $p > 0 ? 'M ' . $pt(M_PI) . ' A ' . $r . ' ' . $r . ' 0 0 1 ' . $pt(M_PI * (1 - $p)) : '';
    $cls = $tsCls[$st ?? ''] ?? 'gray';
    return '<div class="dash-gauge"><div class="gw"><svg viewBox="0 0 200 108"><path d="' . $bg . '" class="gbg"/>' . ($fg ? '<path d="' . $fg . '" class="gfg ' . $cls . '"/>' : '') . '</svg>'
        . '<div class="gc">' . $icon . '<strong>' . $text . '</strong></div></div><div class="gs ' . $cls . '">' . e($st !== null ? ($tsLabel[$st] ?? $st) : 'Belum ada data') . '</div><div class="gr">' . e($range) . '</div></div>';
};
$I = [
    'home' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 3 2 12h3v8h5v-5h4v5h5v-8h3z"/></svg>',
    'box' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2 3 6.5v11L12 22l9-4.5v-11zm0 2.2 5.8 2.9L12 10 6.2 7.1zM5 8.7l6 3v7.6l-6-3zm8 10.6v-7.6l6-3v7.6z"/></svg>',
    'pallet' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 3 3 7l9 4 9-4zM3 9.5 12 13.5l9-4V12l-9 4-9-4zM3 14.5l9 4 9-4V17l-9 4-9-4z"/></svg>',
    'thermo' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M14 14.8V5a2 2 0 0 0-4 0v9.8a4 4 0 1 0 4 0zM12 4a1 1 0 0 1 1 1v5h-2V5a1 1 0 0 1 1-1z"/></svg>',
    'check' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-1.3 14.3-3.6-3.6 1.4-1.4 2.2 2.2 5-5 1.4 1.4z"/></svg>',
    'drop' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2.5s6.5 6.6 6.5 11.2a6.5 6.5 0 0 1-13 0C5.5 9.1 12 2.5 12 2.5z"/></svg>',
    'down' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 3v11.2l4.6-4.6L18 11l-6 6-6-6 1.4-1.4 4.6 4.6V3zM5 19h14v2H5z"/></svg>',
    'arrow' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="m13 5 7 7-7 7-1.4-1.4 4.6-4.6H4v-2h12.2l-4.6-4.6z"/></svg>',
    'truck' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M1 5h13v11H1zm14 3h4l4 4v4h-2a2.5 2.5 0 0 1-5 0H9a2.5 2.5 0 0 1-5 0H3v-1h12zM6.5 17a1.2 1.2 0 1 0 0 2.4 1.2 1.2 0 0 0 0-2.4zm11 0a1.2 1.2 0 1 0 0 2.4 1.2 1.2 0 0 0 0-2.4z"/></svg>',
    'alarm' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 22a2.4 2.4 0 0 0 2.4-2.4H9.6A2.4 2.4 0 0 0 12 22zm7-6.2V11a7 7 0 0 0-5.5-6.8V3.5a1.5 1.5 0 0 0-3 0v.7A7 7 0 0 0 5 11v4.8l-2 2V19h18v-1.2z"/></svg>',
    'clock' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm4.2 13.4-5.2-3.1V6.5h1.6v4.9l4.4 2.6z"/></svg>',
    'transfer' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M4 11h12.2l-4.6-4.6L13 5l7 7-7 7-1.4-1.4 4.6-4.6H4z"/></svg>',
    'repack' => '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 4a8 8 0 0 1 7.5 5.2L21 8v5h-5l1.9-1.9A6 6 0 0 0 6.1 11H4.1A8 8 0 0 1 12 4zm0 16a8 8 0 0 1-7.5-5.2L3 16v-5h5l-1.9 1.9A6 6 0 0 0 17.9 13h2A8 8 0 0 1 12 20z"/></svg>',
];
$chip = function (?float $d) use ($trimDec): string {
    if ($d === null) { return '<span class="chip neutral">–</span>'; }
    $cls = $d > 0 ? 'up' : ($d < 0 ? 'down' : 'neutral'); $arrow = $d > 0 ? '↑' : ($d < 0 ? '↓' : '•');
    return '<span class="chip ' . $cls . '">' . $arrow . ' ' . ($d > 0 ? '+' : '') . $trimDec($d, 1) . '%</span>';
};
$tempRange = $std ? 'Waspada ≥ ' . fmt_qty($std['temp_warn']) . ' · Maks ' . fmt_qty($std['temp_max']) . ' °C' : 'Atur standar di Master Data';
$humRange = $std ? 'Waspada ≥ ' . fmt_qty($std['hum_warn']) . ' · Maks ' . fmt_qty($std['hum_max']) . ' %' : 'Atur standar di Master Data';
$fmt1 = fn(?float $v): string => $v === null ? '-' : $trimDec($v, 1);


render_page('Dashboard', 'dashboard', function () use ($kpi, $nMat, $byCat, $byWh, $todayIn, $todayOut, $nTrf, $nRep, $nDev, $nChk, $slot, $worst, $low, $over, $notif, $recent, $from, $to, $wh, $cat, $unit, $unitCode, $J, $c1, $c2, $c3, $c4, $c5, $j6, $j7, $c8, $c9, $c10, $c11, $c12, $qtyList, $I, $chip, $compact, $total, $dStock, $nPallet, $dPallet, $tAvg, $hAvg, $tSt, $hSt, $overall, $tsLabel, $tsCls, $nTrx, $dTrx, $slices, $sliceCol, $sumAll, $rSeries, $range, $lineChart, $donut, $gauge, $std, $tempRange, $humRange, $fmt1, $acts, $top, $unitLast, $today, $trimDec) {
    $units = array_column(Database::fetchAll('SELECT id, code FROM units WHERE is_active = 1 ORDER BY code'), 'code', 'id');
    $tiles = [
        ['Pemakaian produksi hari ini', e(fmt_number($kpi['issues'])) . ' transaksi', '', 'admin/reports/index.php?r=pemakaian&from=' . date('Y-m-d') . '&to=' . date('Y-m-d'), 'box'],
        ['Alarm suhu belum diakui', e(fmt_number($kpi['alarms'])), $kpi['alarms'] ? 'bad' : 'ok', 'admin/temperature/alarm.php', 'alarm'],
        ['Jenis bahan aktif', e(fmt_number($nMat)), '', 'admin/master-data/bahan.php', 'pallet'],
        ['Penerimaan hari ini', e((string)array_sum(array_column($todayIn, 'n'))) . ' transaksi<small>' . $qtyList($todayIn) . '</small>', 'ok', 'admin/inventory/penerimaan.php', 'truck'],
        ['Pengeluaran ke produksi hari ini', e((string)array_sum(array_column($todayOut, 'n'))) . ' transaksi<small>' . $qtyList($todayOut) . '</small>', 'bad', 'admin/inventory/pengeluaran.php', 'box'],
        ['Transfer hari ini', e(fmt_number($nTrf)), 'warn', 'admin/inventory/transfer.php', 'transfer'],
        ['Repacking hari ini', e(fmt_number($nRep)), 'warn', 'admin/inventory/repacking.php', 'repack'],
        ['Alat suhu aktif', e(fmt_number($nDev)), '', 'admin/master-data/alat-suhu.php', 'thermo'],
        ['Pemeriksaan suhu hari ini', e(fmt_number($nChk)), '', 'admin/temperature/harian.php', 'check'],
        ['Jadwal belum dipenuhi', e(fmt_number($slot['BELUM_DIPERIKSA'] + $slot['TERLAMBAT'])), 'warn', 'admin/temperature/dashboard.php', 'clock'],
        ['Jadwal terlewat', e(fmt_number($slot['TERLEWAT'])), 'bad', 'admin/temperature/dashboard.php', 'clock'],
        ['Suhu/RH AMAN hari ini', e(fmt_number($worst['AMAN'])), 'ok', 'admin/temperature/harian.php', 'thermo'],
        ['Suhu/RH WASPADA', e(fmt_number($worst['WASPADA'])), 'warn', 'admin/temperature/alarm.php', 'alarm'],
        ['Suhu/RH BAHAYA', e(fmt_number($worst['BAHAYA'])), 'bad', 'admin/temperature/alarm.php', 'alarm'],
    ];
    ?>
     <div class="dash-head">
        <span class="dash-head-ico"><?= $I['home'] ?></span>
        <div><h2>Halo Admistrator!</h2><p>Selamat datang di Sistem Monitoring Gudang PT Sinar Sosro Gunung Slamat KPB Pandaan</p></div>
    </div>
    <div class="dash-banner"><img src="<?= e(asset('img/banner-dashboard.jpg')) ?>" alt="PT Sinar Sosro Gunung Slamat — Bersama Membangun Kualitas Terbaik"></div>
   
    <?php if ($nMat === 0): ?><div class="alert alert-info">Belum ada bahan terdaftar, sehingga belum ada data stok, transaksi, atau grafik. Mulai dari Master Data, lalu Saldo Awal.</div><?php endif; ?>

    <div class="dash-kpis">
        <div class="kpi"><span class="kpi-ico"><?= $I['box'] ?></span><div class="kpi-body"><small>Total Stok Aktif</small><strong><?= e($trimDec($total, 3)) ?></strong><em><?= e($unitCode ?: 'Unit') ?></em></div><?= $chip($dStock) ?></div>
        <div class="kpi"><span class="kpi-ico"><?= $I['pallet'] ?></span><div class="kpi-body"><small>Total Pallet</small><strong><?= e(fmt_number($nPallet)) ?></strong><em>Pallet / Nicktanner</em></div><?= $chip($dPallet) ?></div>
        <div class="kpi"><span class="kpi-ico"><?= $I['thermo'] ?></span><div class="kpi-body"><small>Suhu Rata-rata</small><strong><?= e($tAvg === null ? '-' : $fmt1($tAvg) . ' °C') ?></strong><em><?= $tAvg === null ? 'Belum ada bacaan 24 jam' : 'Alat aktif' ?></em></div>
            <?php if ($tSt !== null): ?><span class="chip <?= e($tsCls[$tSt]) ?>"><?= $tSt === 'AMAN' ? '✔ ' : '' ?><?= e($tsLabel[$tSt]) ?></span><?php endif; ?></div>
        <div class="kpi"><span class="kpi-ico"><?= $I['check'] ?></span><div class="kpi-body"><small>Transaksi Hari Ini</small><strong><?= e(fmt_number($nTrx)) ?></strong><em>Transaksi</em></div><?= $chip($dTrx) ?></div>
    </div>

    <div class="dash-row two">
        <section class="panel"><header class="panel-h"><h3>Ringkasan Persediaan</h3>
            <form method="get" class="panel-sel"><?php foreach (['from' => $from, 'to' => $to, 'warehouse_id' => $wh, 'category_id' => $cat, 'unit_id' => $unit] as $hk => $hv): ?><input type="hidden" name="<?= e($hk) ?>" value="<?= e((string)$hv) ?>"><?php endforeach; ?>
                <select name="range" data-autosubmit aria-label="Rentang grafik"><?php foreach ([7 => '7 Hari Terakhir', 14 => '14 Hari Terakhir', 30 => '30 Hari Terakhir'] as $k => $t): ?><option value="<?= $k ?>"<?= $range === $k ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></form></header>
            <div class="panel-b stock-sum">
                <div class="ss-left">
                    <?= $donut($slices, $sliceCol, $compact($sumAll), strtoupper($unitCode ?: 'Unit')) ?>
                    <ul class="legend"><?php foreach ($slices as $i => $s): ?><li><i style="background:<?= e($sliceCol[$i % 4]) ?>"></i><span><?= e($s['label']) ?></span><b><?= e(number_format($sumAll > 0 ? $s['value'] / $sumAll * 100 : 0, 1, ',', '.')) ?>%</b></li><?php endforeach; ?></ul>
                </div>
                <div class="ss-right"><?= $lineChart($rSeries) ?></div>
            </div></section>
        <section class="panel"><header class="panel-h"><h3>Monitoring Suhu &amp; Kelembapan</h3>
            <?php if ($overall !== null): ?><span class="pill <?= e($tsCls[$overall]) ?>"><?= $overall === 'AMAN' ? '✔ ' : '' ?><?= e($tsLabel[$overall]) ?></span><?php endif; ?></header>
            <div class="panel-b gauges">
                <?= $gauge($tAvg, $std ? max(10.0, (float)$std['temp_max'] * 1.4) : 50.0, $tSt, $I['thermo'], $tAvg === null ? '-' : e($fmt1($tAvg)) . ' °C', $tempRange) ?>
                <?= $gauge($hAvg, 100.0, $hSt, $I['drop'], $hAvg === null ? '-' : e($fmt1($hAvg)) . '<sup>%</sup>', $humRange) ?>
            </div></section>
    </div>

    <div class="dash-row three">
        <section class="panel"><header class="panel-h"><h3>Aktivitas Terbaru</h3><a class="panel-btn" href="<?= e(url('admin/inventory/riwayat.php')) ?>">Lihat Semua <?= $I['arrow'] ?></a></header>
            <div class="panel-b list">
                <?php if (!$acts): ?><div class="dash-empty">Belum ada aktivitas.</div><?php endif; ?>
                <?php foreach ($acts as $a): $same = substr((string)$a['at'], 0, 10) === $today; ?>
                    <a class="act" href="<?= e(url($a['href'])) ?>"><span class="act-ico <?= e($a['ico']) ?>"><?= $I[$a['ico']] ?></span>
                        <span class="act-t"><strong><?= e($a['title']) ?></strong><small><?= e($a['sub']) ?></small></span>
                        <span class="act-time"><?= e($same ? substr((string)$a['at'], 11, 5) : fmt_date(substr((string)$a['at'], 0, 10), true) . ' ' . substr((string)$a['at'], 11, 5)) ?><i></i></span></a>
                <?php endforeach; ?></div></section>
        <section class="panel"><header class="panel-h"><h3>Stok Terbanyak</h3><a class="panel-btn" href="<?= e(url('admin/inventory/master-stok.php')) ?>">Lihat Detail <?= $I['arrow'] ?></a></header>
            <div class="panel-b list">
                <?php if (!$top): ?><div class="dash-empty">Belum ada stok.</div><?php endif; ?>
                <?php foreach ($top as $i => $r): ?>
                    <div class="top-row"><b><?= $i + 1 ?>.</b><?= material_icon((string)$r['name'], '', 'mi-lg') ?><span class="top-n"><?= e($r['name']) ?></span><strong><?= e(Qty::fmt(Qty::milli($r['q']))) ?> <?= e($unitCode) ?></strong></div>
                <?php endforeach; ?></div></section>
        <section class="panel"><header class="panel-h"><h3>QR Pallet / Nicktanner</h3></header>
            <div class="panel-b qrbox">
                <?php if (!$unitLast): ?><div class="dash-empty">Belum ada pallet/nicktanner aktif.</div><?php else: ?>
                    <div class="qr-img" data-qr="<?= e($unitLast['qr_code']) ?>" role="img" aria-label="QR <?= e($unitLast['qr_code']) ?>"></div>
                    <div class="qr-info">
                        <small>Pallet ID</small><strong><?= e($unitLast['qr_code']) ?></strong>
                        <small>Material</small><strong><?= material_icon((string)$unitLast['mname'], '', 'mi-sm') ?> <?= e($unitLast['mname']) ?></strong>
                        <small>Jumlah</small><strong><?= e(Qty::fmt(Qty::milli($unitLast['qty_remaining']))) ?> <?= e($unitLast['ucode']) ?></strong>
                        <button type="button" class="btn-dl" data-download data-qr="<?= e($unitLast['qr_code']) ?>" data-code="<?= e($unitLast['qr_code']) ?>" data-name="<?= e($unitLast['mcode'] . ' — ' . $unitLast['mname']) ?>" data-meta="<?= e(($unitLast['label'] ?: ('UNIT-' . $unitLast['id'])) . ' · ' . ($unitLast['cname'] ?? '')) ?>"><?= $I['down'] ?> Download Label</button>
                    </div>
                <?php endif; ?></div></section>
    </div>

    <section class="panel"><header class="panel-h"><h3>Ringkasan Operasional Hari Ini</h3></header>
        <div class="panel-b"><div class="tiles">
            <?php foreach ($tiles as [$tl, $tv, $tc, $th, $ti]): ?>
                <a class="tile <?= e($tc) ?>" href="<?= e(url($th)) ?>"><span class="tile-ico"><?= $I[$ti] ?></span><span class="tile-t"><small><?= e($tl) ?></small><strong><?= $tv ?></strong></span></a>
            <?php endforeach; ?></div></div></section>

    <section class="card" style="margin-top:18px"><h2 class="card-title">Filter analisis &amp; grafik</h2>
        <form method="get" class="filters filters-wide"><input type="hidden" name="range" value="<?= (int)$range ?>">
            <label class="field"><span>Dari tanggal</span><input type="date" name="from" value="<?= e($from) ?>"></label><label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($to) ?>"></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Kategori bahan</span><?= html_select('category_id', array_column(Database::fetchAll('SELECT id, name FROM material_categories ORDER BY id'), 'name', 'id'), $cat, 'Semua') ?></label>
            <label class="field"><span>Satuan (grafik stok)</span><?= html_select('unit_id', $units, $unit) ?></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a></div></form>
        <p class="hint">Grafik stok hanya menampilkan satuan <strong><?= e($unitCode) ?></strong> (satuan berbeda tidak dijumlahkan). Maksimal 93 hari per tampilan. Bagian tanpa data tampil kosong, tidak ada data buatan.</p>
    </section>
    <div class="chart-grid">
        <section class="card"><h2 class="card-title">Status wadah (pallet / nicktanner)</h2><div class="chart" data-chart='<?= $J($c10) ?>'></div></section>
        <section class="card"><h2 class="card-title">Aktivitas 7 hari terakhir</h2><div class="chart" data-chart='<?= $J($c12) ?>'></div></section>
        <section class="card chart-wide"><h2 class="card-title">Stok layak terbesar per bahan (<?= e($unitCode) ?>)</h2><div class="chart" data-chart='<?= $J($c11) ?>'></div></section>
        <section class="card chart-wide"><h2 class="card-title">Pergerakan stok harian (saldo akhir, <?= e($unitCode) ?>)</h2><div class="chart" data-chart='<?= $J($c1) ?>'></div></section>
        <section class="card chart-wide"><h2 class="card-title">Barang masuk vs keluar (<?= e($unitCode) ?>)</h2><div class="chart" data-chart='<?= $J($c2) ?>'></div></section>
        <section class="card"><h2 class="card-title">Transaksi pengeluaran per shift</h2><div class="chart" data-chart='<?= $J($c3) ?>'></div></section>
        <section class="card"><h2 class="card-title">Komposisi stok per gudang (<?= e($unitCode) ?>)</h2><div class="chart" data-chart='<?= $J($c4) ?>'></div></section>
        <section class="card"><h2 class="card-title">Bahan baku vs bahan pendukung (<?= e($unitCode) ?>)</h2><div class="chart" data-chart='<?= $J($c5) ?>'></div></section>
        <section class="card"><h2 class="card-title">Pemeriksaan suhu berdasarkan jadwal</h2><div class="chart" data-chart='<?= $J($c8) ?>'></div></section>
        <section class="card"><h2 class="card-title">Suhu harian (rata-rata per alat, °C)</h2><div class="chart" data-chart='<?= $j6 ?>'></div></section>
        <section class="card"><h2 class="card-title">Kelembapan harian (rata-rata per alat, % RH)</h2><div class="chart" data-chart='<?= $j7 ?>'></div></section>
        <section class="card"><h2 class="card-title">Alarm suhu/kelembapan per hari</h2><div class="chart" data-chart='<?= $J($c9) ?>'></div></section>
    </div>
    <div class="grid-2">
        <section class="card"><h2 class="card-title">Total stok layak per kategori (per satuan)</h2>
            <?php if (!$byCat): ?><div class="empty">Belum ada stok.</div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Kategori</th><th>Satuan</th><th>Total</th></tr></thead><tbody>
            <?php foreach ($byCat as $r): ?><tr><td><?= e($r['cat']) ?></td><td><?= e($r['ucode']) ?></td><td class="num"><?= e(Qty::fmt(Qty::milli($r['qty']))) ?></td></tr><?php endforeach; ?></tbody></table></div>
            <p class="hint">Satuan berbeda tidak pernah dijumlahkan.</p><?php endif; ?></section>
        <section class="card"><h2 class="card-title">Total stok layak per gudang (per satuan)</h2>
            <?php if (!$byWh): ?><div class="empty">Belum ada stok.</div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Gudang</th><th>Satuan</th><th>Total</th></tr></thead><tbody>
            <?php foreach ($byWh as $r): ?><tr><td><?= e($r['wcode']) ?></td><td><?= e($r['ucode']) ?></td><td class="num"><?= e(Qty::fmt(Qty::milli($r['qty']))) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    </div>
    <div class="grid-2">
        <section class="card"><h2 class="card-title">Stok menipis</h2>
            <?php if (!$low): ?><div class="empty">Tidak ada bahan di bawah batas minimum (atau batas minimum belum diatur di Master Bahan).</div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Bahan</th><th>Stok layak</th><th>Minimum</th></tr></thead><tbody>
            <?php foreach ($low as $r): ?><tr><td><strong><?= e($r['code']) ?></strong> <small class="muted"><?= e($r['name']) ?></small></td><td class="num qty-out"><?= e(Qty::fmt(Qty::milli($r['total']))) ?> <?= e($r['ucode']) ?></td><td class="num"><?= e(Qty::fmt(Qty::milli($r['min_stock']))) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
        <section class="card"><h2 class="card-title">Stok melebihi batas maksimum</h2>
            <?php if (!$over): ?><div class="empty">Tidak ada bahan dengan stok layak di atas batas maksimum (atau batas maksimum belum diatur di Master Bahan).</div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Bahan</th><th>Stok layak</th><th>Maksimum</th></tr></thead><tbody>
            <?php foreach ($over as $r): ?><tr><td><strong><?= e($r['code']) ?></strong> <small class="muted"><?= e($r['name']) ?></small></td><td class="num qty-out"><?= e(Qty::fmt(Qty::milli($r['total']))) ?> <?= e($r['ucode']) ?></td><td class="num"><?= e(Qty::fmt(Qty::milli($r['max_stock']))) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
        <section class="card"><h2 class="card-title">Notifikasi belum dibaca</h2>
            <?php if (!$notif): ?><div class="empty">Tidak ada notifikasi baru.</div><?php else: foreach ($notif as $n): ?><p class="notif-line"><span class="badge <?= $n['severity'] === 'CRITICAL' ? 'badge-bahaya' : ($n['severity'] === 'WARNING' ? 'badge-waspada' : 'badge-info') ?>"><?= e($n['severity']) ?></span> <?= e($n['title']) ?> <small class="muted"><?= e(fmt_datetime($n['created_at'])) ?></small></p><?php endforeach; ?>
            <p class="card-foot"><a href="<?= e(url('admin/settings/notifikasi.php')) ?>">Lihat semua notifikasi</a></p><?php endif; ?></section>
    </div>
    <section class="card" style="margin-top:18px"><h2 class="card-title">Aktivitas terbaru</h2>
        <?php if (!$recent): ?><div class="empty">Belum ada aktivitas tercatat.</div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Waktu</th><th>Pelaku</th><th>Aksi</th></tr></thead><tbody>
        <?php foreach ($recent as $r): ?><tr><td class="nowrap"><?= e(fmt_datetime($r['created_at'])) ?></td><td><?= e($r['actor_label'] ?: $r['actor_type']) ?></td><td><span class="badge badge-gray"><?= e($r['action']) ?></span> <span class="muted"><?= e($r['description']) ?></span></td></tr><?php endforeach; ?></tbody></table></div>
        <p class="card-foot"><a href="<?= e(url('admin/audit-log.php')) ?>">Lihat seluruh audit log</a></p><?php endif; ?></section>
    <?php
}, ['js/charts.js', 'vendor/qrcode/qrcode.js', 'js/qr-label.js']);
