<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/temp_ui.php';
require_once APP_PATH . '/core/print_ui.php';

$year = (int)($_GET['year'] ?? date('Y')); $month = (int)($_GET['month'] ?? date('n'));
if ($year < 2000 || $year > 2100) { $year = (int)date('Y'); }
if ($month < 1 || $month > 12) { $month = (int)date('n'); }
$dev = (int)($_GET['device_id'] ?? 0); $wh = (int)($_GET['warehouse_id'] ?? 0);
$first = sprintf('%04d-%02d-01', $year, $month);
$daysIn = (int)date('t', strtotime($first));
$today = date('Y-m-d');

$dw = ['1=1']; $dp = [];
if ($dev > 0) { $dw[] = 'd.id = ?'; $dp[] = $dev; }
if ($wh > 0)  { $dw[] = 'd.warehouse_id = ?'; $dp[] = $wh; }
$dws = implode(' AND ', $dw);

// Alat aktif, atau nonaktif tetapi punya data pada bulan ini.
$devices = Database::fetchAll('SELECT d.id, d.code, d.name, w.code AS wcode, l.code AS lcode FROM temp_devices d JOIN warehouses w ON w.id = d.warehouse_id LEFT JOIN locations l ON l.id = d.location_id
    WHERE ' . $dws . ' AND (d.is_active = 1 OR EXISTS (SELECT 1 FROM temp_readings x WHERE x.device_id = d.id AND x.measured_at >= ? AND x.measured_at < DATE_ADD(?, INTERVAL 1 MONTH)))
    ORDER BY w.code, d.code', array_merge($dp, [$first . ' 00:00:00', $first]));

// Agregat per alat per hari (nilai final; NULL = belum valid tidak ikut min/maks/rata-rata).
$agg = [];
foreach (Database::fetchAll('SELECT r.device_id, DATE(r.measured_at) AS d, COUNT(*) AS n, MAX(' . temp_sev_sql('r') . ') AS sev,
        MIN(r.final_temperature) AS tmin, MAX(r.final_temperature) AS tmax, SUM(r.final_temperature) AS tsum, COUNT(r.final_temperature) AS tn,
        MIN(r.final_humidity) AS hmin, MAX(r.final_humidity) AS hmax, SUM(r.final_humidity) AS hsum, COUNT(r.final_humidity) AS hn,
        SUM(r.source = \'KOREKSI_MANUAL\') AS manual
    FROM temp_readings r JOIN temp_devices d ON d.id = r.device_id WHERE ' . $dws . ' AND r.measured_at >= ? AND r.measured_at < DATE_ADD(?, INTERVAL 1 MONTH)
    GROUP BY r.device_id, DATE(r.measured_at)', array_merge($dp, [$first . ' 00:00:00', $first])) as $r) { $agg[(int)$r['device_id']][(string)$r['d']] = $r; }
$slot = [];
foreach (Database::fetchAll('SELECT st.device_id, st.check_date AS d, COUNT(*) AS n, SUM(st.status = \'SUDAH_DIPERIKSA\') AS ok, SUM(st.status = \'TERLEWAT\') AS miss
    FROM temp_schedule_status st JOIN temp_devices d ON d.id = st.device_id WHERE ' . $dws . ' AND st.check_date >= ? AND st.check_date < DATE_ADD(?, INTERVAL 1 MONTH) GROUP BY st.device_id, st.check_date',
    array_merge($dp, [$first, $first])) as $r) { $slot[(int)$r['device_id']][(string)$r['d']] = $r; }

$whName = $wh > 0 ? (opts_warehouses(false)[$wh] ?? '') : 'Semua gudang';
$devName = $dev > 0 ? (opts_devices()[$dev] ?? '') : 'Semua alat';
$keep = array_filter(['device_id' => $dev ?: '', 'warehouse_id' => $wh ?: ''], fn($v) => $v !== '');

render_page('Riwayat Suhu Bulanan', 't-bulanan', function () use ($year, $month, $dev, $wh, $first, $daysIn, $today, $devices, $agg, $slot, $whName, $devName, $keep) {
    $title = month_name($month) . ' ' . $year;
    ?>
   <section class="card no-print">
        <form method="get" class="filters filters-wide">
            <label class="field"><span>Bulan</span><?= html_select('month', temp_month_options(), $month) ?></label>
            <label class="field"><span>Tahun</span><?= html_select('year', temp_year_options(), $year) ?></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Alat</span><?= html_select('device_id', opts_devices(), $dev, 'Semua') ?></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a>
                <button type="button" class="btn btn-primary" data-print>Cetak / Simpan PDF</button>
                <a class="btn btn-ghost" href="<?= e(url('admin/temperature/harian.php?' . http_build_query($keep + ['year' => $year, 'month' => $month]))) ?>">Data suhu harian</a></div>
        </form>
    </section>
    <article class="rpt-paper rpt-portrait">
        <?= print_letterhead('Riwayat Suhu & Kelembapan Bulanan', $title, [['Gudang', $whName], ['Alat', $devName], ['Jumlah alat', (string)count($devices)]], true) ?>
        <?php if (!$devices): ?><div class="empty">Tidak ada alat suhu yang cocok dengan filter ini.</div><?php endif; ?>
        <?php foreach ($devices as $d):
            $id = (int)$d['id']; $A = $agg[$id] ?? []; $S = $slot[$id] ?? [];
            $tot = ['n' => 0, 'tmin' => null, 'tmax' => null, 'tsum' => 0.0, 'tn' => 0, 'hmin' => null, 'hmax' => null, 'hsum' => 0.0, 'hn' => 0, 'sev' => null, 'ok' => 0, 'all' => 0, 'miss' => 0, 'manual' => 0, 'days' => 0];
            ?>
            <section class="rpt-device">
                <div class="rpt-device-head"><strong><?= e($d['code']) ?> &mdash; <?= e($d['name']) ?></strong><span><?= e($d['wcode']) ?><?= $d['lcode'] ? ' / ' . e($d['lcode']) : '' ?> &middot; <?= e($title) ?></span></div>
                <table class="table rpt-table rpt-month"><thead><tr><th rowspan="2">Tanggal</th><th rowspan="2">Hari</th><th rowspan="2">Jml<br>ukur</th><th colspan="3">Suhu (°C)</th><th colspan="3">Kelembapan (% RH)</th><th rowspan="2">Status<br>terburuk</th><th colspan="2">Jadwal</th><th rowspan="2">Koreksi<br>manual</th></tr>
                    <tr><th>Min</th><th>Maks</th><th>Rata²</th><th>Min</th><th>Maks</th><th>Rata²</th><th>Terpenuhi</th><th>Terlewat</th></tr></thead><tbody>
                <?php for ($i = 1; $i <= $daysIn; $i++):
                    $ds = sprintf('%04d-%02d-%02d', $year, $month, $i); $a = $A[$ds] ?? null; $s = $S[$ds] ?? null; $future = $ds > $today;
                    $dowN = (int)date('N', strtotime($ds));
                    if ($a) {
                        $tot['days']++; $tot['n'] += (int)$a['n']; $tot['manual'] += (int)$a['manual']; $tot['tsum'] += (float)$a['tsum']; $tot['tn'] += (int)$a['tn']; $tot['hsum'] += (float)$a['hsum']; $tot['hn'] += (int)$a['hn'];
                        if ($a['tmin'] !== null) { $tot['tmin'] = $tot['tmin'] === null ? (float)$a['tmin'] : min($tot['tmin'], (float)$a['tmin']); $tot['tmax'] = $tot['tmax'] === null ? (float)$a['tmax'] : max($tot['tmax'], (float)$a['tmax']); }
                        if ($a['hmin'] !== null) { $tot['hmin'] = $tot['hmin'] === null ? (float)$a['hmin'] : min($tot['hmin'], (float)$a['hmin']); $tot['hmax'] = $tot['hmax'] === null ? (float)$a['hmax'] : max($tot['hmax'], (float)$a['hmax']); }
                        $tot['sev'] = max($tot['sev'] ?? 0, (int)$a['sev']);
                    }
                    if ($s) { $tot['ok'] += (int)$s['ok']; $tot['all'] += (int)$s['n']; $tot['miss'] += (int)$s['miss']; }
                    $link = url('admin/temperature/harian.php?' . http_build_query($keep + ['date' => $ds]));
                    ?>
                    <tr class="<?= $dowN === 7 ? 'rpt-sun ' : '' ?><?= $future ? 'rpt-future' : '' ?>">
                        <td class="ctr"><a href="<?= e($link) ?>"><strong><?= $i ?></strong></a></td><td class="ctr"><?= e(day_name($dowN)) ?></td>
                        <?php if ($a): ?>
                        <td class="num"><?= e((string)$a['n']) ?></td>
                        <td class="num"><?= e(temp_num($a['tmin'])) ?></td><td class="num"><?= e(temp_num($a['tmax'])) ?></td><td class="num"><?= $a['tn'] > 0 ? e(temp_num((float)$a['tsum'] / (int)$a['tn'])) : '-' ?></td>
                        <td class="num"><?= e(temp_num($a['hmin'])) ?></td><td class="num"><?= e(temp_num($a['hmax'])) ?></td><td class="num"><?= $a['hn'] > 0 ? e(temp_num((float)$a['hsum'] / (int)$a['hn'])) : '-' ?></td>
                        <td class="ctr"><?= temp_badge(temp_sev_label((int)$a['sev'])) ?></td>
                        <?php else: ?>
                        <td class="num muted">-</td><td colspan="6" class="ctr muted"><?= $future ? '' : 'tidak ada pengukuran' ?></td><td class="ctr muted">-</td>
                        <?php endif; ?>
                        <td class="num"><?= $s ? e($s['ok'] . ' / ' . $s['n']) : '<span class="muted">-</span>' ?></td>
                        <td class="num"><?= $s && (int)$s['miss'] > 0 ? '<strong class="txt-bad">' . e((string)$s['miss']) . '</strong>' : '<span class="muted">' . ($s ? '0' : '-') . '</span>' ?></td>
                        <td class="num"><?= $a && (int)$a['manual'] > 0 ? e((string)$a['manual']) : '<span class="muted">-</span>' ?></td>
                    </tr>
                <?php endfor; ?></tbody>
                <tfoot><tr><td colspan="2" class="ctr"><strong>Total bulan</strong></td><td class="num"><?= e((string)$tot['n']) ?></td>
                    <td class="num"><?= e(temp_num($tot['tmin'])) ?></td><td class="num"><?= e(temp_num($tot['tmax'])) ?></td><td class="num"><?= $tot['tn'] > 0 ? e(temp_num($tot['tsum'] / $tot['tn'])) : '-' ?></td>
                    <td class="num"><?= e(temp_num($tot['hmin'])) ?></td><td class="num"><?= e(temp_num($tot['hmax'])) ?></td><td class="num"><?= $tot['hn'] > 0 ? e(temp_num($tot['hsum'] / $tot['hn'])) : '-' ?></td>
                    <td class="ctr"><?= $tot['sev'] === null ? '-' : temp_badge(temp_sev_label((int)$tot['sev'])) ?></td><td class="num"><?= e($tot['ok'] . ' / ' . $tot['all']) ?></td><td class="num"><?= e((string)$tot['miss']) ?></td><td class="num"><?= e((string)$tot['manual']) ?></td></tr></tfoot></table>
                <p class="rpt-note"><?= e((string)$tot['days']) ?> dari <?= e((string)$daysIn) ?> hari memiliki pengukuran.</p>
            </section>
        <?php endforeach; ?>
        <?= print_signatures(['Dibuat oleh', 'Diperiksa oleh', 'Disetujui oleh'], ['Petugas Gudang', 'Supervisor', 'Kepala Gudang'], true) ?>
        <?= print_footer('Riwayat Suhu Bulanan ' . $title) ?>
    </article><?php
});
