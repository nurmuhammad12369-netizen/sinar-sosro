<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/temp_ui.php';

if ((int)Settings::get('schedule_check_on_dashboard', 1) === 1) {
    try { TempService::refreshStatuses(); } catch (Throwable $e) { log_error($e); }   // dasbor juga memicu pemeriksaan jadwal ringan
}
$today = date('Y-m-d');
[$from, $to] = temp_date_range(input_str('from', 10, 'get'), input_str('to', 10, 'get'), date('Y-m-d', strtotime('-6 days')), $today);
$dev  = (int)($_GET['device_id'] ?? 0);
$wh   = (int)($_GET['warehouse_id'] ?? 0);

$nDev  = (int)Database::fetchValue('SELECT COUNT(*) FROM temp_devices WHERE is_active = 1');
$tom   = date('Y-m-d', strtotime('+1 day'));
$nRead = (int)Database::fetchValue('SELECT COUNT(*) FROM temp_readings WHERE measured_at >= ? AND measured_at < ?', [$today, $tom]);
$slotCount = ['SUDAH_DIPERIKSA' => 0, 'BELUM_DIPERIKSA' => 0, 'TERLAMBAT' => 0, 'TERLEWAT' => 0];
foreach (Database::fetchAll('SELECT status, COUNT(*) AS n FROM temp_schedule_status WHERE check_date = ? GROUP BY status', [$today]) as $r) { $slotCount[$r['status']] = (int)$r['n']; }
$worst = ['AMAN' => 0, 'WASPADA' => 0, 'BAHAYA' => 0, 'PERLU_KOREKSI' => 0];
foreach (Database::fetchAll("SELECT w, COUNT(*) AS n FROM (SELECT CASE WHEN temp_status = 'BAHAYA' OR humidity_status = 'BAHAYA' THEN 'BAHAYA' WHEN temp_status = 'WASPADA' OR humidity_status = 'WASPADA' THEN 'WASPADA'
        WHEN temp_status = 'PERLU_KOREKSI' OR humidity_status = 'PERLU_KOREKSI' THEN 'PERLU_KOREKSI' ELSE 'AMAN' END AS w FROM temp_readings WHERE measured_at >= ? AND measured_at < ?) x GROUP BY w", [$today, $tom]) as $r) { $worst[$r['w']] = (int)$r['n']; }
$unack = (int)Database::fetchValue('SELECT COUNT(*) FROM temp_alarms WHERE acknowledged_at IS NULL');
$slots = Database::fetchAll('SELECT st.status, st.schedule_time, st.reading_id, st.late_flagged_at, s.name AS sname, d.code AS dcode, d.name AS dname FROM temp_schedule_status st
    JOIN temp_schedules s ON s.id = st.schedule_id JOIN temp_devices d ON d.id = st.device_id WHERE st.check_date = ? ORDER BY st.schedule_time, d.code', [$today]);

// ---- data grafik: satu seri per alat (tidak digabung) ----
$w = ['r.measured_at >= ?', 'r.measured_at < DATE_ADD(?, INTERVAL 1 DAY)'];
$p = [$from . ' 00:00:00', $to];
if ($dev > 0) { $w[] = 'r.device_id = ?'; $p[] = $dev; }
if ($wh > 0)  { $w[] = 'd.warehouse_id = ?'; $p[] = $wh; }
$rows = Database::fetchAll('SELECT r.device_id, r.device_code, r.measured_at, r.final_temperature AS t, r.final_humidity AS h, s.id AS sid, s.name AS sname, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max
    FROM temp_readings r JOIN temp_devices d ON d.id = r.device_id JOIN temp_standards s ON s.id = d.standard_id WHERE ' . implode(' AND ', $w) . ' ORDER BY r.measured_at LIMIT 4000', $p);
$palette = ['#d2181e', '#2563eb', '#15803d', '#7c3aed', '#d97706', '#0891b2', '#be185d', '#4b5563'];
$ser = ['t' => [], 'h' => []]; $std = []; $ci = 0; $color = [];
foreach ($rows as $r) {
    $k = $r['device_code'];
    if (!isset($color[$k])) { $color[$k] = $palette[$ci++ % count($palette)]; }
    $ts = (int)strtotime($r['measured_at']);
    if ($r['t'] !== null) { $ser['t'][$k][] = [$ts, (float)$r['t']]; }
    if ($r['h'] !== null) { $ser['h'][$k][] = [$ts, (float)$r['h']]; }
    $std[$r['sid']] = $r;
}
$mkCfg = function (string $kind, string $unit) use ($ser, $color, $std): string {
    $series = [];
    foreach ($ser[$kind] as $name => $pts) { $series[] = ['name' => $name, 'color' => $color[$name], 'points' => $pts]; }
    $lines = [];
    foreach (array_slice($std, 0, 3) as $s) {
        $lines[] = ['label' => 'Waspada' . (count($std) > 1 ? ' (' . $s['sname'] . ')' : ''), 'value' => (float)$s[$kind === 't' ? 'temp_warn' : 'hum_warn'], 'color' => '#d97706'];
        $lines[] = ['label' => 'Maks' . (count($std) > 1 ? ' (' . $s['sname'] . ')' : ''), 'value' => (float)$s[$kind === 't' ? 'temp_max' : 'hum_max'], 'color' => '#b91c1c'];
    }
    return json_encode(['unit' => $unit, 'series' => $series, 'lines' => $series ? $lines : []], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT);
};
$cfgT = $mkCfg('t', '°C');
$cfgH = $mkCfg('h', '% RH');

render_page('Dashboard Monitoring Suhu', 't-dashboard', function () use ($nDev, $nRead, $slotCount, $worst, $unack, $slots, $from, $to, $dev, $wh, $cfgT, $cfgH) {
    $card = fn($l, $v, $c = '') => '<div class="stat ' . $c . '"><span class="stat-label">' . e($l) . '</span><strong class="stat-value">' . e(fmt_number($v)) . '</strong></div>';
    ?>
    <div class="status-grid">
        <?= $card('Alat suhu aktif', $nDev) ?><?= $card('Pemeriksaan hari ini', $nRead) ?>
        <?= $card('Jadwal belum dipenuhi', $slotCount['BELUM_DIPERIKSA'] + $slotCount['TERLAMBAT'], 'warn') ?><?= $card('Jadwal terlewat', $slotCount['TERLEWAT'], 'bad') ?>
        <?= $card('Suhu/RH AMAN', $worst['AMAN'], 'ok') ?><?= $card('WASPADA', $worst['WASPADA'], 'warn') ?><?= $card('BAHAYA', $worst['BAHAYA'], 'bad') ?>
        <?= $card('Perlu koreksi', $worst['PERLU_KOREKSI'], 'gray') ?><?= $card('Alarm belum diakui', $unack, $unack > 0 ? 'bad' : 'ok') ?>
    </div>
    <section class="card"><h2 class="card-title">Jadwal pemeriksaan hari ini</h2>
        <?php if (!$slots): ?><div class="empty">Belum ada jadwal aktif yang menugaskan alat hari ini. Atur di Master Data &rarr; Jadwal Monitoring Suhu.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Jadwal</th><th>Alat</th><th>Status</th><th>Catatan</th></tr></thead><tbody>
        <?php foreach ($slots as $s): ?><tr><td><?= e(substr($s['schedule_time'], 0, 5)) ?> <small class="muted"><?= e($s['sname']) ?></small></td><td><strong><?= e($s['dcode']) ?></strong> <small class="muted"><?= e($s['dname']) ?></small></td>
            <td><?= temp_badge($s['status']) ?></td><td><?= $s['status'] === 'SUDAH_DIPERIKSA' && $s['late_flagged_at'] ? '<span class="muted">diperiksa terlambat</span>' : '' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <section class="card">
        <form method="get" class="filters filters-wide">
            <label class="field"><span>Alat</span><?= html_select('device_id', opts_devices(), $dev, 'Semua alat') ?></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Dari tanggal</span><input type="date" name="from" value="<?= e($from) ?>"></label><label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($to) ?>"></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a></div></form>
        <h2 class="card-title">Grafik suhu (°C)</h2><div class="chart" data-chart='<?= $cfgT ?>'></div>
        <h2 class="card-title" style="margin-top:18px">Grafik kelembapan (% RH)</h2><div class="chart" data-chart='<?= $cfgH ?>'></div>
        <p class="hint">Setiap alat digambar sebagai garis terpisah. Garis putus-putus adalah batas waspada dan maksimum dari standar alat tersebut. Tidak ada data buatan: rentang tanpa pengukuran dibiarkan kosong.</p>
    </section><?php
}, ['js/charts.js']);
