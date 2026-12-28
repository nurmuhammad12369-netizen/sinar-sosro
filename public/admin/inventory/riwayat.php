<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$from = valid_date(input_str('from', 10, 'get')) ?: date('Y-m-01');
$to   = valid_date(input_str('to', 10, 'get')) ?: date('Y-m-d');
$mat  = (int)($_GET['material_id'] ?? 0);
$sup  = (int)($_GET['supplier_id'] ?? 0);
$wh   = (int)($_GET['warehouse_id'] ?? 0);
$type = input_str('type', 20, 'get');
$sh   = input_str('shift', 4, 'get');
$q    = input_str('q', 60, 'get');

$where = ['m.effective_date >= ?', 'm.effective_date <= ?'];
$p = [$from, $to];
if ($mat > 0) { $where[] = 'm.material_id = ?'; $p[] = $mat; }
if ($sup > 0) { $where[] = 'm.supplier_id = ?'; $p[] = $sup; }
if ($wh > 0)  { $where[] = 'm.warehouse_id = ?'; $p[] = $wh; }
if (isset(MOVEMENT_LABELS[$type])) { $where[] = 'm.movement_type = ?'; $p[] = $type; }
if (in_array($sh, ['1', '2', '3'], true)) { $where[] = 'sh.shift_no = ?'; $p[] = (int)$sh; } elseif ($sh === 'none') { $where[] = "m.shift_id IS NULL AND m.movement_type = 'ISSUE'"; }
if ($q !== '') { $where[] = DOC_NO_EXPR . ' LIKE ?'; $p[] = '%' . addcslashes($q, '%_\\') . '%'; }
$ws = implode(' AND ', $where);
$base = ' FROM stock_movements m ' . DOC_NO_JOINS . ' JOIN materials mt ON mt.id = m.material_id JOIN units u ON u.id = m.unit_id LEFT JOIN suppliers s ON s.id = m.supplier_id
         JOIN warehouses w ON w.id = m.warehouse_id LEFT JOIN locations l ON l.id = m.location_id LEFT JOIN shifts sh ON sh.id = m.shift_id
         LEFT JOIN admins a ON a.id = m.admin_id LEFT JOIN api_users au ON au.id = m.api_user_id WHERE ' . $ws;
$total = (int)Database::fetchValue('SELECT COUNT(*)' . $base, $p);
$pager = new Paginator($total, 50);
$rows = Database::fetchAll('SELECT m.id, m.movement_type, m.qty_signed, m.balance_after, m.occurred_at, m.ref_type, m.ref_id, m.quality_status, ' . DOC_NO_EXPR . ' AS doc_no,
        mt.id AS mid, mt.code AS mcode, mt.name AS mname, u.code AS ucode, s.name AS sname, w.code AS wcode, l.code AS lcode, sh.name AS shift_name, COALESCE(a.full_name, au.full_name) AS who'
    . $base . ' ORDER BY m.id DESC LIMIT ' . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(), $p);
$types = array_map(fn($v) => $v[0], MOVEMENT_LABELS);

render_page('Riwayat Transaksi Stok', 'riwayat', function () use ($rows, $total, $pager, $from, $to, $mat, $sup, $wh, $type, $sh, $q, $types) {
    ?>
 <section class="card">
        <form method="get" class="filters filters-wide">
            <label class="field"><span>Dari tanggal</span><input type="date" name="from" value="<?= e($from) ?>"></label>
            <label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($to) ?>"></label>
            <label class="field"><span>Bahan</span><?= html_select('material_id', opts_materials(false), $mat, 'Semua') ?></label>
            <label class="field"><span>Supplier/PT</span><?= html_select('supplier_id', opts_suppliers(false), $sup, 'Semua') ?></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Jenis</span><?= html_select('type', $types, $type, 'Semua') ?></label>
            <label class="field"><span>Shift</span><?= html_select('shift', ['1' => 'Shift 1', '2' => 'Shift 2', '3' => 'Shift 3', 'none' => 'Keluar di luar shift'], $sh, 'Semua') ?></label>
            <label class="field"><span>No. dokumen</span><input type="search" name="q" value="<?= e($q) ?>" placeholder="mis. RC-202610"></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a></div>
        </form>
        <?php if (!$rows): ?>
            <div class="empty">Tidak ada transaksi pada filter ini.</div>
        <?php else: ?>
            <div class="table-wrap"><table class="table"><thead><tr><th>Waktu</th><th>Jenis</th><th>Dokumen</th><th>Bahan</th><th>Supplier</th><th>Gudang / lokasi</th><th>Shift</th><th>Jumlah</th><th>Saldo setelah</th><th>Petugas</th></tr></thead><tbody>
            <?php foreach ($rows as $x): $q2 = Qty::milli($x['qty_signed']); ?>
                <tr><td class="nowrap"><?= e(fmt_datetime($x['occurred_at'])) ?></td><td><?= movement_badge($x['movement_type']) ?></td><td><?= doc_link($x['ref_type'], $x['ref_id'], $x['doc_no']) ?></td>
                    <td><a href="<?= e(url('admin/inventory/stok-detail.php?material_id=' . (int)$x['mid'])) ?>"><strong><?= e($x['mcode']) ?></strong></a><br><small class="muted"><?= e($x['mname']) ?></small></td>
                    <td><?= e($x['sname'] ?: '-') ?></td><td><?= e($x['wcode'] . ($x['lcode'] ? ' · ' . $x['lcode'] : '')) ?><?= $x['quality_status'] === 'RUSAK' ? ' <span class="badge badge-bahaya">RUSAK</span>' : '' ?></td>
                    <td><?= e($x['shift_name'] ?: '-') ?></td>
                    <td class="num nowrap <?= $q2 < 0 ? 'qty-out' : 'qty-in' ?>"><?= $q2 > 0 ? '+' : '' ?><?= e(Qty::fmt($q2)) ?> <?= e($x['ucode']) ?></td>
                    <td class="num"><?= e(Qty::fmt(Qty::milli($x['balance_after']))) ?></td><td><?= e($x['who'] ?: '-') ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
            <div class="table-foot"><span class="muted"><?= e(fmt_number($total)) ?> transaksi</span><?= $pager->links() ?></div>
        <?php endif; ?>
    </section>
    <?php
});
