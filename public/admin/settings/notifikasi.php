<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

if (is_post()) {
    Csrf::require();
    if (($_POST['action'] ?? '') === 'read') { Database::execute('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND is_read = 0', [(int)($_POST['id'] ?? 0)]); }
    elseif (($_POST['action'] ?? '') === 'read_all') { Database::execute('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE is_read = 0'); Flash::add('success', 'Semua notifikasi ditandai sudah dibaca.'); }
    redirect(self_path() . '?' . http_build_query(array_intersect_key($_GET, array_flip(['show', 'type']))));
}
$show = input_str('show', 6, 'get') === 'semua' ? 'semua' : 'baru'; $type = input_str('type', 30, 'get');
$types = ['JADWAL_TERLEWAT' => 'Jadwal suhu', 'SUHU_LUAR_BATAS' => 'Suhu di luar batas', 'KELEMBAPAN_LUAR_BATAS' => 'Kelembapan di luar batas', 'STOK_MINIMUM' => 'Stok di bawah minimum', 'BACKUP' => 'Backup database',
          'STOK_TIDAK_CUKUP' => 'Stok tidak cukup', 'OPNAME_SELISIH' => 'Selisih opname', 'KONFLIK_TRANSAKSI' => 'Konflik transaksi', 'SHIFT_TIDAK_TERCAKUP' => 'Di luar shift', 'SISTEM' => 'Sistem'];
$w = ['1=1']; $p = [];
if ($show === 'baru') { $w[] = 'is_read = 0'; }
if (isset($types[$type])) { $w[] = 'type = ?'; $p[] = $type; }
$ws = implode(' AND ', $w);
$total = (int)Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE $ws", $p);
$pager = new Paginator($total, 30);
$rows = Database::fetchAll("SELECT id, type, severity, title, message, is_read, created_at FROM notifications WHERE $ws ORDER BY id DESC LIMIT " . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(), $p);
$sev = ['INFO' => 'badge-info', 'WARNING' => 'badge-waspada', 'CRITICAL' => 'badge-bahaya'];
render_page('Notifikasi', 'notifikasi', function () use ($rows, $total, $pager, $show, $type, $types, $sev) { ?>
    <section class="card"><form method="get" class="filters filters-simple">
        <label class="field"><span>Tampilkan</span><?= html_select('show', ['baru' => 'Belum dibaca', 'semua' => 'Semua'], $show) ?></label><label class="field"><span>Jenis</span><?= html_select('type', $types, $type, 'Semua') ?></label>
        <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button></div></form>
        <?php if (!$rows): ?><div class="empty"><?= $show === 'baru' ? 'Tidak ada notifikasi baru.' : 'Belum ada notifikasi.' ?></div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Waktu</th><th>Tingkat</th><th>Jenis</th><th>Pesan</th><th></th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?><tr<?= $r['is_read'] ? '' : ' style="background:#fffbeb"' ?>><td class="nowrap"><?= e(fmt_datetime($r['created_at'])) ?></td><td><span class="badge <?= e($sev[$r['severity']] ?? 'badge-gray') ?>"><?= e($r['severity']) ?></span></td>
            <td><?= e($types[$r['type']] ?? $r['type']) ?></td><td><strong><?= e($r['title']) ?></strong><br><small class="muted"><?= e($r['message']) ?></small></td>
            <td><?php if (!$r['is_read']): ?><form method="post" class="inline"><?= Csrf::field() ?><input type="hidden" name="action" value="read"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-ghost btn-sm" type="submit">Tandai dibaca</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
        <div class="table-foot"><span class="muted"><?= e(fmt_number($total)) ?> notifikasi</span><?= $pager->links() ?></div>
        <form method="post" class="cancel-box"><?= Csrf::field() ?><input type="hidden" name="action" value="read_all"><button class="btn btn-ghost" type="submit">Tandai semua dibaca</button></form><?php endif; ?></section><?php
});
