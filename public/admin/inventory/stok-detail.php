<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$matId = (int)($_GET['material_id'] ?? 0);
$date  = valid_date(input_str('date', 10, 'get')) ?: date('Y-m-d');
$wh    = (int)($_GET['warehouse_id'] ?? 0);
$sup   = (int)($_GET['supplier_id'] ?? 0);
$type  = (int)($_GET['container_type_id'] ?? 0);
$status = strtoupper((string)($_GET['status'] ?? ''));
$search = trim(substr((string)($_GET['q'] ?? ''), 0, 80));
$m = Database::fetchOne('SELECT m.*, c.name AS cat, u.code AS ucode, ct.name AS ctname FROM materials m JOIN material_categories c ON c.id = m.category_id JOIN units u ON u.id = m.unit_id
                         LEFT JOIN container_types ct ON ct.id = m.container_type_id WHERE m.id = ?', [$matId]);
if (!$m) {
    Flash::add('error', 'Bahan tidak ditemukan.');
    redirect('admin/inventory/master-stok.php');
}
$whSql = $wh > 0 ? ' AND m.warehouse_id = ?' : '';
$p = $wh > 0 ? [$matId, $date, $wh] : [$matId, $date];
$balSql = $whSql; $bp = $p;
if ($sup > 0) { $balSql .= ' AND m.supplier_id = ?'; $bp[] = $sup; }

// Saldo per supplier/gudang/lokasi/mutu pada akhir tanggal (dari ledger).
$balances = Database::fetchAll("SELECT x.*, s.name AS sname, w.code AS wcode, l.code AS lcode FROM (
        SELECT m.supplier_id, m.warehouse_id, m.location_id, m.quality_status, SUM(m.qty_signed) AS qty FROM stock_movements m
        WHERE m.material_id = ? AND m.effective_date <= ? $balSql GROUP BY m.supplier_id, m.warehouse_id, m.location_id, m.quality_status HAVING SUM(m.qty_signed) <> 0) x
    LEFT JOIN suppliers s ON s.id = x.supplier_id JOIN warehouses w ON w.id = x.warehouse_id LEFT JOIN locations l ON l.id = x.location_id
    ORDER BY s.name, w.code, l.code, x.quality_status", $bp);

// Isi aktual tiap wadah pada akhir tanggal, per saldo (lokasi wadah ikut berubah saat transfer).
$units = Database::fetchAll("SELECT x.stock_unit_id, x.qty, u.label, u.qr_code, u.container_type_id, u.status, b.supplier_id, ct.name AS ctname, u.source_type, COALESCE(r.receipt_no, o.doc_no) AS src_no,
        s.name AS sname, w.code AS wcode, l.code AS lcode, b.quality_status FROM (
        SELECT mu.stock_unit_id, m.balance_id, SUM(mu.qty_signed) AS qty FROM stock_movement_units mu JOIN stock_movements m ON m.id = mu.movement_id
        WHERE m.material_id = ? AND m.effective_date <= ? $whSql GROUP BY mu.stock_unit_id, m.balance_id) x
    JOIN stock_units u ON u.id = x.stock_unit_id JOIN container_types ct ON ct.id = u.container_type_id JOIN stock_balances b ON b.id = x.balance_id
    LEFT JOIN suppliers s ON s.id = b.supplier_id JOIN warehouses w ON w.id = b.warehouse_id LEFT JOIN locations l ON l.id = b.location_id
    LEFT JOIN receipts r ON u.source_type = 'RECEIPT' AND r.id = u.source_id LEFT JOIN opening_balances o ON u.source_type = 'OPENING' AND o.id = u.source_id
    ORDER BY s.name, w.code, u.id", $p);

$units = array_values(array_filter($units, function ($u) use ($sup, $type, $status, $search) {
    if ($sup > 0 && (int)($u['supplier_id'] ?? 0) !== $sup) return false;
    if ($type > 0 && (int)($u['container_type_id'] ?? 0) !== $type) return false;
    if ($status !== '' && strtoupper((string)$u['status']) !== $status) return false;
    if ($search !== '' && stripos(implode(' ', [(string)($u['label'] ?? ''), (string)($u['qr_code'] ?? ''), (string)($u['src_no'] ?? ''), (string)($u['sname'] ?? '')]), $search) === false) return false;
    return true;
}));

$moves = Database::fetchAll("SELECT m.id, m.movement_type, m.qty_signed, m.balance_after, m.effective_date, m.occurred_at, m.ref_type, m.ref_id, m.quality_status, m.notes,
        " . DOC_NO_EXPR . " AS doc_no, s.name AS sname, w.code AS wcode, sh.name AS shift_name, COALESCE(a.full_name, au.full_name) AS who
    FROM stock_movements m " . DOC_NO_JOINS . "
    LEFT JOIN suppliers s ON s.id = m.supplier_id JOIN warehouses w ON w.id = m.warehouse_id LEFT JOIN shifts sh ON sh.id = m.shift_id
    LEFT JOIN admins a ON a.id = m.admin_id LEFT JOIN api_users au ON au.id = m.api_user_id
    WHERE m.material_id = ? AND m.effective_date <= ? $whSql ORDER BY m.id DESC LIMIT 100", $p);

$sumAll = 0;
foreach ($balances as $b) { $sumAll += Qty::milli($b['qty']); }
$pageTitle = 'Rincian Stok — ' . $m['code'];
render_page($pageTitle, 'master-stok', function () use ($m, $date, $wh, $sup, $type, $status, $search, $balances, $units, $moves, $sumAll) {
    ?>
    <p><a href="<?= e(url('admin/inventory/master-stok.php')) ?>">&larr; Kembali ke Master Stok</a></p>
    <section class="card">
        <form method="get" class="filters filters-simple"><input type="hidden" name="material_id" value="<?= (int)$m['id'] ?>">
            <label class="field"><span>Posisi stok pada akhir tanggal</span><input type="date" name="date" value="<?= e($date) ?>"></label>
            <label class="field"><span>Gudang</span><?= html_select('warehouse_id', opts_warehouses(false), $wh, 'Semua') ?></label>
            <label class="field"><span>Supplier/PT</span><?= html_select('supplier_id', opts_suppliers(false), $sup, 'Semua') ?></label>
            <label class="field"><span>Jenis wadah</span><?= html_select('container_type_id', array_column(Database::fetchAll('SELECT id, name FROM container_types ORDER BY name'), 'name', 'id'), $type, 'Semua') ?></label>
            <label class="field"><span>Status wadah</span><?= html_select('status', ['ACTIVE'=>'Berisi','EMPTY'=>'Kosong','VOID'=>'Tidak aktif'], $status, 'Semua') ?></label>
            <label class="field"><span>Cari QR/label/asal</span><input name="q" value="<?= e($search) ?>" maxlength="80" placeholder="PAL-... atau nomor penerimaan"></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Tampilkan</button></div></form>
        <dl class="kv"><dt>Bahan</dt><dd><?= e($m['code'] . ' — ' . $m['name']) ?></dd><dt>Kategori</dt><dd><?= e($m['cat']) ?></dd>
            <dt>QR Code</dt><dd><code><?= e($m['qr_code']) ?></code></dd><dt>Total pada <?= e(fmt_date($date)) ?></dt><dd><?= e(Qty::fmt($sumAll)) ?> <?= e($m['ucode']) ?></dd></dl>
    </section>
    <section class="card"><h2 class="card-title">Saldo per supplier / gudang / lokasi</h2>
        <?php if (!$balances): ?><div class="empty">Tidak ada saldo pada tanggal ini.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Supplier/PT</th><th>Gudang</th><th>Lokasi</th><th>Mutu</th><th>Jumlah tersedia</th></tr></thead><tbody>
        <?php foreach ($balances as $b): ?>
            <tr><td><?= e($b['sname'] ?: '(tanpa rincian supplier)') ?></td><td><?= e($b['wcode']) ?></td><td><?= e($b['lcode'] ?: '-') ?></td>
                <td><?= $b['quality_status'] === 'RUSAK' ? '<span class="badge badge-bahaya">RUSAK</span>' : 'LAYAK' ?></td><td class="num"><strong><?= e(Qty::fmt(Qty::milli($b['qty']))) ?></strong> <?= e($m['ucode']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <section class="card"><h2 class="card-title">Rincian <?= e($m['ctname'] ?: 'wadah') ?> (isi aktual)</h2>
        <?php if ($units): ?><p><a class="btn btn-ghost btn-sm" href="<?= e(url('admin/inventory/label-wadah.php?ids=' . implode(',', array_slice(array_map(fn($u) => (int)$u['stock_unit_id'], $units), 0, 500)))) ?>">Cetak label semua wadah ini (<?= count($units) ?>)</a> <span class="hint">Klik nomor wadah untuk melihat barcode dan riwayatnya.</span></p><?php endif; ?>
        <?php if (!$units): ?><div class="empty">Tidak ada rincian wadah pada tanggal ini.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Label / nomor</th><th>QR wadah</th><th>Jenis</th><th>Supplier/PT</th><th>Gudang / lokasi</th><th>Isi aktual</th><th>Asal</th></tr></thead><tbody>
        <?php foreach ($units as $u): ?>
            <tr><td><a href="<?= e(url('admin/inventory/unit-detail.php?unit_id=' . (int)$u['stock_unit_id'] . '&date=' . $date)) ?>"><code><?= e($u['label'] ?: ('UNIT-' . $u['stock_unit_id'])) ?></code></a></td><td><code><?= e($u['qr_code']) ?></code></td><td><?= e($u['ctname']) ?></td><td><?= e($u['sname'] ?: '-') ?></td><td><?= e($u['wcode'] . ($u['lcode'] ? ' · ' . $u['lcode'] : '')) ?></td>
                <td class="num"><?= e(Qty::fmt(Qty::milli($u['qty']))) ?></td><td><?= e(($u['src_no'] ?: $u['source_type'])) ?></td></tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <section class="card"><h2 class="card-title">Transaksi pembentuk saldo (100 terakhir sampai tanggal ini)</h2>
        <?php if (!$moves): ?><div class="empty">Belum ada transaksi.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Waktu</th><th>Jenis</th><th>Dokumen</th><th>Supplier</th><th>Gudang</th><th>Shift</th><th>Jumlah</th><th>Saldo setelah</th><th>Petugas</th></tr></thead><tbody>
        <?php foreach ($moves as $x): $q = Qty::milli($x['qty_signed']); ?>
            <tr><td class="nowrap"><?= e(fmt_datetime($x['occurred_at'])) ?></td><td><?= movement_badge($x['movement_type']) ?></td><td><?= doc_link($x['ref_type'], $x['ref_id'], $x['doc_no']) ?></td>
                <td><?= e($x['sname'] ?: '-') ?></td><td><?= e($x['wcode']) ?></td><td><?= e($x['shift_name'] ?: '-') ?></td>
                <td class="num <?= $q < 0 ? 'qty-out' : 'qty-in' ?>"><?= $q > 0 ? '+' : '' ?><?= e(Qty::fmt($q)) ?></td><td class="num"><?= e(Qty::fmt(Qty::milli($x['balance_after']))) ?></td><td><?= e($x['who'] ?: '-') ?></td></tr>
                
        <?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <?php
});
