<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$year = (int)($_GET['year'] ?? date('Y'));
if ($year < 2000 || $year > 2100) { $year = (int)date('Y'); }
$wh  = (int)($_GET['warehouse_id'] ?? 0);
$mat = (int)($_GET['material_id'] ?? 0);
$cat = (int)($_GET['category_id'] ?? 0);

$matIds = null;
if ($mat > 0 || $cat > 0) {
    $w = ['1=1']; $p = [];
    if ($mat > 0) { $w[] = 'id = ?'; $p[] = $mat; }
    if ($cat > 0) { $w[] = 'category_id = ?'; $p[] = $cat; }
    $matIds = array_map('intval', array_column(Database::fetchAll('SELECT id FROM materials WHERE ' . implode(' AND ', $w), $p), 'id'));
}
$blocks = StockReport::year($year, ['material_ids' => $matIds, 'warehouse_id' => $wh ?: null]);
$mats = [];
foreach (Database::fetchAll('SELECT m.id, m.code, m.name, c.name AS cat, u.code AS ucode FROM materials m JOIN material_categories c ON c.id = m.category_id JOIN units u ON u.id = m.unit_id') as $m) { $mats[(int)$m['id']] = $m; }
$whs = array_column(Database::fetchAll('SELECT id, code FROM warehouses'), 'code', 'id');
$keys = array_keys($blocks);
usort($keys, function ($a, $b) use ($mats) {
    [$ma, $wa, $qa] = explode('|', $a); [$mb, $wb, $qb] = explode('|', $b);
    return [$mats[(int)$ma]['cat'], $mats[(int)$ma]['code'], (int)$wa, $qa] <=> [$mats[(int)$mb]['cat'], $mats[(int)$mb]['code'], (int)$wb, $qb];
});
$pager = new Paginator(count($keys), 8);
$pageKeys = array_slice($keys, $pager->offset(), $pager->perPage);
$years = range((int)date('Y'), max(2020, (int)date('Y') - 6));

render_page('Riwayat Stok Bulanan', 'riwayat-bulan', function () use ($year, $wh, $mat, $cat, $blocks, $pageKeys, $mats, $whs, $years, $pager, $keys) {
    $n = fn(int $v) => $v === 0 ? '<span class="muted">-</span>' : e(Qty::fmt($v));
    ?>
   <section class="card">
        <form method="get" class="filters filters-wide">
            <label class="field"><span>Tahun</span><?= html_select('year', array_combine($years, $years), $year) ?></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Kategori</span><?= html_select('category_id', array_column(Database::fetchAll('SELECT id, name FROM material_categories ORDER BY id'), 'name', 'id'), $cat, 'Semua') ?></label>
            <label class="field"><span>Bahan</span><?= html_select('material_id', opts_materials(false), $mat, 'Semua') ?></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a></div>
        </form>
        <?php if (!$pageKeys): ?>
            <div class="empty">Belum ada data stok untuk tahun <?= e((string)$year) ?><?= ($wh || $mat || $cat) ? ' dengan filter ini' : '' ?>. Data muncul setelah ada saldo awal atau transaksi pada atau sebelum tahun ini.</div>
        <?php endif; ?>
    </section>
    <?php foreach ($pageKeys as $key): [$mid, $wid, $q] = explode('|', $key); $m = $mats[(int)$mid]; ?>
        <section class="card">
            <h2 class="card-title"><?= e($m['cat']) ?> &middot; <a href="<?= e(url('admin/inventory/stok-detail.php?material_id=' . (int)$mid)) ?>"><?= e($m['code']) ?></a> — <?= e($m['name']) ?>
                &middot; Gudang <?= e($whs[(int)$wid] ?? '?') ?>  <small class="muted">(satuan <?= e($m['ucode']) ?>)</small></h2>
            <div class="table-wrap"><table class="table table-stock"><thead><tr><th>Bulan</th><th>Saldo awal</th><th>Masuk</th><th>Keluar produksi</th><th>Transfer masuk</th><th>Transfer keluar</th><th>Repacking masuk (+)</th><th>Repacking keluar (&minus;)</th><th>Penyesuaian</th><th>Saldo akhir</th></tr></thead><tbody>
            <?php foreach ($blocks[$key] as $mo => $r): ?>
                <tr><td><?= e(month_name($mo)) ?></td>
                <?php if ($r['status'] === 'NODATA'): ?><td colspan="9" class="muted">Belum ada data (sebelum saldo awal/transaksi pertama)</td>
                <?php elseif ($r['status'] === 'FUTURE'): ?><td colspan="9" class="muted">Belum berjalan</td>
                <?php else: ?><td class="num"><?= e(Qty::fmt($r['opening'])) ?></td><td class="num"><?= $n($r['in']) ?></td><td class="num"><?= $n($r['out']) ?></td><td class="num"><?= $n($r['tin']) ?></td>
                    <td class="num"><?= $n($r['tout']) ?></td><td class="num<?= $r['rin'] ? ' qty-in' : '' ?>"><?= $n($r['rin']) ?></td><td class="num<?= $r['rout'] ? ' qty-out' : '' ?>"><?= $n($r['rout']) ?></td><td class="num"><?= $n($r['adj']) ?></td><td class="num"><strong><?= e(Qty::fmt($r['closing'])) ?></strong></td>
                <?php endif; ?></tr>
            <?php endforeach; ?></tbody></table></div>
        </section>
    <?php endforeach; ?>
    <?php if ($pageKeys): ?><div class="table-foot"><span class="muted"><?= e(fmt_number(count($keys))) ?> kombinasi bahan/gudang/mutu &middot; <?= e((string)$year) ?></span><?= $pager->links() ?></div><?php endif; ?>
    <?php
});
