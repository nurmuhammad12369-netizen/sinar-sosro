<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$actor   = ['admin_id' => (int)$ADMIN['id']];
$errors  = [];
$preview = null;
$mode    = isset($_GET['id']) ? 'detail' : (($_GET['action'] ?? '') === 'new' ? 'form' : 'list');
$form    = ['request_id' => new_request_id(), 'balance_id' => '', 'unit_id' => '', 'qty_before' => '', 'qty_good' => '', 'qty_remaining_bad' => '', 'loss_reason' => '', 'notes' => ''];

// Scan / cari QR wadah: otomatis memilih saldo sumber (bahan+supplier+gudang+mutu) dan mengisi jumlah awal dengan isi wadah.
$scanCode = input_str('qr', 120, 'get');
$scan = null;
$scanErr = null;
if (!is_post() && $scanCode !== '' && !isset($_GET['id'])) {
    $mode = 'form';
    $scan = resolve_scan_code($scanCode);
    $scanErr = scan_problem($scan, $scanCode);
    if ($scanErr === null && $scan['type'] === 'unit') {
        $form['balance_id'] = (string)$scan['unit']['balance_id'];
        $form['unit_id'] = (string)$scan['unit']['id'];
        $form['qty_before'] = (string)(float)$scan['unit']['qty_remaining'];
    } elseif ($scanErr === null && $scan['type'] === 'material') {
        $scanErr = 'Kode ini adalah kode bahan, bukan QR wadah. Scan QR pada label pallet/nicktanner, atau pilih saldo sumber di bawah.';
    }
}

if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'preview' || $act === 'post') {
        $mode = 'form';
        foreach (array_keys($form) as $k) {
            $form[$k] = input_str($k, $k === 'request_id' ? 64 : 500);
        }
        if ($form['request_id'] === '') {
            $form['request_id'] = new_request_id();
        }
        $b = Database::fetchOne('SELECT * FROM stock_balances WHERE id = ?', [(int)$form['balance_id']]);
        if (!$b) {
            $errors = ['Pilih saldo stok sumber repacking.'];
        } else {
            $dec = fn(string $v) => parse_decimal($v) ?? $v;
            $in = ['request_id' => $form['request_id'], 'unit_id' => $form['unit_id'] !== '' ? (int)$form['unit_id'] : null, 'material_id' => (int)$b['material_id'], 'supplier_id' => $b['supplier_id'], 'warehouse_id' => (int)$b['warehouse_id'],
                   'location_id' => $b['location_id'], 'source_quality' => $b['quality_status'], 'target_quality' => $b['quality_status'] === 'RUSAK' ? 'LAYAK' : 'RUSAK',
                   'qty_before' => $dec($form['qty_before']), 'qty_good' => $form['qty_good'] === '' ? '0' : $dec($form['qty_good']),
                   'qty_remaining_bad' => $form['qty_remaining_bad'] === '' ? '0' : $dec($form['qty_remaining_bad']), 'loss_reason' => $form['loss_reason'], 'notes' => $form['notes']];
            if ($act === 'preview') {
                try {
                    $preview = StockService::dryRun(fn() => StockService::postRepacking($in, $actor));
                } catch (Throwable $e) {
                    $errors = stock_error_list($e);
                }
            } else {
                try {
                    $res = Idempotency::run($form['request_id'], 'admin.repacking', $in, 'ADMIN', (int)$ADMIN['id'], fn() => StockService::postRepacking($in, $actor));
                    Flash::add($res['replay'] ? 'info' : 'success', $res['replay'] ? 'Repacking ini sudah diposting sebelumnya (permintaan ganda diabaikan).' : 'Repacking ' . $res['body']['repack_no'] . ' berhasil diposting.');
                    redirect(self_path() . '?id=' . (int)$res['body']['id']);
                } catch (Throwable $e) {
                    $errors = stock_error_list($e);
                }
            }
        }
    }
}

$data = [];
if ($mode === 'detail') {
    $id = (int)$_GET['id'];
    $r = Database::fetchOne("SELECT r.*, m.code AS mcode, m.name AS mname, u.code AS ucode, s.name AS sname, w.code AS wcode, l.code AS lcode, COALESCE(a.full_name, au.full_name) AS who
        FROM repackings r JOIN materials m ON m.id = r.material_id JOIN units u ON u.id = r.unit_id LEFT JOIN suppliers s ON s.id = r.supplier_id JOIN warehouses w ON w.id = r.warehouse_id
        LEFT JOIN locations l ON l.id = r.location_id LEFT JOIN admins a ON a.id = r.admin_id LEFT JOIN api_users au ON au.id = r.api_user_id WHERE r.id = ?", [$id]);
    if (!$r) {
        Flash::add('error', 'Repacking tidak ditemukan.');
        redirect(self_path());
    }
    $data['r'] = $r;
    $data['links'] = Database::fetchAll('SELECT l.qty_before, l.qty_after, fu.label AS from_label, tu.label AS to_label FROM repacking_links l LEFT JOIN stock_units fu ON fu.id = l.from_stock_unit_id LEFT JOIN stock_units tu ON tu.id = l.to_stock_unit_id WHERE l.repacking_id = ? ORDER BY l.id', [$id]);
} elseif ($mode === 'form') {
    $data['balances'] = array_column(Database::fetchAll("SELECT b.id, CONCAT(m.code, ' — ', m.name, ' — ', IFNULL(s.name, 'tanpa supplier'), ' — ', w.code, IFNULL(CONCAT(' · ', l.code), ''), ' — ', b.quality_status, ' — tersedia ', FORMAT(b.qty, 0), IFNULL(CONCAT(' — QR: ', (SELECT GROUP_CONCAT(su.qr_code ORDER BY su.id SEPARATOR ', ') FROM stock_units su WHERE su.balance_id = b.id AND su.status = 'ACTIVE' AND su.qty_remaining > 0)), '')) AS label
        FROM stock_balances b JOIN materials m ON m.id = b.material_id LEFT JOIN suppliers s ON s.id = b.supplier_id JOIN warehouses w ON w.id = b.warehouse_id LEFT JOIN locations l ON l.id = b.location_id
        WHERE b.qty > 0 ORDER BY m.code, s.name, w.code, b.quality_status", []), 'label', 'id');
} else {
    $mat = (int)($_GET['material_id'] ?? 0);
    $from = valid_date(input_str('from', 10, 'get'));
    $to = valid_date(input_str('to', 10, 'get'));
    $where = ['1=1'];
    $p = [];
    if ($mat > 0) { $where[] = 'r.material_id = ?'; $p[] = $mat; }
    if ($from !== '') { $where[] = 'r.effective_date >= ?'; $p[] = $from; }
    if ($to !== '') { $where[] = 'r.effective_date <= ?'; $p[] = $to; }
    $ws = implode(' AND ', $where);
    $total = (int)Database::fetchValue("SELECT COUNT(*) FROM repackings r WHERE $ws", $p);
    $pager = new Paginator($total, 25);
    $data['rows'] = Database::fetchAll("SELECT r.id, r.repack_no, r.occurred_at, r.qty_before, r.qty_good, r.qty_remaining_bad, r.qty_loss, r.source_quality, r.target_quality, m.code AS mcode, m.name AS mname, u.code AS ucode,
            w.code AS wcode, COALESCE(a.full_name, au.full_name) AS who FROM repackings r JOIN materials m ON m.id = r.material_id JOIN units u ON u.id = r.unit_id JOIN warehouses w ON w.id = r.warehouse_id
            LEFT JOIN admins a ON a.id = r.admin_id LEFT JOIN api_users au ON au.id = r.api_user_id WHERE $ws ORDER BY r.occurred_at DESC, r.id DESC LIMIT " . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(), $p);
    $data += ['total' => $total, 'pager' => $pager, 'mat' => $mat, 'from' => $from, 'to' => $to];
}

$title = $mode === 'form' ? 'Repacking Baru' : ($mode === 'detail' ? 'Detail Repacking' : 'Repacking');
render_page($title, 'repacking', function () use ($mode, $data, $errors, $form, $preview, $scan, $scanErr, $scanCode) {
    if ($mode === 'list'): ?>
        <div class="alert alert-info">Repacking memindahkan kuantitas antar <strong>status mutu</strong> (mis. RUSAK menjadi LAYAK) dan <strong>tidak pernah menciptakan stok baru</strong>.
            Bila jumlah hasil lebih kecil dari jumlah sebelum proses, selisihnya dicatat sebagai penyesuaian bernegatif dengan alasan wajib.</div>
        <section class="card">
            <form method="get" class="filters filters-wide">
                <label class="field"><span>Bahan</span><?= html_select('material_id', opts_materials(false), $data['mat'], 'Semua') ?></label>
                <label class="field"><span>Dari</span><input type="date" name="from" value="<?= e($data['from']) ?>"></label>
                <label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($data['to']) ?>"></label>
                <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a><a class="btn btn-primary" href="?action=new">+ Repacking Baru</a></div>
            </form>
            <?php if (!$data['rows']): ?><div class="empty">Belum ada repacking<?= ($data['mat'] || $data['from'] || $data['to']) ? ' yang cocok dengan filter' : '' ?>.</div>
            <?php else: ?>
                <div class="table-wrap"><table class="table"><thead><tr><th>No.</th><th>Waktu</th><th>Bahan</th><th>Gudang</th><th>Proses</th><th>Sebelum</th><th>Layak</th><th>Sisa</th><th>Selisih</th><th>Petugas</th></tr></thead><tbody>
                <?php foreach ($data['rows'] as $r): ?>
                    <tr><td><a href="?id=<?= (int)$r['id'] ?>"><?= e($r['repack_no']) ?></a></td><td class="nowrap"><?= e(fmt_datetime($r['occurred_at'])) ?></td>
                        <td><strong><?= e($r['mcode']) ?></strong><br><small class="muted"><?= e($r['mname']) ?></small></td><td><?= e($r['wcode']) ?></td><td class="nowrap"><?= e($r['source_quality']) ?> → <?= e($r['target_quality']) ?></td>
                        <td class="num"><?= e(fmt_qty($r['qty_before'])) ?></td><td class="num"><?= e(fmt_qty($r['qty_good'])) ?></td><td class="num"><?= e(fmt_qty($r['qty_remaining_bad'])) ?></td>
                        <td class="num"><?= (float)$r['qty_loss'] > 0 ? '<span class="qty-out">' . e(fmt_qty($r['qty_loss'])) . '</span>' : '-' ?> <?= e($r['ucode']) ?></td><td><?= e($r['who'] ?: '-') ?></td></tr>
                <?php endforeach; ?></tbody></table></div>
                <div class="table-foot"><span class="muted"><?= e(fmt_number($data['total'])) ?> repacking</span><?= $data['pager']->links() ?></div>
            <?php endif; ?>
        </section>
    <?php elseif ($mode === 'detail'): $r = $data['r']; ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <div class="grid-2"><section class="card"><h2 class="card-title"><?= e($r['repack_no']) ?> <span class="badge badge-aman">Diposting</span></h2>
            <dl class="kv"><dt>Waktu</dt><dd><?= e(fmt_datetime($r['occurred_at'])) ?></dd><dt>Bahan</dt><dd><?= e($r['mcode'] . ' — ' . $r['mname']) ?></dd><dt>Supplier</dt><dd><?= e($r['sname'] ?: '-') ?></dd>
                <dt>Gudang / lokasi</dt><dd><?= e($r['wcode'] . ($r['lcode'] ? ' · ' . $r['lcode'] : '')) ?></dd><dt>Proses</dt><dd><?= e($r['source_quality']) ?> → <?= e($r['target_quality']) ?></dd>
                <dt>Sebelum proses</dt><dd><?= e(fmt_qty($r['qty_before'])) ?> <?= e($r['ucode']) ?></dd><dt>Layak pakai</dt><dd><?= e(fmt_qty($r['qty_good'])) ?></dd><dt>Rusak/sisa</dt><dd><?= e(fmt_qty($r['qty_remaining_bad'])) ?></dd>
                <dt>Selisih</dt><dd><?= e(fmt_qty($r['qty_loss'])) ?><?= $r['loss_reason'] ? ' — ' . e($r['loss_reason']) : '' ?></dd><dt>Petugas</dt><dd><?= e($r['who'] ?: '-') ?></dd><dt>Keterangan</dt><dd><?= e($r['notes'] ?: '-') ?></dd></dl></section>
            <section class="card"><h2 class="card-title">Hubungan wadah sebelum → sesudah</h2>
                <?php if (!$data['links']): ?><div class="empty">Tidak ada rincian wadah.</div><?php else: ?>
                <div class="table-wrap"><table class="table"><thead><tr><th>Wadah asal</th><th>Jumlah diproses</th><th>Wadah hasil</th><th>Jumlah hasil</th></tr></thead><tbody>
                <?php foreach ($data['links'] as $l): ?><tr><td><code><?= e($l['from_label'] ?: '-') ?></code></td><td><?= e(fmt_qty($l['qty_before'])) ?></td><td><code><?= e($l['to_label'] ?: 'hilang/selisih') ?></code></td><td><?= e(fmt_qty($l['qty_after'])) ?></td></tr><?php endforeach; ?>
                </tbody></table></div><?php endif; ?></section></div>
    <?php else: ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <?php if ($errors): ?><div class="alert alert-error" role="alert"><ul class="plain-list"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <?php if ($preview): ?>
            <section class="card summary"><h2 class="card-title">Ringkasan — periksa sebelum diposting</h2>
                <dl class="kv"><dt>Layak pakai</dt><dd><?= e(fmt_qty($preview['qty_good'])) ?></dd><dt>Selisih (dicatat sebagai penyesuaian)</dt><dd><?= e(fmt_qty($preview['qty_loss'])) ?></dd></dl>
                <form method="post" data-confirm="Posting repacking ini?"><?= Csrf::field() ?><input type="hidden" name="action" value="post">
                    <?php foreach ($form as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
                    <button class="btn btn-primary" type="submit">Posting Repacking</button></form></section>
        <?php endif; ?>
        <section class="card form-card wide scan-card"><h2 class="card-title">Scan QR wadah sumber</h2>
            <?= scan_box_html(['action' => 'new'], $scanCode, 'Scan QR pallet/nicktanner: saldo sumber dan jumlah awal terisi otomatis (jumlah masih bisa diubah untuk repacking sebagian).') ?>
            <?php if ($scanErr): ?><div class="alert alert-error" role="alert"><?= e($scanErr) ?></div><?php endif; ?>
            <?php if ($scan && $scan['type'] === 'unit' && !$scanErr): ?><?= scan_unit_card_html($scan['unit']) ?><?php endif; ?></section>
        <section class="card form-card wide"><h2 class="card-title">Data repacking</h2>
            <form method="post" autocomplete="off"><?= Csrf::field() ?><input type="hidden" name="action" value="preview"><input type="hidden" name="request_id" value="<?= e($form['request_id']) ?>">
                <?php if ($form['unit_id'] !== ''): ?><input type="hidden" name="unit_id" value="<?= e($form['unit_id']) ?>"><div class="alert alert-info">Repacking hanya memproses <strong>pallet/wadah yang di-scan di atas</strong>; hanya isi wadah itu yang berkurang dan QR-nya tetap sama.</div>
                <?php else: ?><div class="alert alert-info">Scan QR pallet yang akan di-repacking di langkah atas. Pallet yang berkurang adalah pallet yang di-scan, bukan dipilih acak oleh sistem.</div><?php endif; ?>
                <label class="field"><span>Cari bahan / kode bahan / QR pallet <em class="req">*</em></span><input type="search" id="repacking-source-search" placeholder="Ketik kode, nama bahan, atau QR..." autocomplete="off">
                    <?= html_select('balance_id', $data['balances'], $form['balance_id'], '— pilih saldo sumber —', 'required id="repacking-source-balance"') ?>
                    <small class="hint">Daftar memuat kode dan nama bahan, supplier, gudang/lokasi, mutu, stok tersedia, dan QR unit aktif. Mutu tujuan otomatis kebalikan mutu sumber.</small></label>
                <small class="hint" id="repacking-source-search-status" role="status" aria-live="polite">Ketik untuk menyaring daftar. Jika hanya satu hasil cocok, pilihan sumber akan dipilih otomatis.</small>
<div class="form-grid">
                    <label class="field"><span>Jumlah sebelum proses <em class="req">*</em></span><input type="text" inputmode="decimal" name="qty_before" value="<?= e($form['qty_before']) ?>" required></label>
                    <label class="field"><span>Jumlah hasil (mutu tujuan)</span><input type="text" inputmode="decimal" name="qty_good" value="<?= e($form['qty_good']) ?>"></label>
                    <label class="field"><span>Jumlah yang tetap di mutu sumber</span><input type="text" inputmode="decimal" name="qty_remaining_bad" value="<?= e($form['qty_remaining_bad']) ?>"></label>
                </div>
                <label class="field"><span>Alasan selisih (wajib bila sebelum ≠ hasil + sisa)</span><input type="text" name="loss_reason" value="<?= e($form['loss_reason']) ?>" maxlength="255"></label>
                <label class="field"><span>Keterangan</span><input type="text" name="notes" value="<?= e($form['notes']) ?>" maxlength="500"></label>
                <div class="form-actions"><button class="btn btn-primary" type="submit">Periksa &amp; Lihat Ringkasan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Batal</a></div></form></section>
    <?php endif;
});
