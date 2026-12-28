<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/temp_ui.php';

if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'ack') {
        $n = Database::execute('UPDATE temp_alarms SET acknowledged_at = NOW(), acknowledged_by_admin_id = ? WHERE id = ? AND acknowledged_at IS NULL', [(int)$ADMIN['id'], (int)($_POST['id'] ?? 0)]);
        if ($n > 0) { Audit::log('TEMP_ALARM_ACK', 'temp_alarms', (int)$_POST['id'], 'Alarm suhu diakui'); Flash::add('success', 'Alarm diakui.'); }
    } elseif ($act === 'ack_all') {
        $n = Database::execute('UPDATE temp_alarms SET acknowledged_at = NOW(), acknowledged_by_admin_id = ? WHERE acknowledged_at IS NULL', [(int)$ADMIN['id']]);
        Audit::log('TEMP_ALARM_ACK_ALL', 'temp_alarms', null, $n . ' alarm suhu diakui sekaligus');
        Flash::add('success', $n . ' alarm diakui.');
    }
    redirect(self_path() . '?' . http_build_query(array_intersect_key($_GET, array_flip(['from', 'to', 'level', 'kind', 'ack', 'device_id']))));
}
[$from, $to] = temp_date_range(input_str('from', 10, 'get'), input_str('to', 10, 'get'), date('Y-m-01'), date('Y-m-d'));
$lv = input_str('level', 10, 'get'); $kind = input_str('kind', 12, 'get'); $ack = input_str('ack', 6, 'get'); $dev = (int)($_GET['device_id'] ?? 0);
$w = ['a.occurred_at >= ?', 'a.occurred_at < DATE_ADD(?, INTERVAL 1 DAY)']; $p = [$from . ' 00:00:00', $to];
if (in_array($lv, ['WASPADA', 'BAHAYA'], true)) { $w[] = 'a.level = ?'; $p[] = $lv; }
if (in_array($kind, ['SUHU', 'KELEMBAPAN'], true)) { $w[] = 'a.kind = ?'; $p[] = $kind; }
if ($ack === 'belum') { $w[] = 'a.acknowledged_at IS NULL'; } elseif ($ack === 'sudah') { $w[] = 'a.acknowledged_at IS NOT NULL'; }
if ($dev > 0) { $w[] = 'a.device_id = ?'; $p[] = $dev; }
$ws = implode(' AND ', $w);
$total = (int)Database::fetchValue("SELECT COUNT(*) FROM temp_alarms a WHERE $ws", $p);
$pager = new Paginator($total, 50);
$rows = Database::fetchAll("SELECT a.id, a.kind, a.level, a.value, a.threshold, a.occurred_at, a.acknowledged_at, d.code AS dcode, d.name AS dname, ad.full_name AS ackby FROM temp_alarms a
    JOIN temp_devices d ON d.id = a.device_id LEFT JOIN admins ad ON ad.id = a.acknowledged_by_admin_id WHERE $ws ORDER BY a.occurred_at DESC, a.id DESC LIMIT " . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(), $p);
$perDay = Database::fetchAll("SELECT SUBSTR(CAST(a.occurred_at AS CHAR), 1, 10) AS d, SUM(CASE WHEN a.level = 'WASPADA' THEN 1 ELSE 0 END) AS waspada, SUM(CASE WHEN a.level = 'BAHAYA' THEN 1 ELSE 0 END) AS bahaya
    FROM temp_alarms a WHERE $ws GROUP BY SUBSTR(CAST(a.occurred_at AS CHAR), 1, 10) ORDER BY 1 DESC LIMIT 31", $p);
$perMonth = Database::fetchAll("SELECT SUBSTR(CAST(occurred_at AS CHAR), 1, 7) AS m, SUM(CASE WHEN level = 'WASPADA' THEN 1 ELSE 0 END) AS waspada, SUM(CASE WHEN level = 'BAHAYA' THEN 1 ELSE 0 END) AS bahaya
    FROM temp_alarms WHERE occurred_at >= ? GROUP BY SUBSTR(CAST(occurred_at AS CHAR), 1, 7) ORDER BY 1 DESC LIMIT 12", [date('Y-m-01', strtotime('-11 months'))]);

render_page('Alarm Suhu & Kelembapan', 't-alarm', function () use ($rows, $total, $pager, $perDay, $perMonth, $from, $to, $lv, $kind, $ack, $dev) { ?>
    <section class="card"><form method="get" class="filters filters-wide">
        <label class="field"><span>Dari</span><input type="date" name="from" value="<?= e($from) ?>"></label><label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($to) ?>"></label>
        <label class="field"><span>Alat</span><?= html_select('device_id', opts_devices(), $dev, 'Semua') ?></label><label class="field"><span>Tingkat</span><?= html_select('level', ['WASPADA' => 'WASPADA', 'BAHAYA' => 'BAHAYA'], $lv, 'Semua') ?></label>
        <label class="field"><span>Jenis</span><?= html_select('kind', ['SUHU' => 'Suhu', 'KELEMBAPAN' => 'Kelembapan'], $kind, 'Semua') ?></label><label class="field"><span>Pengakuan</span><?= html_select('ack', ['belum' => 'Belum diakui', 'sudah' => 'Sudah diakui'], $ack, 'Semua') ?></label>
        <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a></div></form>
        <?php if (!$rows): ?><div class="empty">Tidak ada alarm pada filter ini.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Waktu</th><th>Alat</th><th>Jenis</th><th>Tingkat</th><th>Nilai</th><th>Batas</th><th>Pengakuan</th></tr></thead><tbody>
        <?php foreach ($rows as $r): $u = $r['kind'] === 'SUHU' ? '°C' : '% RH'; ?><tr><td class="nowrap"><?= e(fmt_datetime($r['occurred_at'])) ?></td><td><strong><?= e($r['dcode']) ?></strong> <small class="muted"><?= e($r['dname']) ?></small></td>
            <td><?= e($r['kind'] === 'SUHU' ? 'Suhu' : 'Kelembapan') ?></td><td><?= temp_badge($r['level']) ?></td><td class="num"><?= temp_val($r['value'], $u) ?></td><td class="num"><?= temp_val($r['threshold'], $u) ?></td>
            <td><?php if ($r['acknowledged_at']): ?><small class="muted"><?= e(fmt_datetime($r['acknowledged_at'])) ?> oleh <?= e($r['ackby'] ?: '-') ?></small><?php else: ?>
                <form method="post" class="inline"><?= Csrf::field() ?><input type="hidden" name="action" value="ack"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-ghost btn-sm" type="submit">Akui</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
        <div class="table-foot"><span class="muted"><?= e(fmt_number($total)) ?> alarm</span><?= $pager->links() ?></div>
        <form method="post" class="cancel-box" data-confirm="Akui SEMUA alarm yang belum diakui (bukan hanya yang tampil)?"><?= Csrf::field() ?><input type="hidden" name="action" value="ack_all"><button class="btn btn-ghost" type="submit">Akui semua alarm yang belum diakui</button></form><?php endif; ?></section>
    <div class="grid-2"><section class="card"><h2 class="card-title">Rekap per hari (sesuai filter)</h2>
        <?php if (!$perDay): ?><div class="empty">Tidak ada alarm.</div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Tanggal</th><th>WASPADA</th><th>BAHAYA</th></tr></thead><tbody>
        <?php foreach ($perDay as $d): ?><tr><td><?= e(fmt_date($d['d'])) ?></td><td><?= e(fmt_number($d['waspada'])) ?></td><td><?= e(fmt_number($d['bahaya'])) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <section class="card"><h2 class="card-title">Rekap per bulan (12 bulan terakhir)</h2>
        <?php if (!$perMonth): ?><div class="empty">Tidak ada alarm.</div><?php else: ?><div class="table-wrap"><table class="table"><thead><tr><th>Bulan</th><th>WASPADA</th><th>BAHAYA</th></tr></thead><tbody>
        <?php foreach ($perMonth as $m): [$yy, $mm] = explode('-', $m['m']); ?><tr><td><?= e(month_name((int)$mm) . ' ' . $yy) ?></td><td><?= e(fmt_number($m['waspada'])) ?></td><td><?= e(fmt_number($m['bahaya'])) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section></div><?php
});
