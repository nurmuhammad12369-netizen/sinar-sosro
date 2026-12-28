<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';
require_once APP_PATH . '/core/stock_ui.php';

$actor = ['admin_id' => (int)$ADMIN['id']];
$mode  = isset($_GET['id']) ? 'detail' : 'list';
$sid   = (int)($_GET['id'] ?? 0);

if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    $sid = (int)($_POST['id'] ?? 0);
    try {
        if ($act === 'create') {
            $r = StockOpnameService::create((int)($_POST['warehouse_id'] ?? 0), input_str('notes', 500), $actor);
            Flash::add('success', 'Sesi opname ' . $r['session_no'] . ' dibuat dengan ' . $r['items'] . ' saldo. Saldo sistem dibekukan sebagai pembanding.');
            redirect(self_path() . '?id=' . $r['id']);
        }
        if ($act === 'save' || $act === 'submit') {
            $rows = [];
            foreach ((array)($_POST['physical'] ?? []) as $itemId => $v) {
                $v = is_string($v) ? trim($v) : '';
                $n = $v === '' ? '' : (parse_decimal($v) ?? $v);
                $reason = $_POST['reason'][$itemId] ?? '';
                $rows[(int)$itemId] = ['physical' => $n, 'reason' => is_string($reason) ? $reason : ''];
            }
            StockOpnameService::saveCounts($sid, $rows, input_str('counted_by', 120), $actor);
            if ($act === 'submit') {
                StockOpnameService::submit($sid, $actor);
                Flash::add('success', 'Hitungan diajukan. Menunggu persetujuan admin; saldo sistem belum berubah.');
            } else {
                Flash::add('success', 'Hitungan disimpan.');
            }
        } elseif ($act === 'approve') {
            $r = StockOpnameService::approve($sid, $actor);
            Flash::add('success', 'Opname disetujui. ' . $r['adjustments'] . ' penyesuaian diposting ke ledger.');
        } elseif ($act === 'reopen') {
            StockOpnameService::reopen($sid, $actor);
            Flash::add('info', 'Sesi dikembalikan ke penghitungan.');
        } elseif ($act === 'cancel') {
            StockOpnameService::cancel($sid, input_str('reason', 200) ?: 'tanpa alasan', $actor);
            Flash::add('info', 'Sesi opname dibatalkan. Tidak ada saldo yang berubah.');
        }
    } catch (Throwable $e) {
        foreach (stock_error_list($e) as $msg) {
            Flash::add('error', $msg);
        }
    }
    redirect(self_path() . ($sid > 0 ? '?id=' . $sid : ''));
}

$data = [];
if ($mode === 'detail') {
    $s = Database::fetchOne("SELECT s.*, w.code AS wcode, w.name AS wname, COALESCE(a.full_name, au.full_name) AS admin_name, ap.full_name AS approver FROM stock_opname_sessions s JOIN warehouses w ON w.id = s.warehouse_id
        LEFT JOIN admins a ON a.id = s.admin_id LEFT JOIN api_users au ON au.id = s.api_user_id LEFT JOIN admins ap ON ap.id = s.approved_by_admin_id WHERE s.id = ?", [$sid]);
    if (!$s) {
        Flash::add('error', 'Sesi opname tidak ditemukan.');
        redirect(self_path());
    }
    $data['s'] = $s;
    $data['items'] = Database::fetchAll("SELECT i.id, i.system_qty, i.physical_qty, i.reason, adj.adj_no, m.code AS mcode, m.name AS mname, u.code AS ucode, sp.name AS sname, l.code AS lcode, b.quality_status
        FROM stock_opname_items i JOIN stock_balances b ON b.id = i.balance_id JOIN materials m ON m.id = b.material_id JOIN units u ON u.id = m.unit_id
        LEFT JOIN suppliers sp ON sp.id = b.supplier_id LEFT JOIN locations l ON l.id = b.location_id LEFT JOIN stock_adjustments adj ON adj.id = i.adjustment_id
        WHERE i.session_id = ? ORDER BY m.code, sp.name, l.code, b.quality_status", [$sid]);
} else {
    $data['rows'] = Database::fetchAll("SELECT s.id, s.session_no, s.status, s.created_at, s.approved_at, w.code AS wcode, COALESCE(a.full_name, au.full_name) AS full_name,
            (SELECT COUNT(*) FROM stock_opname_items i WHERE i.session_id = s.id) AS n,
            (SELECT COUNT(*) FROM stock_opname_items i WHERE i.session_id = s.id AND i.physical_qty IS NOT NULL AND i.physical_qty <> i.system_qty) AS ndiff
        FROM stock_opname_sessions s JOIN warehouses w ON w.id = s.warehouse_id LEFT JOIN admins a ON a.id = s.admin_id LEFT JOIN api_users au ON au.id = s.api_user_id ORDER BY s.id DESC LIMIT 100");
}

const OPNAME_STATUS = ['DRAFT' => ['Draft', 'badge-gray'], 'COUNTING' => ['Penghitungan', 'badge-info'], 'PENDING_APPROVAL' => ['Menunggu persetujuan', 'badge-waspada'],
                       'APPROVED' => ['Disetujui', 'badge-aman'], 'CANCELLED' => ['Dibatalkan', 'badge-gray']];
function opname_badge(string $st): string { [$l, $c] = OPNAME_STATUS[$st] ?? [$st, 'badge-gray']; return '<span class="badge ' . e($c) . '">' . e($l) . '</span>'; }

render_page($mode === 'detail' ? 'Stock Opname ' . ($data['s']['session_no'] ?? '') : 'Stock Opname', 'opname', function () use ($mode, $data) {
    if ($mode === 'list'): ?>
        <section class="card">
            <form method="post" class="inline-form" data-confirm="Buat sesi opname baru? Saldo sistem gudang ini dibekukan sebagai pembanding.">
                <?= Csrf::field() ?><input type="hidden" name="action" value="create">
                <?= html_select('warehouse_id', opts_warehouses(), '', '— pilih gudang —', 'required') ?>
                <input type="text" name="notes" placeholder="Catatan (opsional)" maxlength="500" style="max-width:300px"> <button class="btn btn-primary" type="submit">+ Sesi Opname Baru</button>
            </form>
        </section>
        <section class="card">
            <?php if (!$data['rows']): ?><div class="empty">Belum ada sesi opname.</div><?php else: ?>
            <div class="table-wrap"><table class="table"><thead><tr><th>No. Sesi</th><th>Gudang</th><th>Status</th><th>Dibuat</th><th>Baris</th><th>Berselisih</th><th>Disetujui</th></tr></thead><tbody>
            <?php foreach ($data['rows'] as $r): ?>
                <tr><td><a href="?id=<?= (int)$r['id'] ?>"><?= e($r['session_no']) ?></a></td><td><?= e($r['wcode']) ?></td><td><?= opname_badge($r['status']) ?></td><td class="nowrap"><?= e(fmt_datetime($r['created_at'])) ?></td>
                    <td><?= e(fmt_number($r['n'])) ?></td><td><?= (int)$r['ndiff'] > 0 ? '<span class="qty-out">' . e(fmt_number($r['ndiff'])) . '</span>' : '-' ?></td><td class="nowrap"><?= e($r['approved_at'] ? fmt_datetime($r['approved_at']) : '-') ?></td></tr>
            <?php endforeach; ?></tbody></table></div><?php endif; ?>
        </section>
    <?php else: $s = $data['s']; $st = $s['status']; $editable = $st === 'COUNTING';
        $net = []; $nDiff = 0; $nPos = 0; $nNeg = 0;
        foreach ($data['items'] as $i) {
            if ($i['physical_qty'] === null) { continue; }
            $d = Qty::milli($i['physical_qty']) - Qty::milli($i['system_qty']);
            $net[$i['ucode']] = ($net[$i['ucode']] ?? 0) + $d;
            if ($d !== 0) { $nDiff++; $d > 0 ? $nPos++ : $nNeg++; }
        } ?>
        <p class="no-print"><a href="<?= e(self_path()) ?>">&larr; Kembali ke daftar</a></p>
        <section class="card">
            <h2 class="card-title"><?= e($s['session_no']) ?> — Gudang <?= e($s['wcode']) ?> <?= opname_badge($st) ?></h2>
            <dl class="kv"><dt>Dibuat</dt><dd><?= e(fmt_datetime($s['created_at'])) ?> oleh <?= e($s['admin_name']) ?></dd><dt>Petugas pemeriksa</dt><dd><?= e($s['counted_by'] ?: '-') ?></dd>
                <dt>Waktu pemeriksaan</dt><dd><?= e($s['counted_at'] ? fmt_datetime($s['counted_at']) : '-') ?></dd>
                <dt>Persetujuan</dt><dd><?= $s['approved_at'] ? e(fmt_datetime($s['approved_at']) . ' oleh ' . $s['approver']) : '-' ?></dd><dt>Catatan</dt><dd><?= e($s['notes'] ?: '-') ?></dd>
                <dt>Ringkasan selisih</dt><dd><?= e((string)$nDiff) ?> baris (<?= e((string)$nPos) ?> lebih, <?= e((string)$nNeg) ?> kurang)<?php foreach ($net as $u => $v): ?> &middot; <?= e($u) ?>: <span class="<?= $v < 0 ? 'qty-out' : 'qty-in' ?>"><?= $v > 0 ? '+' : '' ?><?= e(Qty::fmt($v)) ?></span><?php endforeach; ?></dd></dl>
        </section>
        <section class="card">
            <form method="post" autocomplete="off">
                <?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                <?php if ($editable): ?><label class="field" style="max-width:360px"><span>Petugas pemeriksa</span><input type="text" name="counted_by" value="<?= e($s['counted_by']) ?>" maxlength="120"></label><?php endif; ?>
                <div class="table-wrap"><table class="table <?= $editable ? 'table-input' : '' ?>"><thead><tr><th>Bahan</th><th>Supplier</th><th>Lokasi</th><th>Mutu</th><th>Saldo sistem</th><th>Hitung fisik</th><th>Selisih</th><th>Alasan selisih</th><?php if ($st === 'APPROVED'): ?><th>Penyesuaian</th><?php endif; ?></tr></thead><tbody>
                <?php foreach ($data['items'] as $i):
                    $d = $i['physical_qty'] === null ? null : Qty::milli($i['physical_qty']) - Qty::milli($i['system_qty']); ?>
                    <tr><td><strong><?= e($i['mcode']) ?></strong><br><small class="muted"><?= e($i['mname']) ?></small></td><td><?= e($i['sname'] ?: '-') ?></td><td><?= e($i['lcode'] ?: '-') ?></td>
                        <td><?= $i['quality_status'] === 'RUSAK' ? '<span class="badge badge-bahaya">RUSAK</span>' : 'LAYAK' ?></td>
                        <td class="num"><?= e(Qty::fmt(Qty::milli($i['system_qty']))) ?> <?= e($i['ucode']) ?></td>
                        <td class="num"><?php if ($editable): ?><input type="text" inputmode="decimal" name="physical[<?= (int)$i['id'] ?>]" value="<?= e(dec_input($i['physical_qty'])) ?>" size="12"><?php else: ?><?= $i['physical_qty'] === null ? '-' : e(Qty::fmt(Qty::milli($i['physical_qty']))) ?><?php endif; ?></td>
                        <td class="num"><?= $d === null ? '-' : ($d === 0 ? '0' : '<span class="' . ($d < 0 ? 'qty-out' : 'qty-in') . '">' . ($d > 0 ? '+' : '') . e(Qty::fmt($d)) . '</span>') ?></td>
                        <td><?php if ($editable): ?><input type="text" name="reason[<?= (int)$i['id'] ?>]" value="<?= e($i['reason']) ?>" maxlength="500" size="26"><?php else: ?><?= e($i['reason'] ?: '-') ?><?php endif; ?></td>
                        <?php if ($st === 'APPROVED'): ?><td><?= e($i['adj_no'] ?: '-') ?></td><?php endif; ?></tr>
                <?php endforeach; ?></tbody></table></div>
                <div class="form-actions no-print">
                    <?php if ($editable): ?>
                        <button class="btn btn-ghost" type="submit" name="action" value="save">Simpan Hitungan</button>
                        <button class="btn btn-primary" type="submit" name="action" value="submit">Simpan &amp; Ajukan Persetujuan</button>
                    <?php endif; ?>
                    <?php if ($st === 'APPROVED' || $st === 'CANCELLED'): ?><button type="button" class="btn btn-ghost" data-print>Cetak Laporan</button><?php endif; ?>
                </div>
            </form>
            <?php if ($st === 'PENDING_APPROVAL'): ?>
                <div class="form-actions no-print">
                    <form method="post" class="inline" data-confirm="Setujui opname dan posting penyesuaian ke ledger? Saldo sistem akan berubah sesuai selisih.">
                        <?= Csrf::field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                        <button class="btn btn-primary" type="submit">Setujui &amp; Posting Penyesuaian</button></form>
                    <form method="post" class="inline">
                        <?= Csrf::field() ?><input type="hidden" name="action" value="reopen"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                        <button class="btn btn-ghost" type="submit">Kembalikan ke Penghitungan</button></form>
                </div>
            <?php endif; ?>
            <?php if (in_array($st, ['COUNTING', 'PENDING_APPROVAL'], true)): ?>
                <form method="post" class="cancel-box no-print" data-confirm="Batalkan sesi opname ini? Tidak ada saldo yang berubah.">
                    <?= Csrf::field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                    <label class="field" style="max-width:420px"><span>Alasan pembatalan</span><input type="text" name="reason" maxlength="200" required></label>
                    <button class="btn btn-ghost" type="submit">Batalkan Sesi</button>
                </form>
            <?php endif; ?>
        </section>
    <?php endif;
});
