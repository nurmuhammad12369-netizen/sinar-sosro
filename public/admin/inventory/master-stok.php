<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

// Periode: default HARI INI (bulan berjalan). Tanggal bisa diklik/dipilih manual; ?date=all = semua hari dalam bulan.
[$year, $month, $day] = temp_resolve_period();
$wh   = (int)($_GET['warehouse_id'] ?? 0);
$mat  = (int)($_GET['material_id'] ?? 0);
$cat  = (int)($_GET['category_id'] ?? 0);
$sup  = (int)($_GET['supplier_id'] ?? 0);
$unit = (int)($_GET['unit_id'] ?? 0);
$sort = ($_GET['sort'] ?? 'date') === 'material' ? 'material' : 'date';   // date = urut tanggal lalu bahan; material = urut bahan lalu tanggal

// Bahan yang lolos filter bahan/kategori/satuan (null = semua).
$matIds = null;
if ($mat > 0 || $cat > 0 || $unit > 0) {
    $w = ['1=1']; $p = [];
    if ($mat > 0)  { $w[] = 'id = ?'; $p[] = $mat; }
    if ($cat > 0)  { $w[] = 'category_id = ?'; $p[] = $cat; }
    if ($unit > 0) { $w[] = 'unit_id = ?'; $p[] = $unit; }
    $matIds = array_map('intval', array_column(Database::fetchAll('SELECT id FROM materials WHERE ' . implode(' AND ', $w), $p), 'id'));
}
$rows = StockReport::month($year, $month, ['material_ids' => $matIds, 'warehouse_id' => $wh ?: null, 'supplier_id' => $sup ?: null]);
// Penanda strip tanggal: hari yang punya pergerakan (masuk/keluar/transfer/penyesuaian), dihitung sebelum filter tanggal.
$marks = [];
foreach ($rows as $r) {
    if ($r['in'] || $r['out'] || $r['tin'] || $r['tout'] || $r['adj'] || $r['rin'] || $r['rout']) {
        $marks[$r['date']] = ['n' => ($marks[$r['date']]['n'] ?? 0) + 1, 'sev' => 0];
    }
}
if ($day !== '') {
    $rows = array_values(array_filter($rows, fn($r) => $r['date'] === $day));
}

$mats = [];
foreach (Database::fetchAll('SELECT m.id, m.code, m.name, m.category_id, m.min_stock, m.max_stock, c.name AS cat, u.code AS ucode FROM materials m JOIN material_categories c ON c.id = m.category_id JOIN units u ON u.id = m.unit_id') as $m) {
    $mats[(int)$m['id']] = $m;
}
$whs = array_column(Database::fetchAll('SELECT id, code FROM warehouses'), 'code', 'id');
usort($rows, function ($a, $b) use ($mats, $sort) {
    $ka = [$mats[$a['material_id']]['category_id'], $mats[$a['material_id']]['code'], $a['warehouse_id']];
    $kb = [$mats[$b['material_id']]['category_id'], $mats[$b['material_id']]['code'], $b['warehouse_id']];
    return $sort === 'date' ? array_merge([$a['date']], $ka) <=> array_merge([$b['date']], $kb) : array_merge($ka, [$a['date']]) <=> array_merge($kb, [$b['date']]);
});
$total = count($rows);
$pager = new Paginator($total, 62);
$page  = array_slice($rows, $pager->offset(), $pager->perPage);
$showNone = (bool)array_filter($rows, fn($r) => $r['none'] !== 0);

$nLow = 0; $nHigh = 0; $matSeen = [];
foreach ($rows as $r) {
    $m = $mats[$r['material_id']]; $matSeen[$r['material_id']] = true;
    if ($m['min_stock'] !== null && $r['closing'] < Qty::milli($m['min_stock'])) { $nLow++; }
    elseif ($m['max_stock'] !== null && $r['closing'] > Qty::milli($m['max_stock'])) { $nHigh++; }
}
$nMat = count($matSeen);
$years = range((int)date('Y'), max(2020, (int)date('Y') - 5));
$months = [];
for ($i = 1; $i <= 12; $i++) { $months[$i] = month_name($i); }

render_page('Master Stok Harian', 'master-stok', function () use ($nLow, $nHigh, $nMat, $marks, $year, $month, $wh, $mat, $cat, $sup, $unit, $sort, $day, $page, $total, $pager, $mats, $whs, $years, $months, $showNone) {
    $n = fn(int $v) => $v === 0 ? '<span class="muted">-</span>' : e(Qty::fmt($v));
    ?>
        <section class="card">
        <form method="get" class="filters filters-wide">
            <label class="field"><span>Bulan</span><?= html_select('month', $months, $month) ?></label>
            <label class="field"><span>Tahun</span><?= html_select('year', array_combine($years, $years), $year) ?></label>
            <label class="field"><span>Tanggal (pilih manual)</span><input type="date" name="date" value="<?= e($day) ?>" title="Kosongkan lalu klik Semua untuk melihat sebulan penuh"></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Kategori</span><?= html_select('category_id', array_column(Database::fetchAll('SELECT id, name FROM material_categories ORDER BY id'), 'name', 'id'), $cat, 'Semua') ?></label>
            <label class="field"><span>Bahan</span><?= html_select('material_id', opts_materials(false), $mat, 'Semua') ?></label>
            <label class="field"><span>Supplier/PT</span><?= html_select('supplier_id', opts_suppliers(false), $sup, 'Semua') ?></label>
            <label class="field"><span>Satuan</span><?= html_select('unit_id', array_column(Database::fetchAll('SELECT id, code FROM units ORDER BY code'), 'code', 'id'), $unit, 'Semua') ?></label>
            <label class="field"><span>Urutkan</span><?= html_select('sort', ['date' => 'Tanggal, lalu bahan', 'material' => 'Bahan, lalu tanggal'], $sort) ?></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset (hari ini)</a></div>
        </form>
        <?php /* strip tanggal: class stock-day-strip (sama dengan Data Suhu Harian) */ ?>
        <?= temp_day_strip($year, $month, $day, $marks, true, 'stock') ?>
        <h2 class="card-title">Stok <?= $day !== '' ? e(fmt_date($day)) : 'semua hari &mdash; ' . e(month_name($month) . ' ' . $year) ?></h2>
        <div class="status-grid status-grid-sm">
            <div class="stat"><span class="stat-label">Baris stok</span><strong class="stat-value"><?= e(fmt_number($total)) ?></strong></div>
            <div class="stat"><span class="stat-label">Jenis bahan</span><strong class="stat-value"><?= e(fmt_number($nMat)) ?></strong></div>
            <div class="stat <?= $nLow ? 'bad' : 'ok' ?>"><span class="stat-label">Stok rendah</span><strong class="stat-value"><?= e(fmt_number($nLow)) ?></strong></div>
            <div class="stat <?= $nHigh ? 'warn' : 'ok' ?>"><span class="stat-label">Stok berlebih</span><strong class="stat-value"><?= e(fmt_number($nHigh)) ?></strong></div>
        </div>
        <?php if (!$page): ?>
            <div class="empty">Belum ada data stok untuk <?= e(month_name($month) . ' ' . $year) ?><?= ($wh || $mat || $cat || $sup || $unit || $day) ? ' dengan filter ini' : '' ?>.
                Data muncul setelah ada saldo awal atau transaksi pada atau sebelum periode ini.</div>
        <?php else: ?>
            <?php $showDate = ($day === ''); ?>
            <div class="table-wrap ms-wrap"><table class="table table-stock ms-table">
                <thead>
                    <tr><th rowspan="2" class="ms-c1">Kode</th><th rowspan="2" class="ms-c2">Bahan</th><th rowspan="2">Gudang</th><?php if ($showDate): ?><th rowspan="2">Tanggal</th><?php endif; ?>
                        <th rowspan="2" class="ms-grp-open">Saldo awal</th><th rowspan="2" class="ms-grp-in">Masuk</th>
                        <th colspan="<?= $showNone ? 5 : 4 ?>" class="ms-grp-out">Keluar ke produksi</th><th colspan="2" class="ms-grp-tr">Transfer</th><th colspan="2" class="ms-grp-tr">Repacking</th><th rowspan="2">Penyesuaian</th>
                        <th rowspan="2" class="ms-grp-close">Saldo akhir</th><th rowspan="2">Satuan</th><th colspan="2">Batas stok</th><th rowspan="2">Keterangan</th></tr>
                    <tr><th class="ms-sub">Shift 1</th><th class="ms-sub">Shift 2</th><th class="ms-sub">Shift 3</th><?php if ($showNone): ?><th class="ms-sub">Luar shift</th><?php endif; ?><th class="ms-sub">Total</th>
                        <th class="ms-sub">Masuk</th><th class="ms-sub">Keluar</th><th class="ms-sub">Bertambah (+)</th><th class="ms-sub">Berkurang (&minus;)</th><th class="ms-sub">Min</th><th class="ms-sub">Maks</th></tr>
                </thead>
                <tbody>
                <?php $lastCat = null; $cols = 17 + ($showNone ? 1 : 0) + ($showDate ? 1 : 0);
                foreach ($page as $r):
                    $m = $mats[$r['material_id']];
                    $grp = ($sort === 'date' && $showDate) ? fmt_date($r['date'], true) : $m['cat'];
                    if ($lastCat !== $grp): $lastCat = $grp; ?>
                        <tr class="group-row"><td colspan="<?= $cols ?>"><?= e($grp) ?></td></tr>
                    <?php endif;
                    $link = url('admin/inventory/stok-detail.php?material_id=' . $r['material_id'] . '&date=' . $r['date'] . '&warehouse_id=' . $r['warehouse_id']);
                    $low = $m['min_stock'] !== null && $r['closing'] < Qty::milli($m['min_stock']);
                    $high = !$low && $m['max_stock'] !== null && $r['closing'] > Qty::milli($m['max_stock']); ?>
                    <tr class="<?= $low ? 'ms-low' : ($high ? 'ms-high' : '') ?>">
                        <td class="ms-c1"><code><?= e($m['code']) ?></code></td>
                        <td class="ms-c2"><?= material_icon((string)$m['name'], (string)($m['cat'] ?? '')) ?> <a href="<?= e($link) ?>"><?= e($m['name']) ?></a></td>
                        <td><?= e($whs[$r['warehouse_id']] ?? '?') ?></td>
                        <?php if ($showDate): ?><td class="nowrap"><?= e(fmt_date($r['date'], true)) ?></td><?php endif; ?>
                        <td class="num ms-open"><?= e(Qty::fmt($r['opening'])) ?></td>
                        <td class="num<?= $r['in'] ? ' qty-in' : '' ?>"><?= $n($r['in']) ?></td>
                        <td class="num"><?= $n($r['s1']) ?></td><td class="num"><?= $n($r['s2']) ?></td><td class="num"><?= $n($r['s3']) ?></td>
                        <?php if ($showNone): ?><td class="num"><?= $n($r['none']) ?></td><?php endif; ?>
                        <td class="num<?= $r['out'] ? ' qty-out' : '' ?>"><?= $n($r['out']) ?></td>
                        <td class="num"><?= $n($r['tin']) ?></td><td class="num"><?= $n($r['tout']) ?></td>
                        <td class="num<?= $r['rin'] ? ' qty-in' : '' ?>"><?= $n($r['rin']) ?></td><td class="num<?= $r['rout'] ? ' qty-out' : '' ?>"><?= $n($r['rout']) ?></td><td class="num"><?= $n($r['adj']) ?></td>
                        <td class="num ms-close"><a href="<?= e($link) ?>"><strong><?= e(Qty::fmt($r['closing'])) ?></strong></a></td><td class="ctr"><?= e($m['ucode']) ?></td>
                        <td class="num"><?= $m['min_stock'] === null ? '<span class="muted">-</span>' : e(Qty::fmt(Qty::milli($m['min_stock']))) ?></td>
                        <td class="num"><?= $m['max_stock'] === null ? '<span class="muted">-</span>' : e(Qty::fmt(Qty::milli($m['max_stock']))) ?></td>
                        <td class="nowrap"><?php if ($low): ?><span class="badge badge-bahaya">Stok rendah</span><?php elseif ($high): ?><span class="badge badge-bahaya">Stok berlebih</span><?php elseif ($m['min_stock'] !== null || $m['max_stock'] !== null): ?><span class="badge badge-sukses">Standard</span><?php else: ?><span class="muted">Batas belum diatur</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody></table></div>
            <div class="table-foot"><span class="muted"><?= e(fmt_number($total)) ?> baris &middot; <?= e(month_name($month) . ' ' . $year) ?></span><?= $pager->links() ?></div>
        <?php endif; ?>
    </section>
    <?php
});
