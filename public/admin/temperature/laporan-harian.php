<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/temp_ui.php';
require_once APP_PATH . '/core/print_ui.php';

// ---- Periode: satu hari dipilih dari strip tanggal 1..31 ----
[$year, $month, $day] = temp_resolve_period();
if ($day === '') { $day = ($year === (int)date('Y') && $month === (int)date('n')) ? date('Y-m-d') : sprintf('%04d-%02d-01', $year, $month); }
$dev = (int)($_GET['device_id'] ?? 0); $wh = (int)($_GET['warehouse_id'] ?? 0);

if ($day === date('Y-m-d')) {
    try { TempService::refreshStatuses(); } catch (Throwable $e) { log_error($e); }   // pastikan slot jadwal hari ini sudah ada
}

$dw = ['1=1']; $dp = [];
if ($dev > 0) { $dw[] = 'd.id = ?'; $dp[] = $dev; }
if ($wh > 0)  { $dw[] = 'd.warehouse_id = ?'; $dp[] = $wh; }
// Alat aktif, atau nonaktif tetapi punya pengukuran pada hari itu.
$devices = Database::fetchAll('SELECT d.id, d.code, d.name, w.code AS wcode, w.name AS wname, l.code AS lcode, s.name AS sname, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max
    FROM temp_devices d JOIN warehouses w ON w.id = d.warehouse_id JOIN temp_standards s ON s.id = d.standard_id LEFT JOIN locations l ON l.id = d.location_id
    WHERE ' . implode(' AND ', $dw) . ' AND (d.is_active = 1 OR EXISTS (SELECT 1 FROM temp_readings x WHERE x.device_id = d.id AND x.measured_at >= ? AND x.measured_at < DATE_ADD(?, INTERVAL 1 DAY)))
    ORDER BY w.code, d.code', array_merge($dp, [$day . ' 00:00:00', $day]));

$readings = []; $slots = [];
foreach (Database::fetchAll('SELECT r.id, r.device_id, r.measured_at, r.received_at, r.is_late_data, r.source, r.final_temperature, r.final_humidity, r.temp_status, r.humidity_status, r.correction_note,
        sc.name AS sname, au.full_name AS who FROM temp_readings r LEFT JOIN temp_schedules sc ON sc.id = r.schedule_id LEFT JOIN api_users au ON au.id = r.api_user_id
        WHERE r.measured_at >= ? AND r.measured_at < DATE_ADD(?, INTERVAL 1 DAY) ORDER BY r.measured_at, r.id', [$day . ' 00:00:00', $day]) as $r) { $readings[(int)$r['device_id']][] = $r; }
foreach (Database::fetchAll('SELECT st.device_id, st.status, st.schedule_time, st.reading_id, st.late_flagged_at, s.name AS sname FROM temp_schedule_status st JOIN temp_schedules s ON s.id = st.schedule_id
        WHERE st.check_date = ? ORDER BY st.schedule_time', [$day]) as $s) { $slots[(int)$s['device_id']][] = $s; }

$marks = [];
$mFrom = sprintf('%04d-%02d-01', $year, $month);
foreach (Database::fetchAll('SELECT DATE(r.measured_at) AS d, COUNT(*) AS n, MAX(' . temp_sev_sql('r') . ') AS sev FROM temp_readings r JOIN temp_devices d ON d.id = r.device_id
        WHERE ' . implode(' AND ', $dw) . ' AND r.measured_at >= ? AND r.measured_at < DATE_ADD(?, INTERVAL 1 MONTH) GROUP BY DATE(r.measured_at)', array_merge($dp, [$mFrom . ' 00:00:00', $mFrom])) as $m) {
    $marks[(string)$m['d']] = ['n' => (int)$m['n'], 'sev' => (int)$m['sev']];
}

// ---- Ringkasan per alat ----
$sevOf = function (array $r): int {
    $o = ['AMAN' => 0, 'PERLU_KOREKSI' => 1, 'WASPADA' => 2, 'BAHAYA' => 3];
    return max($o[$r['temp_status']] ?? 0, $o[$r['humidity_status']] ?? 0);
};
$stats = [];
foreach ($devices as $d) {
    $id = (int)$d['id']; $rs = $readings[$id] ?? [];
    $t = array_values(array_map('floatval', array_filter(array_column($rs, 'final_temperature'), fn($v) => $v !== null)));
    $h = array_values(array_map('floatval', array_filter(array_column($rs, 'final_humidity'), fn($v) => $v !== null)));
    $sl = $slots[$id] ?? [];
    $stats[$id] = ['n' => count($rs), 'tmin' => $t ? min($t) : null, 'tmax' => $t ? max($t) : null, 'tavg' => $t ? array_sum($t) / count($t) : null,
        'hmin' => $h ? min($h) : null, 'hmax' => $h ? max($h) : null, 'havg' => $h ? array_sum($h) / count($h) : null,
        'sev' => $rs ? max(array_map($sevOf, $rs)) : null,
        'slot_ok' => count(array_filter($sl, fn($s) => $s['status'] === 'SUDAH_DIPERIKSA')), 'slot_all' => count($sl), 'slot_miss' => count(array_filter($sl, fn($s) => $s['status'] === 'TERLEWAT'))];
}

$whName = $wh > 0 ? (opts_warehouses(false)[$wh] ?? '') : 'Semua gudang';
$devName = $dev > 0 ? (opts_devices()[$dev] ?? '') : 'Semua alat';
$keep = array_filter(['device_id' => $dev ?: '', 'warehouse_id' => $wh ?: ''], fn($v) => $v !== '');

render_page('Laporan Suhu Harian', 't-laporan-harian', function () use ($year, $month, $day, $dev, $wh, $devices, $readings, $slots, $stats, $marks, $whName, $devName, $keep) {
    $dowName = day_name((int)date('N', strtotime($day)));
    ?>
    <section class="card no-print">
        <form method="get" class="filters filters-wide">
            <label class="field"><span>Bulan</span><?= html_select('month', temp_month_options(), $month) ?></label>
            <label class="field"><span>Tahun</span><?= html_select('year', temp_year_options(), $year) ?></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Alat</span><?= html_select('device_id', opts_devices(), $dev, 'Semua') ?></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Hari ini</a>
                <button type="button" class="btn btn-primary" data-print>Cetak / Simpan PDF</button>
                <a class="btn btn-ghost" href="<?= e(url('admin/temperature/harian.php?' . http_build_query($keep + ['date' => $day]))) ?>">Lihat data harian</a>
                <a class="btn btn-ghost" href="<?= e(url('admin/temperature/riwayat-bulanan.php?' . http_build_query($keep + ['year' => $year, 'month' => $month]))) ?>">Riwayat bulanan</a></div>
        </form>
        <?= temp_day_strip($year, $month, $day, $marks, false) ?>
    </section>

    <article class="rpt-paper rpt-portrait">
        <?= print_letterhead('Laporan Pemantauan Suhu & Kelembapan Harian', $dowName . ', ' . fmt_date($day), [['Gudang', $whName], ['Alat', $devName], ['Jumlah alat', (string)count($devices)]], true) ?>
        <?php if (!$devices): ?><div class="empty">Tidak ada alat suhu yang cocok dengan filter ini.</div><?php else: ?>

        <h3 class="rpt-h3">A. Ringkasan per alat</h3>
        <table class="table rpt-table rpt-summary"><thead><tr><th rowspan="2">Alat</th><th rowspan="2">Gudang</th><th rowspan="2">Jml<br>ukur</th><th colspan="3">Suhu (°C)</th><th colspan="3">Kelembapan (% RH)</th><th rowspan="2">Status<br>terburuk</th><th rowspan="2">Jadwal<br>terpenuhi</th></tr>
            <tr><th>Min</th><th>Maks</th><th>Rata²</th><th>Min</th><th>Maks</th><th>Rata²</th></tr></thead><tbody>
        <?php foreach ($devices as $d): $s = $stats[(int)$d['id']]; ?>
            <tr><td><strong><?= e($d['code']) ?></strong><br><small><?= e($d['name']) ?></small></td><td><?= e($d['wcode']) ?></td><td class="num"><?= e((string)$s['n']) ?></td>
                <td class="num"><?= e(temp_num($s['tmin'])) ?></td><td class="num"><?= e(temp_num($s['tmax'])) ?></td><td class="num"><?= e(temp_num($s['tavg'])) ?></td>
                <td class="num"><?= e(temp_num($s['hmin'])) ?></td><td class="num"><?= e(temp_num($s['hmax'])) ?></td><td class="num"><?= e(temp_num($s['havg'])) ?></td>
                <td class="ctr"><?= $s['sev'] === null ? '<span class="muted">tidak ada data</span>' : temp_badge(temp_sev_label($s['sev'])) ?></td>
                <td class="ctr"><?= $s['slot_all'] > 0 ? e($s['slot_ok'] . ' / ' . $s['slot_all']) . ($s['slot_miss'] > 0 ? '<br><small class="txt-bad">' . e((string)$s['slot_miss']) . ' terlewat</small>' : '') : '<span class="muted">-</span>' ?></td></tr>
        <?php endforeach; ?></tbody></table>

        <h3 class="rpt-h3">B. Rincian pengukuran per alat</h3>
        <?php foreach ($devices as $d):
            $id = (int)$d['id']; $rs = $readings[$id] ?? []; $sl = $slots[$id] ?? []; $byReading = [];
            foreach ($sl as $s) { if ($s['reading_id'] !== null) { $byReading[(int)$s['reading_id']] = $s; } }
            $lines = [];
            foreach ($rs as $r) { $lines[] = ['k' => substr($r['measured_at'], 11, 8) . '1', 'r' => $r, 's' => $byReading[(int)$r['id']] ?? null]; }
            foreach ($sl as $s) { if ($s['reading_id'] === null) { $lines[] = ['k' => $s['schedule_time'] . '0', 'r' => null, 's' => $s]; } }
            usort($lines, fn($a, $b) => strcmp($a['k'], $b['k']));
            ?>
            <section class="rpt-device">
                <div class="rpt-device-head"><strong><?= e($d['code']) ?> &mdash; <?= e($d['name']) ?></strong>
                    <span><?= e($d['wcode']) ?><?= $d['lcode'] ? ' / ' . e($d['lcode']) : '' ?> &middot; Standar: <?= e($d['sname']) ?> &mdash; suhu waspada &le; <?= e(temp_num($d['temp_warn'])) ?>, maks <?= e(temp_num($d['temp_max'])) ?> °C &middot; RH waspada &le; <?= e(temp_num($d['hum_warn'])) ?>, maks <?= e(temp_num($d['hum_max'])) ?> %</span></div>
                <?php if (!$lines): ?><p class="rpt-none">Tidak ada pengukuran maupun jadwal pemeriksaan pada tanggal ini.</p><?php else: ?>
                <table class="table rpt-table"><thead><tr><th class="w-no">No</th><th>Jadwal</th><th>Waktu ukur</th><th>Suhu (°C)</th><th>Status</th><th>RH (%)</th><th>Status</th><th>Petugas</th><th>Keterangan</th></tr></thead><tbody>
                <?php $no = 0; foreach ($lines as $ln): $r = $ln['r']; $s = $ln['s']; $no++; ?>
                    <?php if ($r === null): ?>
                    <tr class="rpt-missing"><td class="ctr"><?= $no ?></td><td><?= e(substr($s['schedule_time'], 0, 5)) ?> <small><?= e($s['sname']) ?></small></td><td colspan="6" class="ctr"><em>belum / tidak ada pengukuran</em></td><td><?= temp_badge($s['status']) ?></td></tr>
                    <?php else:
                        $note = [];
                        if ($r['source'] === 'KOREKSI_MANUAL') { $note[] = 'Koreksi manual' . ($r['correction_note'] ? ': ' . $r['correction_note'] : ''); }
                        if ($s && $s['late_flagged_at']) { $note[] = 'Diperiksa terlambat'; }
                        if ((int)$r['is_late_data'] === 1) { $note[] = 'Data dikirim terlambat'; }
                        if (!$r['sname']) { $note[] = 'Pengukuran tambahan'; } ?>
                    <tr><td class="ctr"><?= $no ?></td><td><?= $s ? e(substr($s['schedule_time'], 0, 5)) . ' <small>' . e($s['sname']) . '</small>' : '<span class="muted">tambahan</span>' ?></td><td class="nowrap"><?= e(substr($r['measured_at'], 11, 5)) ?></td>
                        <td class="num"><?= $r['final_temperature'] === null ? '?' : e(temp_num($r['final_temperature'], 2)) ?></td><td class="ctr"><?= temp_badge($r['temp_status']) ?></td>
                        <td class="num"><?= $r['final_humidity'] === null ? '?' : e(temp_num($r['final_humidity'], 2)) ?></td><td class="ctr"><?= temp_badge($r['humidity_status']) ?></td>
                        <td><?= e($r['who'] ?: '-') ?></td><td><small><?= e($note ? implode('; ', $note) : '-') ?></small></td></tr>
                    <?php endif; endforeach; ?></tbody></table><?php endif; ?>
            </section>
        <?php endforeach; ?>
        <?php endif; ?>
        <p class="rpt-note">Catatan: nilai berasal dari pembacaan alat oleh petugas (OCR di aplikasi) dan/atau koreksi manual yang tercatat beserta alasannya. Status dinilai terhadap standar alat yang berlaku saat pengukuran.</p>
        <?= print_signatures(['Dibuat oleh', 'Diperiksa oleh', 'Disetujui oleh'], ['Petugas Gudang', 'Supervisor', 'Kepala Gudang'], true) ?>
        <?= print_footer('Laporan Suhu Harian ' . fmt_date($day)) ?>
    </article><?php
});
