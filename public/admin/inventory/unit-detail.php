<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$unitId = (int)($_GET['unit_id'] ?? 0);
$date = valid_date(input_str('date', 10, 'get')) ?: date('Y-m-d');
$unit = Database::fetchOne("SELECT su.*, m.code AS material_code, m.name AS material_name, un.code AS unit_code,
    ct.code AS container_code, ct.name AS container_name, s.name AS supplier_name, w.code AS warehouse_code,
    l.code AS location_code, COALESCE(r.receipt_no, ob.doc_no) AS source_no, r.do_no, r.sj_no,
    r.received_at, b.quality_status
    FROM stock_units su JOIN materials m ON m.id=su.material_id JOIN units un ON un.id=m.unit_id
    JOIN container_types ct ON ct.id=su.container_type_id JOIN stock_balances b ON b.id=su.balance_id
    LEFT JOIN suppliers s ON s.id=b.supplier_id JOIN warehouses w ON w.id=b.warehouse_id
    LEFT JOIN locations l ON l.id=b.location_id
    LEFT JOIN receipts r ON su.source_type='RECEIPT' AND r.id=su.source_id
    LEFT JOIN opening_balances ob ON su.source_type='OPENING' AND ob.id=su.source_id
    WHERE su.id=?", [$unitId]);
if (!$unit) {
    Flash::add('error', 'Unit wadah tidak ditemukan.');
    redirect('admin/inventory/master-stok.php');
}
$hist = Database::fetchAll("SELECT m.id, m.movement_type, m.effective_date, m.occurred_at, m.qty_signed,
    m.ref_type, m.ref_id, m.notes, sh.name AS shift_name, w.code AS warehouse_code,
    s.name AS supplier_name, COALESCE(a.full_name, au.full_name) AS actor_name
    FROM stock_movement_units mu JOIN stock_movements m ON m.id=mu.movement_id
    LEFT JOIN shifts sh ON sh.id=m.shift_id JOIN warehouses w ON w.id=m.warehouse_id
    LEFT JOIN suppliers s ON s.id=m.supplier_id LEFT JOIN admins a ON a.id=m.admin_id
    LEFT JOIN api_users au ON au.id=m.api_user_id
    WHERE mu.stock_unit_id=? AND m.effective_date<=? ORDER BY m.effective_date DESC, m.id DESC", [$unitId, $date]);
$qtyAtDate = 0;
foreach ($hist as $h) { $qtyAtDate += Qty::milli($h['qty_signed']); }
$histAsc = array_reverse($hist);
$running = 0;
foreach ($histAsc as &$h) { $running += Qty::milli($h['qty_signed']); $h['running'] = $running; }
unset($h);
$hist = array_reverse($histAsc);
$back = url('admin/inventory/stok-detail.php?material_id=' . (int)$unit['material_id'] . '&date=' . rawurlencode($date));
render_page('Detail Wadah — ' . $unit['qr_code'], 'master-stok', function () use ($unit, $date, $hist, $qtyAtDate, $back) {
    ?>
    <p><a href="<?= e($back) ?>">&larr; Kembali ke detail bahan</a></p>
    <section class="card">
        <h2 class="card-title">Identitas unit wadah</h2>
        <dl class="kv">
            <dt>QR wadah</dt><dd><code><?= e($unit['qr_code']) ?></code></dd>
            <dt>Nomor wadah</dt><dd><?= e($unit['label'] ?: ('UNIT-' . $unit['id'])) ?></dd>
            <dt>Bahan</dt><dd><?= e($unit['material_code'] . ' — ' . $unit['material_name']) ?></dd>
            <dt>Jenis wadah</dt><dd><?= e($unit['container_name']) ?></dd>
            <dt>Supplier/PT saat ini</dt><dd><?= e($unit['supplier_name'] ?: 'Tidak diketahui') ?></dd>
            <dt>Asal</dt><dd><?= e($unit['source_no'] ?: ($unit['source_type'] . ' #' . $unit['source_id'])) ?></dd>
            <dt>No. DO / SJ</dt><dd><?= e($unit['do_no'] ?: ($unit['sj_no'] ?: '-')) ?></dd>
            <dt>Gudang / lokasi saat ini</dt><dd><?= e($unit['warehouse_code'] . ' / ' . ($unit['location_code'] ?: '-')) ?></dd>
            <dt>Batch</dt><dd><?= e($unit['batch_no'] ?: '-') ?></dd>
            <dt>Isi awal</dt><dd><?= e(Qty::fmt(Qty::milli($unit['qty_initial']))) ?> <?= e($unit['unit_code']) ?></dd>
            <dt>Isi pada <?= e(fmt_date($date)) ?></dt><dd><strong><?= e(Qty::fmt($qtyAtDate)) ?> <?= e($unit['unit_code']) ?></strong></dd>
            <dt>Isi aktual saat ini</dt><dd><?= e(Qty::fmt(Qty::milli($unit['qty_remaining']))) ?> <?= e($unit['unit_code']) ?></dd>
            <dt>Status saat ini</dt><dd><?= e($unit['status']) ?></dd>
        </dl>
        <form method="get" class="filters filters-simple"><input type="hidden" name="unit_id" value="<?= (int)$unit['id'] ?>">
            <label class="field"><span>Riwayat sampai tanggal</span><input type="date" name="date" value="<?= e($date) ?>"></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Tampilkan</button></div>
        </form>
    </section>
    <section class="card unit-barcode-card">
        <h2 class="card-title">Barcode / QR wadah</h2>
        <div class="unit-barcode">
            <div class="unit-barcode-qr" data-qr="<?= e($unit['qr_code']) ?>" role="img" aria-label="QR <?= e($unit['qr_code']) ?>"></div>
            <div class="unit-barcode-info">
                <div class="unit-barcode-code"><?= e($unit['qr_code']) ?></div>
                <div><?= e($unit['material_code'] . ' — ' . $unit['material_name']) ?></div>
                <div class="muted"><?= e($unit['label'] ?: ('UNIT-' . $unit['id'])) ?> · <?= e($unit['container_name']) ?> · isi <?= e(Qty::fmt(Qty::milli($unit['qty_remaining']))) ?> <?= e($unit['unit_code']) ?></div>
                <p class="hint">QR ini tetap sama selama wadah fisiknya sama. Menampilkan dan mencetak ulang tidak membuat QR baru.</p>
                <div class="unit-barcode-actions">
                    <a class="btn btn-primary" href="<?= e(url('admin/inventory/label-wadah.php?ids=' . (int)$unit['id'])) ?>">Cetak label wadah</a>
                    <button type="button" class="btn btn-ghost" data-download data-qr="<?= e($unit['qr_code']) ?>" data-code="<?= e($unit['qr_code']) ?>" data-name="<?= e($unit['material_code'] . ' — ' . $unit['material_name']) ?>" data-meta="<?= e(($unit['label'] ?: ('UNIT-' . $unit['id'])) . ' · ' . $unit['container_name']) ?>" data-file="<?= e($unit['qr_code']) ?>.png">Unduh PNG</button>
                </div>
            </div>
        </div>
    </section>
    <section class="card"><h2 class="card-title">Histori pergerakan unit wadah</h2>
        <?php if (!$hist): ?><div class="empty">Belum ada histori unit pada tanggal ini.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Tanggal efektif</th><th>Waktu input</th><th>Jenis transaksi</th><th>Referensi</th><th>Supplier/PT</th><th>Gudang</th><th>Perubahan isi</th><th>Saldo berjalan</th><th>Shift</th><th>Petugas</th><th>Keterangan</th></tr></thead><tbody>
        <?php foreach ($hist as $h): $q=Qty::milli($h['qty_signed']); ?>
            <tr><td><?= e(fmt_date($h['effective_date'])) ?></td><td class="nowrap"><?= e(fmt_datetime($h['occurred_at'])) ?></td><td><?= movement_badge($h['movement_type']) ?></td>
                <td><?= e($h['ref_type'] . ' #' . $h['ref_id']) ?></td><td><?= e($h['supplier_name'] ?: '-') ?></td><td><?= e($h['warehouse_code']) ?></td>
                <td class="num <?= $q < 0 ? 'qty-out' : 'qty-in' ?>"><?= $q > 0 ? '+' : '' ?><?= e(Qty::fmt($q)) ?> <?= e($unit['unit_code']) ?></td>
                <td class="num"><?= e(Qty::fmt($h['running'])) ?> <?= e($unit['unit_code']) ?></td><td><?= e($h['shift_name'] ?: '-') ?></td><td><?= e($h['actor_name'] ?: '-') ?></td><td><?= e($h['notes'] ?: '-') ?></td></tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?>
    </section>
    <?php
}, ['vendor/qrcode/qrcode.js', 'js/qr-label.js']);
