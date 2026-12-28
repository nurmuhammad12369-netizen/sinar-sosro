<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/temp_ui.php';

// Periode: pilih bulan/tahun lalu klik tanggal 1..31 (default hari ini bila bulan berjalan). "Semua" = seluruh bulan.
[$year, $month, $day] = temp_resolve_period();
$from = $day !== '' ? $day : sprintf('%04d-%02d-01', $year, $month);
$to   = $day !== '' ? $day : date('Y-m-t', strtotime($from));
$dev = (int)($_GET['device_id'] ?? 0); $wh = (int)($_GET['warehouse_id'] ?? 0); $st = input_str('status', 20, 'get'); $src = input_str('source', 20, 'get');

// Filter dasar (alat/gudang) dipakai untuk penanda strip tanggal & ringkasan; status/sumber hanya menyaring tabel.
$bw = ['1=1']; $bp = [];
if ($dev > 0) { $bw[] = 'r.device_id = ?'; $bp[] = $dev; }
if ($wh > 0)  { $bw[] = 'd.warehouse_id = ?'; $bp[] = $wh; }
$baseSql = implode(' AND ', $bw);

$marks = [];
$mFrom = sprintf('%04d-%02d-01', $year, $month);
foreach (Database::fetchAll('SELECT DATE(r.measured_at) AS d, COUNT(*) AS n, MAX(' . temp_sev_sql('r') . ') AS sev FROM temp_readings r JOIN temp_devices d ON d.id = r.device_id
        WHERE ' . $baseSql . ' AND r.measured_at >= ? AND r.measured_at < DATE_ADD(?, INTERVAL 1 MONTH) GROUP BY DATE(r.measured_at)', array_merge($bp, [$mFrom . ' 00:00:00', $mFrom])) as $m) {
    $marks[(string)$m['d']] = ['n' => (int)$m['n'], 'sev' => (int)$m['sev']];
}

$w = array_merge($bw, ['r.measured_at >= ?', 'r.measured_at < DATE_ADD(?, INTERVAL 1 DAY)']); $p = array_merge($bp, [$from . ' 00:00:00', $to]);
$sum = Database::fetchOne('SELECT COUNT(*) AS n, COALESCE(SUM(' . temp_sev_sql('r') . ' = 0), 0) AS aman, COALESCE(SUM(' . temp_sev_sql('r') . ' = 2), 0) AS waspada, COALESCE(SUM(' . temp_sev_sql('r') . ' = 3), 0) AS bahaya,
        COALESCE(SUM(' . temp_sev_sql('r') . ' = 1), 0) AS koreksi, COALESCE(SUM(r.source = \'KOREKSI_MANUAL\'), 0) AS manual FROM temp_readings r JOIN temp_devices d ON d.id = r.device_id WHERE ' . implode(' AND ', $w), $p) ?: [];
if (in_array($st, ['AMAN', 'WASPADA', 'BAHAYA', 'PERLU_KOREKSI'], true)) { $w[] = '(r.temp_status = ? OR r.humidity_status = ?)'; array_push($p, $st, $st); }
if (in_array($src, ['OCR', 'KOREKSI_MANUAL'], true)) { $w[] = 'r.source = ?'; $p[] = $src; }
$ws = implode(' AND ', $w);
$total = (int)Database::fetchValue("SELECT COUNT(*) FROM temp_readings r JOIN temp_devices d ON d.id = r.device_id WHERE $ws", $p);
$pager = new Paginator($total, 50);
$rows = Database::fetchAll("SELECT r.id, r.device_code, r.measured_at, r.received_at, r.is_late_data, r.source, r.final_temperature, r.final_humidity, r.temp_status, r.humidity_status, r.correction_note,
        sc.name AS sname, au.full_name AS who FROM temp_readings r JOIN temp_devices d ON d.id = r.device_id LEFT JOIN temp_schedules sc ON sc.id = r.schedule_id
        LEFT JOIN api_users au ON au.id = r.api_user_id WHERE $ws ORDER BY r.measured_at DESC, r.id DESC LIMIT " . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(), $p);

// Jadwal pemeriksaan pada rentang yang sama (hanya bila satu hari dipilih agar ringkas).
$slotSum = ['SUDAH_DIPERIKSA' => 0, 'BELUM_DIPERIKSA' => 0, 'TERLAMBAT' => 0, 'TERLEWAT' => 0];
$sw = ['st.check_date >= ?', 'st.check_date <= ?']; $sp = [$from, $to];
if ($dev > 0) { $sw[] = 'st.device_id = ?'; $sp[] = $dev; }
if ($wh > 0)  { $sw[] = 'd.warehouse_id = ?'; $sp[] = $wh; }
foreach (Database::fetchAll('SELECT st.status, COUNT(*) AS n FROM temp_schedule_status st JOIN temp_devices d ON d.id = st.device_id WHERE ' . implode(' AND ', $sw) . ' GROUP BY st.status', $sp) as $r) { $slotSum[$r['status']] = (int)$r['n']; }

$keep = array_filter(['device_id' => $dev ?: '', 'warehouse_id' => $wh ?: ''], fn($v) => $v !== '');
$printQs = http_build_query($keep + ['date' => $day !== '' ? $day : sprintf('%04d-%02d-01', $year, $month)]);
$monthQs = http_build_query($keep + ['year' => $year, 'month' => $month]);

render_page('Data Suhu Harian', 't-harian', function () use ($year, $month, $day, $from, $to, $dev, $wh, $st, $src, $marks, $sum, $slotSum, $rows, $total, $pager, $printQs, $monthQs) {
    $label = $day !== '' ? fmt_date($day) : month_name($month) . ' ' . $year;
    $stat = fn($l, $v, $c = '') => '<div class="stat ' . $c . '"><span class="stat-label">' . e($l) . '</span><strong class="stat-value">' . e(fmt_number((int)$v)) . '</strong></div>';
    ?>
    <section class="card">
        <form method="get" class="filters filters-wide">
            <label class="field"><span>Bulan</span><?= html_select('month', temp_month_options(), $month) ?></label>
            <label class="field"><span>Tahun</span><?= html_select('year', temp_year_options(), $year) ?></label>
            <label class="field"><span>Alat</span><?= html_select('device_id', opts_devices(), $dev, 'Semua') ?></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Status</span><?= html_select('status', ['AMAN' => 'AMAN', 'WASPADA' => 'WASPADA', 'BAHAYA' => 'BAHAYA', 'PERLU_KOREKSI' => 'PERLU KOREKSI'], $st, 'Semua') ?></label>
            <label class="field"><span>Sumber</span><?= html_select('source', ['OCR' => 'OCR', 'KOREKSI_MANUAL' => 'Koreksi manual'], $src, 'Semua') ?></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset (hari ini)</a>
                <a class="btn btn-ghost" href="<?= e(url('admin/temperature/laporan-harian.php?' . $printQs)) ?>">Laporan harian &amp; cetak</a>
                <a class="btn btn-ghost" href="<?= e(url('admin/temperature/riwayat-bulanan.php?' . $monthQs)) ?>">Riwayat bulanan</a></div>
        </form>
        <?= temp_day_strip($year, $month, $day, $marks) ?>
        <h2 class="card-title">Data suhu &amp; kelembapan &mdash; <?= e($label) ?></h2>
        <div class="status-grid status-grid-sm">
            <?= $stat('Pengukuran', $sum['n'] ?? 0) ?><?= $stat('Aman', $sum['aman'] ?? 0, 'ok') ?><?= $stat('Waspada', $sum['waspada'] ?? 0, 'warn') ?><?= $stat('Bahaya', $sum['bahaya'] ?? 0, 'bad') ?>
            <?= $stat('Perlu koreksi', $sum['koreksi'] ?? 0, 'gray') ?><?= $stat('Dikoreksi manual', $sum['manual'] ?? 0, 'gray') ?>
            <?= $stat('Jadwal terpenuhi', $slotSum['SUDAH_DIPERIKSA'], 'ok') ?><?= $stat('Jadwal terlewat', $slotSum['TERLEWAT'], $slotSum['TERLEWAT'] > 0 ? 'bad' : 'ok') ?>
        </div>
        <?php if (!$rows): ?><div class="empty">Belum ada pengukuran pada <?= e($label) ?><?= ($dev || $wh || $st || $src) ? ' dengan filter ini' : '' ?>.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Waktu ukur</th><th>Alat</th><th>Suhu</th><th>Kelembapan</th><th>Sumber</th><th>Jadwal</th><th>Petugas</th><th>Diterima</th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?><tr><td class="nowrap"><?= e(fmt_datetime($r['measured_at'])) ?></td><td><strong><?= e($r['device_code']) ?></strong></td>
            <td class="nowrap"><?= temp_val($r['final_temperature'], '°C') ?> <?= temp_badge($r['temp_status']) ?></td><td class="nowrap"><?= temp_val($r['final_humidity'], '%') ?> <?= temp_badge($r['humidity_status']) ?></td>
            <td><?= $r['source'] === 'KOREKSI_MANUAL' ? '<span class="badge badge-koreksi" title="' . e($r['correction_note']) . '">Koreksi</span>' : 'OCR' ?></td><td><?= e($r['sname'] ?: 'tambahan') ?></td><td><?= e($r['who'] ?: '-') ?></td>
            <td class="nowrap"><?= e(fmt_datetime($r['received_at'])) ?><?= (int)$r['is_late_data'] ? ' <span class="badge badge-waspada">terlambat</span>' : '' ?></td></tr><?php endforeach; ?></tbody></table></div>
        <div class="table-foot"><span class="muted"><?= e(fmt_number($total)) ?> pengukuran</span><?= $pager->links() ?></div><?php endif; ?></section><?php
});
