<?php
declare(strict_types=1);
require_once dirname(dirname(__DIR__)) . '/app/middleware/admin_guard.php';

$type = (($_GET['type'] ?? '') === 'device') ? 'device' : 'material';
$all  = isset($_GET['all']);
$ids  = [];
foreach (explode(',', (string)($_GET['ids'] ?? '')) as $p) {
    $i = (int)$p;
    if ($i > 0) {
        $ids[$i] = $i;
    }
}
$ids = array_slice(array_values($ids), 0, 500);
$back = $type === 'device' ? 'admin/master-data/alat-suhu.php' : 'admin/master-data/bahan.php';

if (!$all && !$ids) {
    Flash::add('error', 'Pilih item yang akan dicetak labelnya.');
    redirect($back);
}

if ($type === 'material') {
    $base = 'SELECT t.id, t.code, t.name, t.qr_code, t.is_active, mc.name AS meta1, u.code AS meta2
             FROM materials t JOIN material_categories mc ON mc.id = t.category_id JOIN units u ON u.id = t.unit_id';
} else {
    $base = 'SELECT t.id, t.code, t.name, t.qr_code, t.is_active, w.code AS meta1, l.code AS meta2
             FROM temp_devices t JOIN warehouses w ON w.id = t.warehouse_id LEFT JOIN locations l ON l.id = t.location_id';
}
if ($all) {
    $rows = Database::fetchAll($base . ' WHERE t.is_active = 1 ORDER BY t.code LIMIT 500');
} else {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $rows = Database::fetchAll($base . " WHERE t.id IN ($in) ORDER BY t.code", $ids);
}

$title = $type === 'device' ? 'QR / Label Alat Suhu' : 'QR / Label Bahan';
render_page($title, $type === 'device' ? 'm-alat' : 'm-bahan', function () use ($rows, $type, $back, $all) {
    ?>
    <div class="toolbar no-print">
        <button type="button" class="btn btn-primary" data-print>Cetak</button>
        <a class="btn btn-ghost" href="<?= e(url($back)) ?>">Kembali</a>
        <span class="muted"><?= e(fmt_number(count($rows))) ?> label<?= $all ? ' (semua yang aktif, maks. 500)' : '' ?>. Cetak dengan ukuran 100% (tanpa "fit to page") agar QR tajam.</span>
    </div>
    <?php if (!$rows): ?>
        <div class="empty">Tidak ada data untuk dicetak.</div>
    <?php else: ?>
        <section class="label-sheet">
        <?php foreach ($rows as $r):
            $meta = $type === 'device'
                ? 'Gudang ' . $r['meta1'] . ($r['meta2'] ? ' · ' . $r['meta2'] : '')
                : $r['meta1'] . ' · satuan ' . $r['meta2'];
            ?>
            <div class="qr-label">
                <div class="qr-box" data-qr="<?= e($r['qr_code']) ?>"></div>
                <div class="ql-text">
                    <div class="ql-code"><?= e($r['code']) ?></div>
                    <div class="ql-name"><?= e($r['name']) ?></div>
                    <div class="ql-meta"><?= e($meta) ?></div>
                    <div class="ql-meta"><code><?= e($r['qr_code']) ?></code></div>
                    <?php if (!(int)$r['is_active']): ?><div class="ql-meta"><span class="badge badge-gray">Nonaktif</span></div><?php endif; ?>
                    <div class="ql-actions"><button type="button" class="btn btn-ghost btn-sm" data-download
                        data-qr="<?= e($r['qr_code']) ?>" data-code="<?= e($r['code']) ?>" data-name="<?= e($r['name']) ?>"
                        data-meta="<?= e($meta) ?>" data-file="<?= e($r['qr_code']) ?>.png">Unduh PNG</button></div>
                </div>
            </div>
        <?php endforeach; ?>
        </section>
    <?php endif;
}, ['vendor/qrcode/qrcode.js', 'js/qr-label.js']);
