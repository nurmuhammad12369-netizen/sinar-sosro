<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$actor   = ['admin_id' => (int)$ADMIN['id']];
$errors  = [];
$preview = null;
$mode    = isset($_GET['id']) ? 'detail' : (($_GET['action'] ?? '') === 'new' ? 'form' : 'list');
$type    = ($_POST['type'] ?? $_GET['type'] ?? 'INTERNAL') === 'RETURN_PRODUCTION' ? 'RETURN_PRODUCTION' : 'INTERNAL';
$matId   = (int)($_POST['material_id'] ?? $_GET['material_id'] ?? 0);
$form    = ['request_id' => new_request_id(), 'to_warehouse_id' => '', 'to_location_id' => '', 'production_ref' => '', 'notes' => '', 'source_issue_id' => '', 'items' => []];

// Scan / cari kode QR-barcode wadah: memilih bahan, sumber stok, dan wadah (transfer internal),
// atau bahan + supplier + pengeluaran asal terakhir wadah tersebut (sisa produksi).
$scanCode = input_str('qr', 120, 'get');
$scan = null;
$scanErr = null;
if (!is_post() && $scanCode !== '' && !isset($_GET['id'])) {
    $mode = 'form';
    $scan = resolve_scan_code($scanCode);
    $scanErr = scan_problem($scan, $scanCode);
    if ($type === 'RETURN_PRODUCTION' && $scan['type'] === 'unit' && $scanErr !== null && (float)$scan['unit']['qty_remaining'] <= 0 && $scan['unit']['status'] !== 'VOID') {
        $scanErr = null;   // sisa produksi boleh memakai wadah yang sudah kosong: wadah asal pengeluaran
    }
    if ($scanErr === null && $scan['material_id']) {
        $matId = (int)$scan['material_id'];
        if ($scan['type'] === 'unit' && $type === 'INTERNAL') {
            $form['items'][(int)$scan['unit']['balance_id']] = ['qty' => '', 'unit_id' => (string)$scan['unit']['id']];
        } elseif ($scan['type'] === 'unit') {
            $form['items'][(int)$scan['unit']['id']] = ['unit_id' => (string)$scan['unit']['id'], 'qty' => '', 'supplier_id' => ''];
            $iid = Database::fetchValue("SELECT i.id FROM issue_items it JOIN issues i ON i.id = it.issue_id WHERE it.stock_unit_id = ? AND i.status = 'POSTED' ORDER BY i.id DESC LIMIT 1", [(int)$scan['unit']['id']]);
            $form['source_issue_id'] = $iid ? (string)$iid : '';
        }
    }
}

/** INTERNAL: items[balance_id] => [qty, unit_id]. RETURN (sisa produksi): items[unit_id] => [qty, unit_id]; items[0] = bagian tanpa QR (+ supplier_id). */
function transfer_items_from_post(string $type): array
{
    $out = [];
    foreach ((array)($_POST['items'] ?? []) as $k => $it) {
        if (!is_array($it)) {
            continue;
        }
        $row = [];
        foreach (['qty', 'unit_id', 'supplier_id', 'container_capacity', 'container_manual'] as $f) {
            $v = $it[$f] ?? '';
            $row[$f] = is_string($v) ? mb_substr(trim($v), 0, $f === 'container_manual' ? 2000 : 60) : '';
        }
        if ($row['qty'] === '') {
            continue;
        }
        $out[(int)$k] = $row;
    }
    return $out;
}

function transfer_service_items(string $type, array $items): array
{
    $r = [];
    foreach ($items as $k => $it) {
        $q = parse_decimal($it['qty']);
        $c = parse_decimal($it['container_capacity']);
        if ($type === 'INTERNAL') {
            $r[] = ['balance_id' => $k, 'qty' => $q ?? $it['qty'], 'unit_id' => $it['unit_id'] !== '' ? (int)$it['unit_id'] : null];
        } else {
            $r[] = ['unit_id' => $it['unit_id'] !== '' ? (int)$it['unit_id'] : null, 'supplier_id' => $it['supplier_id'] !== '' ? (int)$it['supplier_id'] : null, 'qty' => $q ?? $it['qty']];
        }
    }
    return $r;
}

if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'preview' || $act === 'post') {
        $mode = 'form';
        $form = ['request_id' => input_str('request_id', 64) ?: new_request_id(), 'to_warehouse_id' => input_str('to_warehouse_id', 10), 'to_location_id' => input_str('to_location_id', 10),
                 'production_ref' => input_str('production_ref', 100), 'notes' => input_str('notes', 500), 'source_issue_id' => input_str('source_issue_id', 12),
                 'items' => transfer_items_from_post($type)];
        $in = ['request_id' => $form['request_id'], 'type' => $type, 'material_id' => $matId, 'to_warehouse_id' => $form['to_warehouse_id'], 'to_location_id' => $form['to_location_id'] ?: null,
               'production_ref' => $form['production_ref'], 'notes' => $form['notes'], 'source_issue_id' => $form['source_issue_id'] ?: null, 'items' => transfer_service_items($type, $form['items'])];
        if ($act === 'preview') {
            try {
                $preview = StockService::dryRun(fn() => StockService::postTransfer($in, $actor));
            } catch (Throwable $e) {
                $errors = stock_error_list($e);
            }
        } else {
            try {
                $res = Idempotency::run($form['request_id'], 'admin.transfer', $in, 'ADMIN', (int)$ADMIN['id'], fn() => StockService::postTransfer($in, $actor));
                Flash::add($res['replay'] ? 'info' : 'success', $res['replay'] ? 'Transfer ini sudah diposting sebelumnya (permintaan ganda diabaikan).' : 'Transfer ' . $res['body']['transfer_no'] . ' berhasil diposting.');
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
    $t = Database::fetchOne("SELECT t.*, m.code AS mcode, m.name AS mname, u.code AS ucode, w.code AS wcode, l.code AS lcode, i.issue_no, COALESCE(a.full_name, au.full_name) AS who
        FROM transfers t JOIN materials m ON m.id = t.material_id JOIN units u ON u.id = t.unit_id JOIN warehouses w ON w.id = t.to_warehouse_id LEFT JOIN locations l ON l.id = t.to_location_id
        LEFT JOIN issues i ON i.id = t.source_issue_id LEFT JOIN admins a ON a.id = t.admin_id LEFT JOIN api_users au ON au.id = t.api_user_id WHERE t.id = ?", [$id]);
    if (!$t) {
        Flash::add('error', 'Transfer tidak ditemukan.');
        redirect(self_path());
    }
    $data['t'] = $t;
    $data['items'] = Database::fetchAll("SELECT ti.qty, su.label, su.qr_code, sp.name AS sname, fw.code AS fwcode, fl.code AS flcode, tw.code AS twcode, tl.code AS tlcode, b.quality_status
        FROM transfer_items ti LEFT JOIN stock_balances fb ON fb.id = ti.from_balance_id LEFT JOIN warehouses fw ON fw.id = fb.warehouse_id LEFT JOIN locations fl ON fl.id = fb.location_id
        JOIN stock_balances b ON b.id = COALESCE(ti.to_balance_id, ti.from_balance_id) LEFT JOIN suppliers sp ON sp.id = b.supplier_id JOIN warehouses tw ON tw.id = b.warehouse_id
        LEFT JOIN locations tl ON tl.id = b.location_id LEFT JOIN stock_units su ON su.id = ti.stock_unit_id WHERE ti.transfer_id = ? ORDER BY ti.id", [$id]);
} elseif ($mode === 'form' && $matId > 0) {
    $data['material'] = Database::fetchOne('SELECT m.id, m.code, m.name, u.code AS ucode FROM materials m JOIN units u ON u.id = m.unit_id WHERE m.id = ? AND m.is_active = 1', [$matId]);
    if ($data['material'] && $type === 'INTERNAL') {
        $data['balances'] = Database::fetchAll("SELECT b.id, b.qty, b.quality_status, sp.name AS sname, w.code AS wcode, l.code AS lcode FROM stock_balances b LEFT JOIN suppliers sp ON sp.id = b.supplier_id
            JOIN warehouses w ON w.id = b.warehouse_id LEFT JOIN locations l ON l.id = b.location_id WHERE b.material_id = ? AND b.qty > 0 ORDER BY sp.name, w.code, l.code", [$matId]);
        $units = [];
        foreach (Database::fetchAll("SELECT id, balance_id, label, qr_code, qty_remaining FROM stock_units WHERE material_id = ? AND status = 'ACTIVE' AND qty_remaining > 0 ORDER BY id", [$matId]) as $u) {
            $units[(int)$u['balance_id']][] = $u;
        }
        $data['units'] = $units;
    } elseif ($data['material']) {
        $data['issues'] = array_column(Database::fetchAll("SELECT i.id, CONCAT(i.issue_no, ' — ', DATE_FORMAT(i.effective_date, '%d/%m/%Y'), ' — ', COALESCE(sh.name, 'shift otomatis/tidak terpetakan'), ' — ', FORMAT(i.qty_total, 0), ' — QR: ', COALESCE(NULLIF(qr.qr_list, ''), 'lihat rincian pengeluaran')) AS label
            FROM issues i LEFT JOIN shifts sh ON sh.id = i.shift_id
            LEFT JOIN (SELECT it.issue_id, GROUP_CONCAT(DISTINCT su.qr_code ORDER BY su.qr_code SEPARATOR ', ') AS qr_list
                       FROM issue_items it LEFT JOIN stock_units su ON su.id = it.stock_unit_id GROUP BY it.issue_id) qr ON qr.issue_id = i.id
            WHERE i.material_id = ? AND i.status = 'POSTED' ORDER BY i.id DESC LIMIT 100", [$matId]), 'label', 'id');
        $data['suppliers'] = opts_suppliers(false);
        $sel = (int)($form['source_issue_id'] ?: ($_GET['issue'] ?? 0));
        if ($sel > 0) {
            $form['source_issue_id'] = (string)$sel;
            $data['issue_units'] = Database::fetchAll("SELECT ii.stock_unit_id AS uid, COALESCE(su.label, '(tanpa QR)') AS label, su.qr_code, SUM(ii.qty) AS issued,
                    COALESCE(su.qty_remaining, 0) AS remaining,
                    (SELECT COALESCE(SUM(ti.qty), 0) FROM transfer_items ti JOIN transfers t ON t.id = ti.transfer_id WHERE t.source_issue_id = ii.issue_id AND t.transfer_type = 'RETURN_PRODUCTION' AND t.status = 'POSTED'
                        AND ((ii.stock_unit_id IS NULL AND ti.stock_unit_id IS NULL) OR ti.stock_unit_id = ii.stock_unit_id)) AS returned
                FROM issue_items ii LEFT JOIN stock_units su ON su.id = ii.stock_unit_id WHERE ii.issue_id = ? GROUP BY ii.stock_unit_id, su.label, su.qr_code, su.qty_remaining, ii.issue_id ORDER BY su.label", [$sel]);
        }
    }
} elseif ($mode === 'list') {
    $from = valid_date(input_str('from', 10, 'get'));
    $to = valid_date(input_str('to', 10, 'get'));
    $mat = (int)($_GET['material_id'] ?? 0);
    $ty = input_str('type', 20, 'get');
    $where = ['1=1'];
    $p = [];
    if ($from !== '') { $where[] = 't.effective_date >= ?'; $p[] = $from; }
    if ($to !== '')   { $where[] = 't.effective_date <= ?'; $p[] = $to; }
    if ($mat > 0)     { $where[] = 't.material_id = ?'; $p[] = $mat; }
    if (in_array($ty, ['INTERNAL', 'RETURN_PRODUCTION'], true)) { $where[] = 't.transfer_type = ?'; $p[] = $ty; }
    $ws = implode(' AND ', $where);
    $total = (int)Database::fetchValue("SELECT COUNT(*) FROM transfers t WHERE $ws", $p);
    $pager = new Paginator($total, 25);
    $data['rows'] = Database::fetchAll("SELECT t.id, t.transfer_no, t.transfer_type, t.occurred_at, t.qty_total, t.production_ref, t.status, m.code AS mcode, m.name AS mname, u.code AS ucode, w.code AS wcode,
            COALESCE(a.full_name, au.full_name) AS who FROM transfers t JOIN materials m ON m.id = t.material_id JOIN units u ON u.id = t.unit_id JOIN warehouses w ON w.id = t.to_warehouse_id
            LEFT JOIN admins a ON a.id = t.admin_id LEFT JOIN api_users au ON au.id = t.api_user_id WHERE $ws ORDER BY t.occurred_at DESC, t.id DESC LIMIT " . (int)$pager->perPage . ' OFFSET ' . (int)$pager->offset(), $p);
    $data += ['total' => $total, 'pager' => $pager, 'from' => $from, 'to' => $to, 'mat' => $mat, 'ty' => $ty];
}

$title = $mode === 'form' ? 'Transfer Baru' : ($mode === 'detail' ? 'Detail Transfer' : 'Transfer Bahan / Sisa Produksi');
render_page($title, 'transfer', function () use ($mode, $data, $errors, $form, $preview, $matId, $type, $scan, $scanErr, $scanCode) {
    if ($mode === 'list'): ?>
       <section class="card scan-card"><h2 class="card-title">Scan / cari QR wadah</h2>
            <?= scan_box_html(['action' => 'new'], '', 'Scan QR pallet/nicktanner untuk memulai transfer internal atau mencatat sisa produksi.', html_select('type', ['INTERNAL' => 'Transfer internal', 'RETURN_PRODUCTION' => 'Sisa produksi'], 'INTERNAL')) ?></section>
        <section class="card">
            <form method="get" class="filters filters-wide">
                <label class="field"><span>Jenis</span><?= html_select('type', ['INTERNAL' => 'Transfer internal', 'RETURN_PRODUCTION' => 'Sisa produksi'], $data['ty'], 'Semua') ?></label>
                <label class="field"><span>Bahan</span><?= html_select('material_id', opts_materials(false), $data['mat'], 'Semua') ?></label>
                <label class="field"><span>Dari</span><input type="date" name="from" value="<?= e($data['from']) ?>"></label>
                <label class="field"><span>Sampai</span><input type="date" name="to" value="<?= e($data['to']) ?>"></label>
                <div class="filters-actions"><button class="btn btn-primary" type="submit">Terapkan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Reset</a>
                    <a class="btn btn-primary" href="?action=new&type=INTERNAL">+ Transfer Internal</a><a class="btn btn-primary" href="?action=new&type=RETURN_PRODUCTION">+ Sisa Produksi</a></div>
            </form>
            <?php if (!$data['rows']): ?><div class="empty">Belum ada transfer<?= ($data['ty'] || $data['mat'] || $data['from'] || $data['to']) ? ' yang cocok dengan filter' : '' ?>.</div>
            <?php else: ?>
                <div class="table-wrap"><table class="table"><thead><tr><th>No.</th><th>Waktu</th><th>Jenis</th><th>Bahan</th><th>Jumlah</th><th>Tujuan</th><th>Ref. produksi</th><th>Petugas</th></tr></thead><tbody>
                <?php foreach ($data['rows'] as $r): ?>
                    <tr><td><a href="?id=<?= (int)$r['id'] ?>"><?= e($r['transfer_no']) ?></a></td><td class="nowrap"><?= e(fmt_datetime($r['occurred_at'])) ?></td>
                        <td><?= $r['transfer_type'] === 'INTERNAL' ? '<span class="badge badge-waspada">Internal</span>' : '<span class="badge badge-aman">Sisa produksi</span>' ?></td>
                        <td><strong><?= e($r['mcode']) ?></strong><br><small class="muted"><?= e($r['mname']) ?></small></td><td class="nowrap"><?= e(fmt_qty($r['qty_total'])) ?> <?= e($r['ucode']) ?></td>
                        <td><?= e($r['wcode']) ?></td><td><?= e($r['production_ref'] ?: '-') ?></td><td><?= e($r['who'] ?: '-') ?></td></tr>
                <?php endforeach; ?></tbody></table></div>
                <div class="table-foot"><span class="muted"><?= e(fmt_number($data['total'])) ?> transfer</span><?= $data['pager']->links() ?></div>
            <?php endif; ?>
        </section>
    <?php elseif ($mode === 'detail'): $t = $data['t']; ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <section class="card">
            <h2 class="card-title"><?= e($t['transfer_no']) ?> <?= $t['transfer_type'] === 'INTERNAL' ? '<span class="badge badge-waspada">Internal</span>' : '<span class="badge badge-aman">Sisa produksi</span>' ?></h2>
            <dl class="kv"><dt>Waktu</dt><dd><?= e(fmt_datetime($t['occurred_at'])) ?></dd><dt>Bahan</dt><dd><?= e($t['mcode'] . ' — ' . $t['mname']) ?></dd>
                <dt>Jumlah</dt><dd><?= e(fmt_qty($t['qty_total'])) ?> <?= e($t['ucode']) ?></dd><dt>Tujuan</dt><dd><?= e($t['wcode'] . ($t['lcode'] ? ' · ' . $t['lcode'] : '')) ?></dd>
                <?php if ($t['source_issue_id']): ?><dt>Pengeluaran asal</dt><dd><a href="<?= e(url('admin/inventory/pengeluaran.php?id=' . (int)$t['source_issue_id'])) ?>"><?= e($t['issue_no']) ?></a></dd><?php endif; ?>
                <dt>Ref. produksi</dt><dd><?= e($t['production_ref'] ?: '-') ?></dd><dt>Petugas</dt><dd><?= e($t['who'] ?: '-') ?></dd><dt>Keterangan</dt><dd><?= e($t['notes'] ?: '-') ?></dd></dl>
            <div class="table-wrap" style="margin-top:14px"><table class="table"><thead><tr><th>Supplier</th><th>Dari</th><th>Ke</th><th>Wadah</th><th>Jumlah</th></tr></thead><tbody>
            <?php foreach ($data['items'] as $i): ?>
                <tr><td><?= e($i['sname'] ?: '-') ?></td><td><?= $i['fwcode'] ? e($i['fwcode'] . ($i['flcode'] ? ' · ' . $i['flcode'] : '')) : '<span class="muted">produksi</span>' ?></td>
                    <td><?= e($i['twcode'] . ($i['tlcode'] ? ' · ' . $i['tlcode'] : '')) ?></td><td><code><?= e($i['label'] ?: '-') ?></code></td><td><?= e(fmt_qty($i['qty'])) ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
        </section>
    <?php else: ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <?php if ($errors): ?><div class="alert alert-error" role="alert"><ul class="plain-list"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <section class="card form-card wide">
            <h2 class="card-title">1. Scan QR wadah atau pilih jenis dan bahan</h2>
            <?= scan_box_html(['action' => 'new', 'type' => $type], $scanCode, 'Jenis saat ini: ' . ($type === 'INTERNAL' ? 'Transfer internal' : 'Sisa produksi') . '. Scan/ketik QR atau barcode pallet/nicktanner.') ?>
            <?php if ($scanErr): ?><div class="alert alert-error" role="alert"><?= e($scanErr) ?></div><?php endif; ?>
            <?php if ($scan && $scan['type'] === 'unit' && !$scanErr): ?><?= scan_unit_card_html($scan['unit']) ?><?php endif; ?>
            <p class="hint" style="margin-top:14px">Atau pilih secara manual:</p>
            <form method="get" class="inline-form"><input type="hidden" name="action" value="new">
                <?= html_select('type', ['INTERNAL' => 'Transfer internal (antar gudang/lokasi)', 'RETURN_PRODUCTION' => 'Sisa produksi (pengembalian)'], $type) ?>
                <?= html_select('material_id', opts_materials(), $matId, '— pilih bahan —', 'required') ?> <button class="btn btn-ghost" type="submit">Lanjut</button></form>
        </section>
        <?php if ($matId > 0 && empty($data['material'])): ?><div class="alert alert-error">Bahan tidak ditemukan atau nonaktif.</div>
        <?php elseif ($matId > 0): $mat = $data['material']; ?>
            <?php if ($preview): ?>
                <section class="card summary"><h2 class="card-title">Ringkasan — periksa sebelum diposting</h2>
                    <dl class="kv"><dt>Jenis</dt><dd><?= $type === 'INTERNAL' ? 'Transfer internal' : 'Sisa produksi' ?></dd><dt>Bahan</dt><dd><?= e($mat['code'] . ' — ' . $mat['name']) ?></dd>
                        <dt>Jumlah</dt><dd><?= e(fmt_qty($preview['qty_total'])) ?> <?= e($mat['ucode']) ?></dd></dl>
                    <form method="post" data-confirm="Posting transfer ini?">
                        <?= Csrf::field() ?><input type="hidden" name="action" value="post"><input type="hidden" name="type" value="<?= e($type) ?>"><input type="hidden" name="material_id" value="<?= (int)$matId ?>">
                        <?php foreach (['request_id', 'to_warehouse_id', 'to_location_id', 'production_ref', 'notes', 'source_issue_id'] as $k): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($form[$k]) ?>"><?php endforeach; ?>
                        <?php foreach ($form['items'] as $k => $it): foreach ($it as $f => $v): ?><input type="hidden" name="items[<?= (int)$k ?>][<?= e($f) ?>]" value="<?= e($v) ?>"><?php endforeach; endforeach; ?>
                        <button class="btn btn-primary" type="submit">Posting Transfer</button>
                    </form></section>
            <?php endif; ?>
            <section class="card">
                <h2 class="card-title">2. <?= $type === 'INTERNAL' ? 'Pilih sumber, jumlah, dan tujuan' : 'Pilih pengeluaran asal, jumlah, dan tujuan' ?> — <?= e($mat['code']) ?> (<?= e($mat['ucode']) ?>)</h2>
                <form method="post" autocomplete="off">
                    <?= Csrf::field() ?><input type="hidden" name="action" value="preview"><input type="hidden" name="type" value="<?= e($type) ?>"><input type="hidden" name="material_id" value="<?= (int)$matId ?>"><input type="hidden" name="request_id" value="<?= e($form['request_id']) ?>">
                    <?php if ($type === 'INTERNAL'): ?>
                        <?php if (empty($data['balances'])): ?><div class="empty">Tidak ada stok untuk bahan ini.</div><?php else: ?>
                        <div class="table-wrap"><table class="table table-input"><thead><tr><th>Supplier</th><th>Gudang / lokasi asal</th><th>Mutu</th><th>Tersedia</th><th>Wadah (opsional)</th><th>Jumlah pindah</th></tr></thead><tbody>
                        <?php foreach ($data['balances'] as $b): $bid = (int)$b['id']; $uo = []; foreach ($data['units'][$bid] ?? [] as $u) { $uo[$u['id']] = $u['label'] . ' — sisa ' . fmt_qty($u['qty_remaining']); } ?>
                            <tr<?= ($scan && $scan['type'] === 'unit' && !$scanErr && (int)$scan['unit']['balance_id'] === $bid) ? ' class="row-picked"' : '' ?>><td><?= e($b['sname'] ?: '(tanpa rincian)') ?></td><td><?= e($b['wcode'] . ($b['lcode'] ? ' · ' . $b['lcode'] : '')) ?></td><td><?= e($b['quality_status']) ?></td>
                                <td class="num"><strong><?= e(fmt_qty($b['qty'])) ?></strong></td>
                                <td><?= $uo ? html_select("items[$bid][unit_id]", $uo, $form['items'][$bid]['unit_id'] ?? '', 'FIFO (otomatis)') : '<span class="muted">-</span>' ?></td>
                                <td><input type="text" inputmode="decimal" name="items[<?= $bid ?>][qty]" value="<?= e($form['items'][$bid]['qty'] ?? '') ?>" size="12"></td></tr>
                        <?php endforeach; ?></tbody></table></div><?php endif; ?>
                    <?php else: ?>
                        <label class="field"><span>Pengeluaran asal <em class="req">*</em></span><?= html_select('source_issue_id', $data['issues'] ?? [], $form['source_issue_id'], '— pilih pengeluaran —', 'required id="source_issue_id" data-nav-param="issue" data-nav-extra=\'' . e(json_encode(['action' => 'new', 'type' => 'RETURN_PRODUCTION', 'material_id' => (string)(int)$matId])) . '\'') ?>
                            <small class="hint">Daftar menampilkan tanggal transaksi, shift, jumlah, dan QR unit sumber bila tercatat. Jumlah kembali tidak boleh melebihi jumlah yang dikeluarkan.</small></label>
<p class="hint">Sisa produksi dicatat <strong>kembali ke QR wadah yang sama</strong> saat dikeluarkan ke produksi. Tidak ada QR/barcode baru. Scan QR wadah di langkah 1, atau pilih pengeluaran asal lalu isi jumlah per wadah.</p>
                        <?php if (empty($data['issue_units'])): ?><div class="empty">Pilih pengeluaran asal di atas, lalu klik <em>Tampilkan wadah</em> (atau scan QR wadah di langkah 1).</div><?php else: ?>
                        <div class="table-wrap"><table class="table table-input"><thead><tr><th>Wadah (QR)</th><th class="num">Dikeluarkan</th><th class="num">Sudah kembali</th><th class="num">Maks. bisa kembali</th><th>Jumlah kembali</th></tr></thead><tbody>
                        <?php foreach ($data['issue_units'] as $iu): $k = (int)($iu['uid'] ?? 0); $room = max(0, (float)$iu['issued'] - (float)$iu['returned']); $it = $form['items'][$k] ?? []; ?>
                            <tr<?= ($scan && $scan['type'] === 'unit' && !$scanErr && (int)$scan['unit']['id'] === $k) ? ' class="row-picked"' : '' ?>>
                                <td><strong><?= e($iu['label']) ?></strong><?= $iu['qr_code'] ? '<br><small class="muted">' . e($iu['qr_code']) . '</small>' : '' ?></td>
                                <td class="num"><?= e(fmt_qty($iu['issued'])) ?></td><td class="num"><?= e(fmt_qty($iu['returned'])) ?></td><td class="num"><strong><?= e(fmt_qty($room)) ?></strong></td>
                                <td><input type="hidden" name="items[<?= $k ?>][unit_id]" value="<?= $k ?: '' ?>">
                                    <?php if ($k === 0): ?><?= html_select("items[0][supplier_id]", $data['suppliers'] ?? [], $it['supplier_id'] ?? '', '(otomatis)') ?> <?php endif; ?>
                                    <input type="text" inputmode="decimal" name="items[<?= $k ?>][qty]" value="<?= e($it['qty'] ?? '') ?>" size="12"<?= $room <= 0 ? ' disabled' : '' ?>></td></tr>
                        <?php endforeach; ?></tbody></table></div><?php endif; ?>
                    <?php endif; ?>
                    <div class="form-grid" style="margin-top:12px">
                        <label class="field"><span>Gudang tujuan <em class="req">*</em></span><?= html_select('to_warehouse_id', opts_warehouses(), $form['to_warehouse_id'], '— pilih gudang —', 'required') ?></label>
                        <label class="field"><span>Lokasi tujuan (opsional)</span><?= html_select('to_location_id', opts_locations(), $form['to_location_id'], '— tanpa lokasi —') ?></label>
                        <label class="field"><span>Referensi produksi (opsional)</span><input type="text" name="production_ref" value="<?= e($form['production_ref']) ?>" maxlength="100"></label>
                    </div>
                    <label class="field"><span>Keterangan</span><input type="text" name="notes" value="<?= e($form['notes']) ?>" maxlength="500"></label>
                    <div class="form-actions"><button class="btn btn-primary" type="submit">Periksa &amp; Lihat Ringkasan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Batal</a></div>
                </form>
            </section>
        <?php endif; ?>
    <?php endif;
});
