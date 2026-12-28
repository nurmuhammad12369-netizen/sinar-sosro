<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$actor  = ['admin_id' => (int)$ADMIN['id']];
$errors = [];
$mode   = (isset($_GET['id']) ? 'detail' : (($_GET['action'] ?? '') === 'new' ? 'form' : 'list'));
$preview = null;

const RECEIPT_FIELDS = ['request_id', 'received_at', 'material_id', 'supplier_id', 'qty', 'warehouse_id', 'location_id', 'container_capacity',
                        'container_manual', 'vehicle_no', 'sj_no', 'po_no', 'notes'];

function receipt_collect(): array
{
    $f = [];
    foreach (RECEIPT_FIELDS as $k) {
        $f[$k] = input_str($k, $k === 'container_manual' ? 5000 : 500);
    }
    if ($f['request_id'] === '') {
        $f['request_id'] = new_request_id();
    }
    return $f;
}

/** Masukan untuk StockService: angka format Indonesia dinormalkan. */
function receipt_input(array $f): array
{
    $in = $f;
    $q = parse_decimal($f['qty']);
    $in['qty'] = $q ?? $f['qty'];
    $c = parse_decimal($f['container_capacity']);
    $in['container_capacity'] = $f['container_capacity'] === '' ? null : ($c ?? $f['container_capacity']);
    return $in;
}

$form = ['request_id' => new_request_id(), 'received_at' => date('Y-m-d\TH:i'), 'material_id' => '', 'supplier_id' => '', 'qty' => '', 'warehouse_id' => '',
         'location_id' => '', 'container_capacity' => '', 'container_manual' => '', 'vehicle_no' => '', 'sj_no' => '', 'po_no' => '', 'notes' => ''];

if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'cancel') {
        $rid = (int)($_POST['id'] ?? 0);
        try {
            StockService::cancelReceipt($rid, (string)($_POST['reason'] ?? ''), $actor);
            Flash::add('success', 'Penerimaan dibatalkan. Stok dan wadah dikembalikan lewat pembalikan ledger.');
        } catch (Throwable $e) {
            Flash::add('error', implode(' ', stock_error_list($e)));
        }
        redirect(self_path() . '?id=' . $rid);
    }
    if ($act === 'preview' || $act === 'post') {
        $form = receipt_collect();
        $in = receipt_input($form);
        $mode = 'form';
        if ($act === 'preview') {
            try {
                $preview = StockService::dryRun(fn() => StockService::postReceipt($in, $actor));
            } catch (Throwable $e) {
                $errors = stock_error_list($e);
            }
        } else {
            try {
                $res = Idempotency::run($form['request_id'], 'admin.receipt', $in, 'ADMIN', (int)$ADMIN['id'], fn() => StockService::postReceipt($in, $actor));
                Flash::add($res['replay'] ? 'info' : 'success', $res['replay']
                    ? 'Penerimaan ini sudah diposting sebelumnya (permintaan ganda diabaikan, stok tidak bertambah dua kali).'
                    : 'Penerimaan ' . $res['body']['receipt_no'] . ' berhasil diposting.');
                redirect(self_path() . '?id=' . (int)$res['body']['id']);
            } catch (Throwable $e) {
                $errors = stock_error_list($e);
            }
        }
    }
}

// ------------------------------------------------------------------ data
$data = [];
if ($mode === 'detail') {
    $rid = (int)$_GET['id'];
    $r = Database::fetchOne("SELECT r.*, m.code AS mcode, m.name AS mname, u.code AS ucode, s.name AS sname, s.code AS scode, w.code AS wcode, l.code AS lcode,
            ct.name AS ctname, a.full_name AS admin_name, au.full_name AS api_name
        FROM receipts r JOIN materials m ON m.id = r.material_id JOIN units u ON u.id = r.unit_id JOIN suppliers s ON s.id = r.supplier_id
        JOIN warehouses w ON w.id = r.warehouse_id LEFT JOIN locations l ON l.id = r.location_id JOIN container_types ct ON ct.id = r.container_type_id
        LEFT JOIN admins a ON a.id = r.admin_id LEFT JOIN api_users au ON au.id = r.api_user_id WHERE r.id = ?", [$rid]);
    if (!$r) {
        Flash::add('error', 'Penerimaan tidak ditemukan.');
        redirect(self_path());
    }
    $data['r'] = $r;
    $data['units'] = Database::fetchAll('SELECT rc.seq, rc.qty, u.id AS unit_id, u.qr_code, u.label, u.qty_remaining, u.status FROM receipt_containers rc LEFT JOIN stock_units u ON u.id = rc.stock_unit_id WHERE rc.receipt_id = ? ORDER BY rc.seq', [$rid]);
} elseif ($mode === 'list') {
    $q = input_str('q', 100, 'get');
    $from = valid_date(input_str('from', 10, 'get'));
    $to = valid_date(input_str('to', 10, 'get'));
    $mat = (int)($_GET['material_id'] ?? 0);
    $sup = (int)($_GET['supplier_id'] ?? 0);
    $st = input_str('status', 10, 'get');
    $where = ['1=1'];
    $p = [];
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(r.receipt_no LIKE ? OR r.sj_no LIKE ? OR r.po_no LIKE ? OR r.vehicle_no LIKE ?)';
        array_push($p, $like, $like, $like, $like);
    }
    if ($from !== '') { $where[] = 'r.effective_date >= ?'; $p[] = $from; }
    if ($to !== '')   { $where[] = 'r.effective_date <= ?'; $p[] = $to; }
    if ($mat > 0)     { $where[] = 'r.material_id = ?'; $p[] = $mat; }
    if ($sup > 0)     { $where[] = 'r.supplier_id = ?'; $p[] = $sup; }
    if (in_array($st, ['POSTED', 'CANCELLED'], true)) { $where[] = 'r.status = ?'; $p[] = $st; }
    $ws = implode(' AND ', $where);
    $total = (int)Database::fetchValue("SELECT COUNT(*) FROM receipts r WHERE $ws", $p);
    $pager = new Paginator($total, 25);
    $data['rows'] = Database::fetchAll("SELECT r.id, r.receipt_no, r.received_at, r.qty_total, r.container_count, r.sj_no, r.status, m.code AS mcode, m.name AS mname,
            u.code AS ucode, s.name AS sname, w.code AS wcode FROM receipts r JOIN materials m ON m.id = r.material_id JOIN units u ON u.id = r.unit_id
            JOIN suppliers s ON s.id = r.supplier_id JOIN warehouses w ON w.id = r.warehouse_id WHERE $ws
            ORDER BY r.received_at DESC, r.id DESC LIMIT " . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(), $p);
    $data += ['total' => $total, 'pager' => $pager, 'q' => $q, 'from' => $from, 'to' => $to, 'mat' => $mat, 'sup' => $sup, 'st' => $st];
}

$title = $mode === 'form' ? 'Penerimaan Bahan Baru' : ($mode === 'detail' ? 'Detail Penerimaan' : 'Penerimaan / Kedatangan Bahan');
render_page($title, 'penerimaan', function () use ($mode, $data, $errors, $form, $preview) {
    if ($mode === 'list'): ?>
        <section class="card">
            <form method="get" class="filters filters-wide">
                <label class="field"><span>Cari (no. penerimaan, SJ, PO, plat)</span><input type="search" name="q" value="<?= e($data['q']) ?>"></label>
                <label class="field"><span>Bahan</span><?= html_select('material_id', opts_materials(false), $data['mat'], 'Semua') ?></label>
                <label class="field"><span>Supplier</span><?= html_select('supplier_id', opts_suppliers(false), $data['sup'], 'Semua') ?></label>
                <label class="field"><span>Dari</span><input type="date" name="from" value="<?= e($data['from']) ?>"></label>
                <label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($data['to']) ?>"></label>
                <label class="field"><span>Status</span><?= html_select('status', ['POSTED' => 'Diposting', 'CANCELLED' => 'Dibatalkan'], $data['st'], 'Semua') ?></label>
                <div class="filters-actions">
                    <button class="btn btn-primary" type="submit">Terapkan</button>
                    <a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a>
                    <a class="btn btn-primary" href="?action=new">+ Penerimaan Baru</a>
                </div>
            </form>
            <?php if (!$data['rows']): ?>
                <div class="empty">Belum ada penerimaan<?= ($data['q'] || $data['from'] || $data['to'] || $data['mat'] || $data['sup'] || $data['st']) ? ' yang cocok dengan filter' : '' ?>.</div>
            <?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>No. Penerimaan</th><th>Waktu</th><th>Bahan</th><th>Supplier</th><th>Jumlah</th><th>Wadah</th><th>Gudang</th><th>No. SJ</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
                    <?php foreach ($data['rows'] as $r): ?>
                        <tr>
                            <td><a href="?id=<?= (int)$r['id'] ?>"><?= e($r['receipt_no']) ?></a></td>
                            <td class="nowrap"><?= e(fmt_datetime($r['received_at'])) ?></td>
                            <td><strong><?= e($r['mcode']) ?></strong><br><small class="muted"><?= e($r['mname']) ?></small></td>
                            <td><?= e($r['sname']) ?></td>
                            <td class="nowrap"><?= e(fmt_qty($r['qty_total'])) ?> <?= e($r['ucode']) ?></td>
                            <td><?= e(fmt_number($r['container_count'])) ?></td>
                            <td><?= e($r['wcode']) ?></td>
                            <td><?= e($r['sj_no'] ?: '-') ?></td>
                            <td><?= $r['status'] === 'POSTED' ? '<span class="badge badge-aman">Diposting</span>' : '<span class="badge badge-gray">Dibatalkan</span>' ?></td>
                        </tr>
                    <?php endforeach; ?></tbody></table></div>
                <div class="table-foot"><span class="muted"><?= e(fmt_number($data['total'])) ?> penerimaan</span><?= $data['pager']->links() ?></div>
            <?php endif; ?>
        </section>
    <?php elseif ($mode === 'detail'): $r = $data['r']; ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <div class="grid-2">
            <section class="card">
                <h2 class="card-title"><?= e($r['receipt_no']) ?> <?= $r['status'] === 'POSTED' ? '<span class="badge badge-aman">Diposting</span>' : '<span class="badge badge-gray">Dibatalkan</span>' ?></h2>
                <dl class="kv">
                    <dt>Diterima</dt><dd><?= e(fmt_datetime($r['received_at'])) ?></dd>
                    <dt>Bahan</dt><dd><?= e($r['mcode'] . ' — ' . $r['mname']) ?></dd>
                    <dt>Supplier</dt><dd><?= e($r['scode'] . ' — ' . $r['sname']) ?></dd>
                    <dt>Jumlah</dt><dd><?= e(fmt_qty($r['qty_total'])) ?> <?= e($r['ucode']) ?></dd>
                    <dt>Wadah</dt><dd><?= e(fmt_number($r['container_count'])) ?> <?= e($r['ctname']) ?><?= $r['container_capacity'] !== null ? ' (kapasitas standar ' . e(fmt_qty($r['container_capacity'])) . ')' : '' ?></dd>
                    <dt>Gudang / lokasi</dt><dd><?= e($r['wcode'] . ($r['lcode'] ? ' · ' . $r['lcode'] : '')) ?></dd>
                    <dt>No. kendaraan</dt><dd><?= e($r['vehicle_no'] ?: '-') ?></dd>
                    <dt>No. SJ</dt><dd><?= e($r['sj_no'] ?: '-') ?></dd>
                    <dt>No. PO</dt><dd><?= e($r['po_no'] ?: '-') ?></dd>
                    <dt>Petugas</dt><dd><?= e($r['admin_name'] ?: ($r['api_name'] ?: '-')) ?></dd>
                    <dt>Catatan</dt><dd><?= e($r['notes'] ?: '-') ?></dd>
                    <?php if ($r['status'] === 'CANCELLED'): ?><dt>Dibatalkan</dt><dd><?= e(fmt_datetime($r['cancelled_at'])) ?> — <?= e($r['cancel_reason']) ?></dd><?php endif; ?>
                </dl>
                <?php if ($r['status'] === 'POSTED'): ?>
                    <form method="post" class="cancel-box" data-confirm="Batalkan penerimaan ini? Stok dikurangi lewat pembalikan ledger. Hanya bisa bila isi wadah belum dipakai.">
                        <?= Csrf::field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <label class="field"><span>Alasan pembatalan</span><input type="text" name="reason" required minlength="3" maxlength="255"></label>
                        <button class="btn btn-ghost" type="submit">Batalkan Penerimaan</button>
                    </form>
                <?php endif; ?>
            </section>
            <section class="card">
                <h2 class="card-title">Rincian isi wadah</h2>
                <?php $labelIds = array_values(array_filter(array_map(static fn($x) => (int)($x['unit_id'] ?? 0), $data['units']))); ?>
                <?php if ($labelIds): ?><p><a class="btn btn-primary" href="<?= e(url('admin/inventory/label-wadah.php?ids=' . implode(',', $labelIds))) ?>">Cetak semua label QR wadah</a></p><?php endif; ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>#</th><th>Label / QR unik</th><th>Isi awal</th><th>Sisa kini</th><th>Status</th></tr></thead><tbody>
                    <?php foreach ($data['units'] as $u): ?>
                        <tr><td><?= (int)$u['seq'] ?></td><td><code><?= e($u['label'] ?? '-') ?></code><br><small><?= e($u['qr_code'] ?? '-') ?></small></td><td><?= e(fmt_qty($u['qty'])) ?></td>
                            <td><?= e(fmt_qty($u['qty_remaining'])) ?></td><td><?= e($u['status'] ?? '-') ?></td></tr>
                    <?php endforeach; ?></tbody></table></div>
            </section>
        </div>
    <?php else: // form ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <?php if ($errors): ?>
            <div class="alert alert-error" role="alert"><ul class="plain-list"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>
        <?php if ($preview): ?>
            <section class="card summary">
                <h2 class="card-title">Ringkasan — periksa sebelum diposting</h2>
                <dl class="kv">
                    <dt>Jumlah diterima</dt><dd><?= e(fmt_qty($preview['qty_total'])) ?></dd>
                    <dt>Pembagian wadah</dt><dd><?= e($preview['container_summary']) ?></dd>
                </dl>
                <div class="table-wrap"><table class="table"><thead><tr><th>Wadah</th><th>Isi aktual</th></tr></thead><tbody>
                    <?php foreach ($preview['containers'] as $i => $c): ?><tr><td><?= $i + 1 ?></td><td><?= e(fmt_qty($c)) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
                <p class="hint">Isi wadah sisa dicatat apa adanya (tidak dibulatkan ke kapasitas penuh). Untuk mengoreksi isi per wadah, ubah "Rincian isi wadah" pada form lalu periksa ulang.</p>
                <form method="post" data-confirm="Posting penerimaan ini? Stok akan bertambah.">
                    <?= Csrf::field() ?><input type="hidden" name="action" value="post">
                    <?php foreach ($form as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
                    <button class="btn btn-primary" type="submit">Posting Penerimaan</button>
                </form>
            </section>
        <?php endif; ?>
        <section class="card form-card wide">
            <h2 class="card-title"><?= $preview ? 'Ubah data' : 'Data penerimaan' ?></h2>
            <form method="post" autocomplete="off">
                <?= Csrf::field() ?><input type="hidden" name="action" value="preview">
                <input type="hidden" name="request_id" value="<?= e($form['request_id']) ?>">
                <div class="form-grid">
                    <label class="field"><span>Tanggal &amp; waktu diterima <em class="req">*</em></span><input type="datetime-local" name="received_at" value="<?= e($form['received_at']) ?>" required></label>
                    <label class="field"><span>Bahan <em class="req">*</em></span><?= html_select('material_id', opts_materials(), $form['material_id'], '— pilih bahan —', 'required') ?></label>
                    <label class="field"><span>Supplier / PT <em class="req">*</em></span><?= html_select('supplier_id', opts_suppliers(), $form['supplier_id'], '— pilih supplier —', 'required') ?></label>
                    <label class="field"><span>Jumlah total diterima <em class="req">*</em></span><input type="text" inputmode="decimal" name="qty" value="<?= e($form['qty']) ?>" required placeholder="mis. 8.750.000">
                        <small class="hint">Dalam satuan bahan. Contoh 8.750.000</small></label>
                    <label class="field"><span>Gudang <em class="req">*</em></span><?= html_select('warehouse_id', opts_warehouses(), $form['warehouse_id'], '— pilih gudang —', 'required') ?></label>
                    <label class="field"><span>Lokasi / rak (opsional)</span><?= html_select('location_id', opts_locations(), $form['location_id'], '— tanpa lokasi —') ?></label>
                    <label class="field"><span>Kapasitas per wadah (opsional)</span><input type="text" inputmode="decimal" name="container_capacity" value="<?= e($form['container_capacity']) ?>" placeholder="kosong = ikut Master Bahan">
                        <small class="hint">Jumlah wadah dihitung otomatis: penuh + 1 wadah sisa.</small></label>
                    <label class="field"><span>No. kendaraan / plat</span><input type="text" name="vehicle_no" value="<?= e($form['vehicle_no']) ?>" maxlength="20"></label>
                    <label class="field"><span>No. surat jalan (SJ)</span><input type="text" name="sj_no" value="<?= e($form['sj_no']) ?>" maxlength="50"></label>
                    <label class="field"><span>No. PO</span><input type="text" name="po_no" value="<?= e($form['po_no']) ?>" maxlength="50"></label>
                </div>
                <label class="field"><span>Rincian isi tiap wadah (opsional, menimpa hitungan otomatis)</span>
                    <textarea name="container_manual" rows="2" placeholder="mis. 300000, 300000, 50000"><?= e($form['container_manual']) ?></textarea>
                    <small class="hint">Pisahkan dengan koma. Total harus sama dengan jumlah diterima. Gunakan bila isi aktual tiap pallet/nicktanner berbeda.</small></label>
                <label class="field"><span>Catatan</span><input type="text" name="notes" value="<?= e($form['notes']) ?>" maxlength="500"></label>
                <div class="form-actions"><button type="submit" class="btn btn-primary">Periksa &amp; Lihat Ringkasan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Batal</a></div>
            </form>
        </section>
    <?php endif;
});
