<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$actor   = ['admin_id' => (int)$ADMIN['id']];
$errors  = [];
$preview = null;
$mode    = isset($_GET['id']) ? 'detail' : (($_GET['action'] ?? '') === 'new' ? 'form' : 'list');
const OPENING_ROWS = 10;

/** Baca baris dari POST; baris kosong (tanpa bahan dan jumlah) dilewati. */
function opening_rows_from_post(): array
{
    $out = [];
    $raw = $_POST['rows'] ?? [];
    if (!is_array($raw)) {
        return [];
    }
    foreach ($raw as $r) {
        if (!is_array($r)) {
            continue;
        }
        $row = [];
        foreach (['material_id', 'supplier_id', 'warehouse_id', 'location_id', 'quality', 'qty', 'container_capacity', 'container_manual', 'packaging_note'] as $k) {
            $v = $r[$k] ?? '';
            $row[$k] = is_string($v) ? mb_substr(trim($v), 0, $k === 'container_manual' ? 5000 : 255) : '';
        }
        if ($row['material_id'] === '' && $row['qty'] === '') {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}

function opening_service_rows(array $rows): array
{
    return array_map(function ($r) {
        $q = parse_decimal($r['qty']);
        $c = parse_decimal($r['container_capacity']);
        return ['material_id' => $r['material_id'], 'supplier_id' => $r['supplier_id'] ?: null, 'warehouse_id' => $r['warehouse_id'], 'location_id' => $r['location_id'] ?: null,
                'quality' => $r['quality'] ?: 'LAYAK', 'qty' => $q ?? $r['qty'], 'container_capacity' => $r['container_capacity'] === '' ? null : ($c ?? $r['container_capacity']),
                'container_manual' => $r['container_manual'], 'packaging_note' => $r['packaging_note']];
    }, $rows);
}

$head = ['request_id' => new_request_id(), 'effective_date' => date('Y-m-d'), 'physical_check_ref' => '', 'notes' => ''];
$rows = [];

if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'preview' || $act === 'post') {
        $mode = 'form';
        $head = ['request_id' => input_str('request_id', 64) ?: new_request_id(), 'effective_date' => input_str('effective_date', 10),
                 'physical_check_ref' => input_str('physical_check_ref', 150), 'notes' => input_str('notes', 500)];
        $rows = opening_rows_from_post();
        $in = $head + ['items' => opening_service_rows($rows)];
        if ($act === 'preview') {
            try {
                $preview = StockService::dryRun(fn() => StockService::postOpening($in, $actor));
            } catch (Throwable $e) {
                $errors = stock_error_list($e);
            }
        } else {
            try {
                $res = Idempotency::run($head['request_id'], 'admin.opening', $in, 'ADMIN', (int)$ADMIN['id'], fn() => StockService::postOpening($in, $actor));
                Flash::add($res['replay'] ? 'info' : 'success', $res['replay']
                    ? 'Saldo awal ini sudah diposting sebelumnya (permintaan ganda diabaikan).'
                    : 'Saldo awal ' . $res['body']['doc_no'] . ' berhasil diposting (' . $res['body']['items'] . ' baris).');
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
    $d = Database::fetchOne('SELECT o.*, a.full_name AS admin_name FROM opening_balances o JOIN admins a ON a.id = o.admin_id WHERE o.id = ?', [$id]);
    if (!$d) {
        Flash::add('error', 'Dokumen saldo awal tidak ditemukan.');
        redirect(self_path());
    }
    $data['d'] = $d;
    $data['items'] = Database::fetchAll("SELECT i.*, m.code AS mcode, m.name AS mname, u.code AS ucode, s.name AS sname, w.code AS wcode, l.code AS lcode,
            (SELECT COUNT(*) FROM opening_balance_containers c WHERE c.item_id = i.id) AS ncont,
            (SELECT GROUP_CONCAT(c.stock_unit_id ORDER BY c.seq SEPARATOR ',') FROM opening_balance_containers c WHERE c.item_id = i.id AND c.stock_unit_id IS NOT NULL) AS unit_ids
        FROM opening_balance_items i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id LEFT JOIN suppliers s ON s.id = i.supplier_id
        JOIN warehouses w ON w.id = i.warehouse_id LEFT JOIN locations l ON l.id = i.location_id WHERE i.opening_id = ? ORDER BY i.id", [$id]);
} elseif ($mode === 'list') {
    $data['rows'] = Database::fetchAll('SELECT o.id, o.doc_no, o.effective_date, o.entered_at, o.status, o.physical_check_ref, a.full_name,
            (SELECT COUNT(*) FROM opening_balance_items i WHERE i.opening_id = o.id) AS nitems
        FROM opening_balances o JOIN admins a ON a.id = o.admin_id ORDER BY o.effective_date DESC, o.id DESC LIMIT 100');
}
if ($mode === 'form') {
    while (count($rows) < OPENING_ROWS) {
        $rows[] = ['material_id' => '', 'supplier_id' => '', 'warehouse_id' => '', 'location_id' => '', 'quality' => 'LAYAK', 'qty' => '', 'container_capacity' => '', 'container_manual' => '', 'packaging_note' => ''];
    }
}

$title = $mode === 'form' ? 'Saldo Awal Baru' : ($mode === 'detail' ? 'Detail Saldo Awal' : 'Saldo Awal / Stok Pembukaan');
render_page($title, 'saldo-awal', function () use ($mode, $data, $errors, $head, $rows, $preview) {
    if ($mode === 'list'): ?>
       <section class="card">
            <div class="toolbar"><a class="btn btn-primary" href="?action=new">+ Saldo Awal Baru</a></div>
            <?php if (!$data['rows']): ?>
                <div class="empty">Belum ada saldo awal. Klik "Saldo Awal Baru" untuk memasukkan stok fisik gudang saat ini.</div>
            <?php else: ?>
                <div class="table-wrap"><table class="table"><thead><tr><th>No. Dokumen</th><th>Tanggal efektif</th><th>Diinput</th><th>Baris</th><th>Ref. pemeriksaan fisik</th><th>Petugas</th></tr></thead><tbody>
                <?php foreach ($data['rows'] as $r): ?>
                    <tr><td><a href="?id=<?= (int)$r['id'] ?>"><?= e($r['doc_no']) ?></a></td><td><?= e(fmt_date($r['effective_date'])) ?></td><td class="nowrap"><?= e(fmt_datetime($r['entered_at'])) ?></td>
                        <td><?= e(fmt_number($r['nitems'])) ?></td><td><?= e($r['physical_check_ref'] ?: '-') ?></td><td><?= e($r['full_name']) ?></td></tr>
                <?php endforeach; ?></tbody></table></div>
            <?php endif; ?>
        </section>
    <?php elseif ($mode === 'detail'): $d = $data['d']; ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <section class="card">
            <h2 class="card-title"><?= e($d['doc_no']) ?> <span class="badge badge-aman">Diposting</span></h2>
            <dl class="kv"><dt>Tanggal efektif</dt><dd><?= e(fmt_date($d['effective_date'])) ?></dd><dt>Tanggal input</dt><dd><?= e(fmt_datetime($d['entered_at'])) ?></dd>
                <dt>Ref. pemeriksaan fisik</dt><dd><?= e($d['physical_check_ref'] ?: '-') ?></dd><dt>Petugas</dt><dd><?= e($d['admin_name']) ?></dd><dt>Catatan</dt><dd><?= e($d['notes'] ?: '-') ?></dd></dl>
            <?php $openingUnitIds = []; foreach ($data['items'] as $it) { foreach (explode(',', (string)($it['unit_ids'] ?? '')) as $uid) { if ((int)$uid > 0) $openingUnitIds[(int)$uid] = (int)$uid; } } ?>
            <?php if ($openingUnitIds): ?><p><a class="btn btn-primary" href="<?= e(url('admin/inventory/label-wadah.php?ids=' . implode(',', $openingUnitIds))) ?>">Cetak QR semua pallet/nicktanner saldo awal</a></p><?php endif; ?>
            <div class="table-wrap" style="margin-top:14px"><table class="table"><thead><tr><th>Bahan</th><th>Supplier</th><th>Gudang / lokasi</th><th>Mutu</th><th>Jumlah</th><th>Wadah</th></tr></thead><tbody>
            <?php foreach ($data['items'] as $i): ?>
                <tr><td><strong><?= e($i['mcode']) ?></strong><br><small class="muted"><?= e($i['mname']) ?></small></td><td><?= e($i['sname'] ?: '-') ?></td>
                    <td><?= e($i['wcode'] . ($i['lcode'] ? ' · ' . $i['lcode'] : '')) ?></td><td><?= e($i['quality_status']) ?></td>
                    <td class="nowrap"><?= e(fmt_qty($i['qty'])) ?> <?= e($i['ucode']) ?></td><td><?= e(fmt_number($i['ncont'])) ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
        </section>
    <?php else: ?>
        <p><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <?php if ($errors): ?>
            <div class="alert alert-error" role="alert"><ul class="plain-list"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>
        <?php if ($preview): ?>
            <section class="card summary">
                <h2 class="card-title">Ringkasan — periksa sebelum diposting</h2>
                <p>Tanggal efektif: <strong><?= e(fmt_date($head['effective_date'])) ?></strong> &middot; <?= e((string)$preview['items']) ?> baris</p>
                <div class="table-wrap"><table class="table"><thead><tr><th>Bahan</th><th>Mutu</th><th>Jumlah</th><th>Pembagian wadah</th></tr></thead><tbody>
                <?php foreach ($preview['lines'] as $l): ?>
                    <tr><td><strong><?= e($l['material_code']) ?></strong> <small class="muted"><?= e($l['material_name']) ?></small></td><td><?= e($l['quality']) ?></td>
                        <td class="nowrap"><?= e(fmt_qty($l['qty'])) ?> <?= e($l['unit']) ?></td><td><?= e($l['summary']) ?></td></tr>
                <?php endforeach; ?></tbody></table></div>
                <form method="post" data-confirm="Posting saldo awal? Setelah diposting tidak dapat dihapus; koreksi hanya lewat penyesuaian stok.">
                    <?= Csrf::field() ?><input type="hidden" name="action" value="post">
                    <?php foreach ($head as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
                    <?php foreach ($rows as $i => $r): foreach ($r as $k => $v): ?><input type="hidden" name="rows[<?= (int)$i ?>][<?= e($k) ?>]" value="<?= e($v) ?>"><?php endforeach; endforeach; ?>
                    <button class="btn btn-primary" type="submit">Posting Saldo Awal</button>
                </form>
            </section>
        <?php endif; ?>
        <section class="card">
            <h2 class="card-title">Data saldo awal</h2>
            <form method="post" autocomplete="off">
                <?= Csrf::field() ?><input type="hidden" name="action" value="preview"><input type="hidden" name="request_id" value="<?= e($head['request_id']) ?>">
                <div class="form-grid">
                    <label class="field"><span>Tanggal efektif <em class="req">*</em></span><input type="date" name="effective_date" value="<?= e($head['effective_date']) ?>" max="<?= e(date('Y-m-d')) ?>" required></label>
                    <label class="field"><span>Referensi pemeriksaan fisik</span><input type="text" name="physical_check_ref" value="<?= e($head['physical_check_ref']) ?>" maxlength="150" placeholder="mis. BA stock opname 1 Okt 2026"></label>
                </div>
                <label class="field"><span>Catatan</span><input type="text" name="notes" value="<?= e($head['notes']) ?>" maxlength="500"></label>
                <p class="hint">Isi hanya baris yang diperlukan (sampai <?= OPENING_ROWS ?> baris per dokumen). Rincian wadah: kosongkan untuk pembagian otomatis dari kapasitas bahan, atau tulis isi aktual tiap wadah dipisah koma (mis. <code>300000, 300000, 50000</code>).</p>
                <div class="table-wrap"><table class="table table-input">
                    <thead><tr><th>#</th><th>Bahan</th><th>Supplier</th><th>Gudang</th><th>Lokasi</th><th>Mutu</th><th>Jumlah</th><th>Kapasitas/wadah</th><th>Rincian isi wadah</th></tr></thead><tbody>
                    <?php foreach ($rows as $i => $r): $n = "rows[$i]"; ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><?= html_select($n . '[material_id]', opts_materials(), $r['material_id'], '—') ?></td>
                            <td><?= html_select($n . '[supplier_id]', opts_suppliers(), $r['supplier_id'], 'tanpa rincian') ?></td>
                            <td><?= html_select($n . '[warehouse_id]', opts_warehouses(), $r['warehouse_id'], '—') ?></td>
                            <td><?= html_select($n . '[location_id]', opts_locations(), $r['location_id'], '—') ?></td>
                            <td><?= html_select($n . '[quality]', ['LAYAK' => 'LAYAK', 'RUSAK' => 'RUSAK'], $r['quality']) ?></td>
                            <td><input type="text" inputmode="decimal" name="<?= e($n) ?>[qty]" value="<?= e($r['qty']) ?>" size="12"></td>
                            <td><input type="text" inputmode="decimal" name="<?= e($n) ?>[container_capacity]" value="<?= e($r['container_capacity']) ?>" size="9" placeholder="ikut bahan"></td>
                            <td><input type="text" name="<?= e($n) ?>[container_manual]" value="<?= e($r['container_manual']) ?>" size="20" placeholder="opsional"></td>
                        </tr>
                    <?php endforeach; ?></tbody></table></div>
                <div class="form-actions"><button type="submit" class="btn btn-primary">Periksa &amp; Lihat Ringkasan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Batal</a></div>
            </form>
        </section>
    <?php endif;
});
