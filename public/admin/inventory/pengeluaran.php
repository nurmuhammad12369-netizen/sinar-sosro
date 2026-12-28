<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$actor   = ['admin_id' => (int)$ADMIN['id']];
$errors  = [];
$preview = null;
$mode    = isset($_GET['id']) ? 'detail' : (($_GET['action'] ?? '') === 'new' ? 'form' : 'list');
$matId   = (int)($_POST['material_id'] ?? $_GET['material_id'] ?? 0);
$form    = ['request_id' => new_request_id(), 'production_ref' => '', 'notes' => '', 'effective_date' => date('Y-m-d'), 'shift_id' => 'auto', 'items' => []];

// Scan / cari kode QR-barcode wadah: langsung memilih bahan + sumber stok + wadah yang dipindai.
$scanCode = input_str('qr', 120, 'get');
$scan = null;
$scanErr = null;
if (!is_post() && $scanCode !== '' && !isset($_GET['id'])) {
    $mode = 'form';
    $scan = resolve_scan_code($scanCode);
    $scanErr = scan_problem($scan, $scanCode);
    if ($scanErr === null && $scan['material_id']) {
        $matId = (int)$scan['material_id'];
        if ($scan['type'] === 'unit') {
            $form['items'][(int)$scan['unit']['balance_id']] = ['qty' => '', 'unit_id' => (string)$scan['unit']['id']];
        }
    }
}

/** Baris sumber stok yang diisi: [balance_id => ['qty'=>..., 'unit_id'=>...]] */
function issue_items_from_post(): array
{
    $out = [];
    foreach ((array)($_POST['items'] ?? []) as $bid => $it) {
        if (!is_array($it)) {
            continue;
        }
        $q = isset($it['qty']) && is_string($it['qty']) ? trim($it['qty']) : '';
        if ($q === '') {
            continue;
        }
        $out[(int)$bid] = ['qty' => $q, 'unit_id' => isset($it['unit_id']) && is_string($it['unit_id']) ? trim($it['unit_id']) : ''];
    }
    return $out;
}

function issue_service_items(array $items): array
{
    $r = [];
    foreach ($items as $bid => $it) {
        $q = parse_decimal($it['qty']);
        $r[] = ['balance_id' => $bid, 'qty' => $q ?? $it['qty'], 'unit_id' => $it['unit_id'] !== '' ? (int)$it['unit_id'] : null];
    }
    return $r;
}

if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'reverse') {
        $iid = (int)($_POST['id'] ?? 0);
        try {
            StockService::reverseIssue($iid, (string)($_POST['reason'] ?? ''), $actor);
            Flash::add('success', 'Pengeluaran dibatalkan. Stok dan isi wadah dikembalikan ke sumber asal lewat pembalikan ledger.');
        } catch (Throwable $e) {
            Flash::add('error', implode(' ', stock_error_list($e)));
        }
        redirect(self_path() . '?id=' . $iid);
    }
    if ($act === 'preview' || $act === 'post') {
        $mode = 'form';
        $form = ['request_id' => input_str('request_id', 64) ?: new_request_id(), 'production_ref' => input_str('production_ref', 100), 'notes' => input_str('notes', 500),
                 'effective_date' => input_str('effective_date', 10) ?: date('Y-m-d'), 'shift_id' => input_str('shift_id', 8) ?: 'auto', 'items' => issue_items_from_post()];
        $in = ['request_id' => $form['request_id'], 'material_id' => $matId, 'production_ref' => $form['production_ref'], 'notes' => $form['notes'],
               'items' => issue_service_items($form['items']), 'effective_date' => $form['effective_date'], 'shift_id' => $form['shift_id']];
        if ($act === 'preview') {
            try {
                $preview = StockService::dryRun(fn() => StockService::postIssue($in, $actor));
            } catch (Throwable $e) {
                $errors = stock_error_list($e);
            }
        } else {
            try {
                $res = Idempotency::run($form['request_id'], 'admin.issue', $in, 'ADMIN', (int)$ADMIN['id'], fn() => StockService::postIssue($in, $actor));
                Flash::add($res['replay'] ? 'info' : 'success', $res['replay']
                    ? 'Pengeluaran ini sudah diposting sebelumnya (permintaan ganda diabaikan, stok tidak berkurang dua kali).'
                    : 'Pengeluaran ' . $res['body']['issue_no'] . ' diposting (' . ($res['body']['shift'] ?? 'di luar shift') . ').');
                redirect(self_path() . '?id=' . (int)$res['body']['id']);
            } catch (Throwable $e) {
                $errors = stock_error_list($e);
            }
        }
    }
}

$data = [];
if ($mode === 'detail') {
    $id = (int)$_GET['id'];
    $i = Database::fetchOne("SELECT i.*, m.code AS mcode, m.name AS mname, u.code AS ucode, s.name AS shift_name, a.full_name AS admin_name, au.full_name AS api_name
        FROM issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id LEFT JOIN shifts s ON s.id = i.shift_id
        LEFT JOIN admins a ON a.id = i.admin_id LEFT JOIN api_users au ON au.id = i.api_user_id WHERE i.id = ?", [$id]);
    if (!$i) {
        Flash::add('error', 'Pengeluaran tidak ditemukan.');
        redirect(self_path());
    }
    $data['i'] = $i;
    $data['items'] = Database::fetchAll("SELECT it.qty, su.label, su.qr_code, sp.name AS sname, w.code AS wcode, l.code AS lcode FROM issue_items it
        JOIN stock_balances b ON b.id = it.balance_id LEFT JOIN suppliers sp ON sp.id = b.supplier_id JOIN warehouses w ON w.id = b.warehouse_id
        LEFT JOIN locations l ON l.id = b.location_id LEFT JOIN stock_units su ON su.id = it.stock_unit_id WHERE it.issue_id = ? ORDER BY it.id", [$id]);
} elseif ($mode === 'form' && $matId > 0) {
    $data['material'] = Database::fetchOne('SELECT m.id, m.code, m.name, u.code AS ucode FROM materials m JOIN units u ON u.id = m.unit_id WHERE m.id = ? AND m.is_active = 1', [$matId]);
    if ($data['material']) {
        $data['balances'] = Database::fetchAll("SELECT b.id, b.qty, sp.name AS sname, w.code AS wcode, l.code AS lcode FROM stock_balances b
            LEFT JOIN suppliers sp ON sp.id = b.supplier_id JOIN warehouses w ON w.id = b.warehouse_id LEFT JOIN locations l ON l.id = b.location_id
            WHERE b.material_id = ? AND b.qty > 0 AND b.quality_status = 'LAYAK' ORDER BY sp.name, w.code, l.code", [$matId]);
        $units = [];
        foreach (Database::fetchAll("SELECT id, balance_id, label, qr_code, qty_remaining FROM stock_units WHERE material_id = ? AND status = 'ACTIVE' AND qty_remaining > 0 ORDER BY id", [$matId]) as $u) {
            $units[(int)$u['balance_id']][] = $u;
        }
        $data['units'] = $units;
    }
} elseif ($mode === 'list') {
    $from = valid_date(input_str('from', 10, 'get'));
    $to = valid_date(input_str('to', 10, 'get'));
    $mat = (int)($_GET['material_id'] ?? 0);
    $sh = input_str('shift', 4, 'get');
    $st = input_str('status', 10, 'get');
    $q = input_str('q', 100, 'get');
    $where = ['1=1'];
    $p = [];
    if ($q !== '') { $like = '%' . addcslashes($q, '%_\\') . '%'; $where[] = '(i.issue_no LIKE ? OR i.production_ref LIKE ?)'; array_push($p, $like, $like); }
    if ($from !== '') { $where[] = 'i.effective_date >= ?'; $p[] = $from; }
    if ($to !== '')   { $where[] = 'i.effective_date <= ?'; $p[] = $to; }
    if ($mat > 0)     { $where[] = 'i.material_id = ?'; $p[] = $mat; }
    if (in_array($sh, ['1', '2', '3'], true)) { $where[] = 's.shift_no = ?'; $p[] = (int)$sh; } elseif ($sh === 'none') { $where[] = 'i.shift_id IS NULL'; }
    if (in_array($st, ['POSTED', 'REVERSED'], true)) { $where[] = 'i.status = ?'; $p[] = $st; }
    $ws = implode(' AND ', $where);
    $total = (int)Database::fetchValue("SELECT COUNT(*) FROM issues i LEFT JOIN shifts s ON s.id = i.shift_id WHERE $ws", $p);
    $pager = new Paginator($total, 25);
    $data['rows'] = Database::fetchAll("SELECT i.id, i.issue_no, i.occurred_at, i.qty_total, i.production_ref, i.status, m.code AS mcode, m.name AS mname, u.code AS ucode,
            s.name AS shift_name, COALESCE(a.full_name, au.full_name) AS who FROM issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id
            LEFT JOIN shifts s ON s.id = i.shift_id LEFT JOIN admins a ON a.id = i.admin_id LEFT JOIN api_users au ON au.id = i.api_user_id WHERE $ws
            ORDER BY i.occurred_at DESC, i.id DESC LIMIT " . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(), $p);
    $data += ['total' => $total, 'pager' => $pager, 'from' => $from, 'to' => $to, 'mat' => $mat, 'sh' => $sh, 'st' => $st, 'q' => $q];
}

$title = $mode === 'form' ? 'Pengeluaran Manual ke Produksi' : ($mode === 'detail' ? 'Detail Pengeluaran' : 'Bahan Keluar ke Produksi');
render_page($title, 'pengeluaran', function () use ($mode, $data, $errors, $form, $preview, $matId, $scan, $scanErr, $scanCode) {
    if ($mode === 'list'): ?>
       <section class="card scan-card"><h2 class="card-title">Scan / cari QR wadah untuk pengeluaran</h2>
            <?= scan_box_html(['action' => 'new'], '', 'Scan QR pada label pallet/nicktanner: bahan, sumber stok, dan wadah terpilih otomatis, tinggal isi jumlah keluar.') ?></section>
        <section class="card">
            <form method="get" class="filters filters-wide">
                <label class="field"><span>Cari (no., referensi produksi)</span><input type="search" name="q" value="<?= e($data['q']) ?>"></label>
                <label class="field"><span>Bahan</span><?= html_select('material_id', opts_materials(false), $data['mat'], 'Semua') ?></label>
                <label class="field"><span>Shift</span><?= html_select('shift', ['1' => 'Shift 1', '2' => 'Shift 2', '3' => 'Shift 3', 'none' => 'Di luar shift'], $data['sh'], 'Semua') ?></label>
                <label class="field"><span>Dari</span><input type="date" name="from" value="<?= e($data['from']) ?>"></label>
                <label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($data['to']) ?>"></label>
                <label class="field"><span>Status</span><?= html_select('status', ['POSTED' => 'Diposting', 'REVERSED' => 'Dibatalkan'], $data['st'], 'Semua') ?></label>
                <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a>
                    <a class="btn btn-primary" href="?action=new">+ Pengeluaran Manual</a></div>
            </form>
            <?php if (!$data['rows']): ?>
                <div class="empty">Belum ada pengeluaran<?= ($data['q'] || $data['from'] || $data['to'] || $data['mat'] || $data['sh'] || $data['st']) ? ' yang cocok dengan filter' : '' ?>.</div>
            <?php else: ?>
                <div class="table-wrap"><table class="table"><thead><tr><th>No.</th><th>Waktu</th><th>Bahan</th><th>Jumlah</th><th>Shift</th><th>Ref. produksi</th><th>Petugas</th><th>Status</th></tr></thead><tbody>
                <?php foreach ($data['rows'] as $r): ?>
                    <tr><td><a href="?id=<?= (int)$r['id'] ?>"><?= e($r['issue_no']) ?></a></td><td class="nowrap"><?= e(fmt_datetime($r['occurred_at'])) ?></td>
                        <td><strong><?= e($r['mcode']) ?></strong><br><small class="muted"><?= e($r['mname']) ?></small></td>
                        <td class="nowrap"><?= e(fmt_qty($r['qty_total'])) ?> <?= e($r['ucode']) ?></td><td><?= e($r['shift_name'] ?: 'di luar shift') ?></td>
                        <td><?= e($r['production_ref'] ?: '-') ?></td><td><?= e($r['who'] ?: '-') ?></td>
                        <td><?= $r['status'] === 'POSTED' ? '<span class="badge badge-aman">Diposting</span>' : '<span class="badge badge-gray">Dibatalkan</span>' ?></td></tr>
                <?php endforeach; ?></tbody></table></div>
                <div class="table-foot"><span class="muted"><?= e(fmt_number($data['total'])) ?> pengeluaran</span><?= $data['pager']->links() ?></div>
            <?php endif; ?>
        </section>
    <?php elseif ($mode === 'detail'): $i = $data['i']; ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <div class="grid-2">
            <section class="card">
                <h2 class="card-title"><?= e($i['issue_no']) ?> <?= $i['status'] === 'POSTED' ? '<span class="badge badge-aman">Diposting</span>' : '<span class="badge badge-gray">Dibatalkan</span>' ?></h2>
                <dl class="kv"><dt>Waktu</dt><dd><?= e(fmt_datetime($i['occurred_at'])) ?></dd><dt>Bahan</dt><dd><?= e($i['mcode'] . ' — ' . $i['mname']) ?></dd>
                    <dt>Jumlah</dt><dd><?= e(fmt_qty($i['qty_total'])) ?> <?= e($i['ucode']) ?></dd><dt>Shift (server)</dt><dd><?= e($i['shift_name'] ?: 'di luar cakupan shift') ?></dd>
                    <dt>Ref. produksi</dt><dd><?= e($i['production_ref'] ?: '-') ?></dd><dt>Petugas</dt><dd><?= e($i['admin_name'] ?: ($i['api_name'] ?: '-')) ?></dd><dt>Keterangan</dt><dd><?= e($i['notes'] ?: '-') ?></dd>
                    <?php if ($i['status'] === 'REVERSED'): ?><dt>Dibatalkan</dt><dd><?= e(fmt_datetime($i['reversed_at'])) ?> — <?= e($i['reverse_reason']) ?></dd><?php endif; ?></dl>
                <?php if ($i['status'] === 'POSTED'): ?>
                    <form method="post" class="cancel-box" data-confirm="Batalkan pengeluaran ini? Stok dan isi wadah dikembalikan ke sumber asal lewat pembalikan ledger.">
                        <?= Csrf::field() ?><input type="hidden" name="action" value="reverse"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
                        <label class="field"><span>Alasan pembatalan</span><input type="text" name="reason" required minlength="3" maxlength="255"></label>
                        <button class="btn btn-ghost" type="submit">Batalkan Pengeluaran</button>
                    </form>
                <?php endif; ?>
            </section>
            <section class="card"><h2 class="card-title">Sumber stok yang dikurangi</h2>
                <div class="table-wrap"><table class="table"><thead><tr><th>Supplier</th><th>Gudang / lokasi</th><th>Pallet / QR</th><th>Jumlah</th></tr></thead><tbody>
                <?php foreach ($data['items'] as $it): ?>
                    <tr><td><?= e($it['sname'] ?: '-') ?></td><td><?= e($it['wcode'] . ($it['lcode'] ? ' · ' . $it['lcode'] : '')) ?></td><td><strong><?= e($it['label'] ?: '-') ?></strong><br><code><?= e($it['qr_code'] ?: '-') ?></code></td><td><?= e(fmt_qty($it['qty'])) ?></td></tr>
                <?php endforeach; ?></tbody></table></div></section>
        </div>
    <?php else: ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <?php if ($errors): ?><div class="alert alert-error" role="alert"><ul class="plain-list"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <section class="card form-card wide">
            <h2 class="card-title">1. Scan QR wadah atau pilih bahan</h2>
            <?= scan_box_html(['action' => 'new'], $scanCode, 'Scan/ketik kode QR atau barcode pallet/nicktanner. Kode bahan juga diterima.') ?>
            <?php if ($scanErr): ?><div class="alert alert-error" role="alert"><?= e($scanErr) ?></div><?php endif; ?>
            <?php if ($scan && $scan['type'] === 'unit' && !$scanErr): ?><?= scan_unit_card_html($scan['unit']) ?><?php endif; ?>
            <p class="hint" style="margin-top:14px">Atau pilih bahan secara manual:</p>
            <form method="get" class="inline-form"><input type="hidden" name="action" value="new">
                <?= html_select('material_id', opts_materials(), $matId, '— pilih bahan —', 'required') ?> <button class="btn btn-ghost" type="submit">Tampilkan sumber stok</button></form>
        </section>
        <?php if ($matId > 0 && empty($data['material'])): ?>
            <div class="alert alert-error">Bahan tidak ditemukan atau nonaktif.</div>
        <?php elseif ($matId > 0): $mat = $data['material']; ?>
            <?php if ($preview): ?>
                <section class="card summary"><h2 class="card-title">Ringkasan — periksa sebelum diposting</h2>
                    <dl class="kv"><dt>Bahan</dt><dd><?= e($mat['code'] . ' — ' . $mat['name']) ?></dd><dt>Jumlah keluar</dt><dd><?= e(fmt_qty($preview['qty_total'])) ?> <?= e($mat['ucode']) ?></dd>
                        <dt>Tanggal transaksi</dt><dd><?= e($form['effective_date']) ?></dd><dt>Shift</dt><dd><?= e($preview['shift'] ?? 'di luar cakupan shift') ?></dd></dl>
                    <form method="post" data-confirm="Posting pengeluaran ini? Stok akan berkurang.">
                        <?= Csrf::field() ?><input type="hidden" name="action" value="post"><input type="hidden" name="material_id" value="<?= (int)$matId ?>">
                        <input type="hidden" name="request_id" value="<?= e($form['request_id']) ?>"><input type="hidden" name="production_ref" value="<?= e($form['production_ref']) ?>"><input type="hidden" name="notes" value="<?= e($form['notes']) ?>"><input type="hidden" name="effective_date" value="<?= e($form['effective_date']) ?>"><input type="hidden" name="shift_id" value="<?= e($form['shift_id']) ?>">
                        <?php foreach ($form['items'] as $bid => $it): ?><input type="hidden" name="items[<?= (int)$bid ?>][qty]" value="<?= e($it['qty']) ?>"><input type="hidden" name="items[<?= (int)$bid ?>][unit_id]" value="<?= e($it['unit_id']) ?>"><?php endforeach; ?>
                        <button class="btn btn-primary" type="submit">Posting Pengeluaran</button>
                    </form></section>
            <?php endif; ?>
            <section class="card">
                <h2 class="card-title">2. Pilih sumber stok &amp; jumlah — <?= e($mat['code']) ?> (<?= e($mat['ucode']) ?>)</h2>
                <?php if (empty($data['balances'])): ?>
                    <div class="empty">Tidak ada stok LAYAK untuk bahan ini.</div>
                <?php else: ?>
                    <p class="hint">Supplier berbeda tidak pernah dicampur otomatis: isi jumlah pada baris sumber yang benar. Pilih wadah tertentu bila perlu; kosong = FIFO (wadah terlama lebih dulu). Gunakan kolom pencarian QR/pallet untuk memilih wadah hasil scan.</p>
                    <form method="post" autocomplete="off" id="issue-form">
                        <?= Csrf::field() ?><input type="hidden" name="action" value="preview"><input type="hidden" name="material_id" value="<?= (int)$matId ?>"><input type="hidden" name="request_id" value="<?= e($form['request_id']) ?>">
                        <div class="table-wrap"><table class="table table-input"><thead><tr><th>Supplier</th><th>Gudang / lokasi</th><th>Tersedia</th><th>Wadah (opsional)</th><th>Jumlah keluar</th></tr></thead><tbody>
                        <?php foreach ($data['balances'] as $b): $bid = (int)$b['id']; $uopts = []; foreach ($data['units'][$bid] ?? [] as $u) { $uopts[$u['id']] = $u['label'] . ' · QR ' . $u['qr_code'] . ' — sisa ' . fmt_qty($u['qty_remaining']); } ?>
                            <tr<?= ($scan && $scan['type'] === 'unit' && !$scanErr && (int)$scan['unit']['balance_id'] === $bid) ? ' class="row-picked"' : '' ?>><td><?= e($b['sname'] ?: '(tanpa rincian supplier)') ?></td><td><?= e($b['wcode'] . ($b['lcode'] ? ' · ' . $b['lcode'] : '')) ?></td>
                                <td class="nowrap"><strong><?= e(fmt_qty($b['qty'])) ?></strong></td>
                                <td><?= $uopts ? html_select("items[$bid][unit_id]", $uopts, $form['items'][$bid]['unit_id'] ?? '', 'FIFO (otomatis)') : '<span class="muted">-</span>' ?></td>
                                <td><input type="text" inputmode="decimal" name="items[<?= $bid ?>][qty]" value="<?= e($form['items'][$bid]['qty'] ?? '') ?>" size="12"></td></tr>
                        <?php endforeach; ?></tbody></table></div>
                        <div class="form-grid" style="margin-top:12px">
                            <label class="field"><span>Tanggal transaksi</span><input type="date" name="effective_date" value="<?= e($form['effective_date']) ?>" required></label>
                            <label class="field"><span>Shift (opsional)</span><?= html_select('shift_id', ['auto' => 'Otomatis berdasarkan jam', '1' => 'Shift 1', '2' => 'Shift 2', '3' => 'Shift 3'], $form['shift_id'], 'Pilih shift') ?></label>
                            <label class="field"><span>Referensi produksi (opsional)</span><input type="text" name="production_ref" value="<?= e($form['production_ref']) ?>" maxlength="100"></label>
                            <label class="field"><span>Keterangan</span><input type="text" name="notes" value="<?= e($form['notes']) ?>" maxlength="500"></label>
                        </div>
                        <div class="form-actions"><button class="btn btn-primary" type="submit">Periksa &amp; Lihat Ringkasan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Batal</a></div>
                    </form>
<?php endif; ?>
            </section>
            
        <?php endif; ?>
    <?php endif;
});
