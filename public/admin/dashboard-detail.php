<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';
require_once APP_PATH . '/core/temp_ui.php';

if ((int)Settings::get('schedule_check_on_dashboard', 1) === 1) {
    try { TempService::refreshStatuses(); } catch (Throwable $e) { log_error($e); }
}
$kpi = ['issues' => (int)Database::fetchValue("SELECT COUNT(*) FROM issues WHERE effective_date = ? AND status = 'POSTED'", [date('Y-m-d')]),
        'alarms' => (int)Database::fetchValue('SELECT COUNT(*) FROM temp_alarms WHERE acknowledged_at IS NULL')];
$today = date('Y-m-d');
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
$nMat  = (int)Database::fetchValue('SELECT COUNT(*) FROM materials WHERE is_active = 1');
$byCat = Database::fetchAll("SELECT c.name AS cat, u.code AS ucode, SUM(b.qty) AS qty FROM stock_balances b JOIN materials m ON m.id = b.material_id JOIN material_categories c ON c.id = m.category_id
    JOIN units u ON u.id = m.unit_id WHERE b.quality_status = 'LAYAK' AND b.qty > 0 GROUP BY c.id, c.name, u.id, u.code ORDER BY c.id, u.code");
$byWh  = Database::fetchAll("SELECT w.code AS wcode, u.code AS ucode, SUM(b.qty) AS qty FROM stock_balances b JOIN materials m ON m.id = b.material_id JOIN warehouses w ON w.id = b.warehouse_id
    JOIN units u ON u.id = m.unit_id WHERE b.quality_status = 'LAYAK' AND b.qty > 0 GROUP BY w.id, w.code, u.id, u.code ORDER BY w.code, u.code");
$tom = date('Y-m-d', strtotime('+1 day'));
$todayIn  = Database::fetchAll("SELECT u.code AS ucode, SUM(m.qty_signed) AS qty, COUNT(DISTINCT m.ref_id) AS n FROM stock_movements m JOIN units u ON u.id = m.unit_id WHERE m.movement_type = 'RECEIPT' AND m.effective_date = ? GROUP BY u.id, u.code", [$today]);
$todayOut = Database::fetchAll("SELECT u.code AS ucode, SUM(-m.qty_signed) AS qty, COUNT(DISTINCT m.ref_id) AS n FROM stock_movements m JOIN units u ON u.id = m.unit_id WHERE m.movement_type = 'ISSUE' AND m.effective_date = ? GROUP BY u.id, u.code", [$today]);
$nTrf = (int)Database::fetchValue("SELECT COUNT(*) FROM transfers WHERE status = 'POSTED' AND effective_date = ?", [$today]);
$nRep = (int)Database::fetchValue("SELECT COUNT(*) FROM repackings WHERE status = 'POSTED' AND effective_date = ?", [$today]);
$nDev = (int)Database::fetchValue('SELECT COUNT(*) FROM temp_devices WHERE is_active = 1');
$nChk = (int)Database::fetchValue('SELECT COUNT(*) FROM temp_readings WHERE measured_at >= ? AND measured_at < ?', [$today, $tom]);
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


render_page('Dashboard Detail (Grafik)', 'dashboard', function () use ($kpi, $nMat, $byCat, $byWh, $todayIn, $todayOut, $nTrf, $nRep, $nDev, $nChk, $slot, $worst, $low, $over, $notif, $recent, $from, $to, $wh, $cat, $unit, $unitCode, $J, $c1, $c2, $c3, $c4, $c5, $j6, $j7, $c8, $c9, $c10, $c11, $c12, $qtyList) {
    $card = fn($l, $v, $c = '', $href = '') => ($href !== '' ? '<a class="stat stat-link ' . $c . '" href="' . e(url($href)) . '" aria-label="Buka ' . e($l) . '">' : '<div class="stat ' . $c . '">') . '<span class="stat-label">' . e($l) . '</span><strong class="stat-value">' . $v . '</strong>' . ($href !== '' ? '<span class="stat-hint">Lihat detail →</span></a>' : '</div>');
    $units = array_column(Database::fetchAll('SELECT id, code FROM units WHERE is_active = 1 ORDER BY code'), 'code', 'id');
    ?>
    <?php if ($nMat === 0): ?><div class="alert alert-info">Belum ada bahan terdaftar, sehingga belum ada data stok, transaksi, atau grafik. Mulai dari Master Data, lalu Saldo Awal.</div><?php endif; ?>
    <div class="status-grid">
        <?= $card('Pemakaian produksi hari ini', e(fmt_number($kpi['issues'])) . ' transaksi', '', 'admin/reports/index.php?r=pemakaian&from=' . date('Y-m-d') . '&to=' . date('Y-m-d')) ?>
        <?= $card('Alarm suhu belum diakui', e(fmt_number($kpi['alarms'])), $kpi['alarms'] ? 'bad' : 'ok', 'admin/temperature/alarm.php') ?>
        <?= $card('Jenis bahan aktif', e(fmt_number($nMat)), '', 'admin/master-data/bahan.php') ?>
        <?= $card('Penerimaan hari ini', e((string)array_sum(array_column($todayIn, 'n'))) . ' transaksi<br><small>' . $qtyList($todayIn) . '</small>', 'ok', 'admin/inventory/penerimaan.php') ?>
        <?= $card('Pengeluaran ke produksi hari ini', e((string)array_sum(array_column($todayOut, 'n'))) . ' transaksi<br><small>' . $qtyList($todayOut) . '</small>', 'bad', 'admin/inventory/pengeluaran.php') ?>
        <?= $card('Transfer hari ini', e(fmt_number($nTrf)), 'warn', 'admin/inventory/transfer.php') ?><?= $card('Repacking hari ini', e(fmt_number($nRep)), 'warn', 'admin/inventory/repacking.php') ?>
        <?= $card('Alat suhu aktif', e(fmt_number($nDev)), '', 'admin/master-data/alat-suhu.php') ?><?= $card('Pemeriksaan suhu hari ini', e(fmt_number($nChk)), '', 'admin/temperature/harian.php') ?>
        <?= $card('Jadwal belum dipenuhi', e(fmt_number($slot['BELUM_DIPERIKSA'] + $slot['TERLAMBAT'])), 'warn', 'admin/temperature/dashboard.php') ?><?= $card('Jadwal terlewat', e(fmt_number($slot['TERLEWAT'])), 'bad', 'admin/temperature/dashboard.php') ?>
        <?= $card('Suhu/RH AMAN hari ini', e(fmt_number($worst['AMAN'])), 'ok', 'admin/temperature/harian.php') ?><?= $card('WASPADA', e(fmt_number($worst['WASPADA'])), 'warn', 'admin/temperature/alarm.php') ?><?= $card('BAHAYA', e(fmt_number($worst['BAHAYA'])), 'bad', 'admin/temperature/alarm.php') ?>
    </div>
    <section class="card">
        <form method="get" class="filters filters-wide">
            <label class="field"><span>Dari tanggal</span><input type="date" name="from" value="<?= e($from) ?>"></label><label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($to) ?>"></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Kategori bahan</span><?= html_select('category_id', array_column(Database::fetchAll('SELECT id, name FROM material_categories ORDER BY id'), 'name', 'id'), $cat, 'Semua') ?></label>
            <label class="field"><span>Satuan (grafik stok)</span><?= html_select('unit_id', $units, $unit) ?></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a></div></form>
        <p class="hint">Grafik stok hanya menampilkan satuan <strong><?= e($unitCode) ?></strong> (satuan berbeda tidak dijumlahkan). Maksimal 93 hari per tampilan. Tidak ada data buatan: bagian tanpa data tampil kosong.</p>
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
}, ['js/charts.js']);
