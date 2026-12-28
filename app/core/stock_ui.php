<?php
declare(strict_types=1);
/** Helper tampilan untuk halaman inventory. Di-require oleh halaman, bukan oleh bootstrap. */

function new_request_id(): string
{
    return bin2hex(random_bytes(16));
}

/** Pesan error ramah dari StockException / lainnya. @return string[] */
function stock_error_list(Throwable $e): array
{
    if ($e instanceof StockException) {
        return $e->errors ?: [$e->getMessage()];
    }
    if ($e instanceof PDOException) {
        log_error($e, 'db');
        return ['Terjadi kesalahan basis data. Transaksi dibatalkan dan tidak ada stok yang berubah.'];
    }
    log_error($e);
    return ['Terjadi kesalahan tak terduga. Transaksi dibatalkan dan tidak ada stok yang berubah.'];
}

function html_select(string $name, array $options, $selected, string $empty = '', string $extra = ''): string
{
    $h = '<select name="' . e($name) . '"' . ($extra !== '' ? ' ' . $extra : '') . '>';
    if ($empty !== '') {
        $h .= '<option value="">' . e($empty) . '</option>';
    }
    foreach ($options as $v => $l) {
        $h .= '<option value="' . e($v) . '"' . ((string)$selected === (string)$v ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    return $h . '</select>';
}

function opts_materials(bool $activeOnly = true): array
{
    return array_column(Database::fetchAll("SELECT m.id, CONCAT(m.code, ' — ', m.name, ' (', u.code, ')') AS label FROM materials m JOIN units u ON u.id = m.unit_id"
        . ($activeOnly ? ' WHERE m.is_active = 1' : '') . ' ORDER BY m.code'), 'label', 'id');
}

function opts_suppliers(bool $activeOnly = true): array
{
    return array_column(Database::fetchAll("SELECT id, CONCAT(code, ' — ', name) AS label FROM suppliers" . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY name'), 'label', 'id');
}

function opts_warehouses(bool $activeOnly = true): array
{
    return array_column(Database::fetchAll("SELECT id, CONCAT(code, ' — ', name) AS label FROM warehouses" . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY code'), 'label', 'id');
}

function opts_locations(): array
{
    return array_column(Database::fetchAll("SELECT l.id, CONCAT(w.code, ' · ', l.code, IFNULL(CONCAT(' — ', l.name), '')) AS label FROM locations l JOIN warehouses w ON w.id = l.warehouse_id WHERE l.is_active = 1 AND w.is_active = 1 ORDER BY w.code, l.code"), 'label', 'id');
}

const MOVEMENT_LABELS = [
    'OPENING' => ['Saldo awal', 'badge-info'], 'RECEIPT' => ['Penerimaan', 'badge-aman'], 'ISSUE' => ['Keluar produksi', 'badge-bahaya'],
    'TRANSFER_OUT' => ['Transfer keluar', 'badge-waspada'], 'TRANSFER_IN' => ['Transfer masuk', 'badge-aman'], 'RETURN_PRODUCTION' => ['Sisa produksi', 'badge-aman'],
    'REPACK_OUT' => ['Repacking keluar', 'badge-waspada'], 'REPACK_IN' => ['Repacking masuk', 'badge-aman'], 'ADJUSTMENT' => ['Penyesuaian', 'badge-gray'], 'REVERSAL' => ['Pembalikan', 'badge-gray'],
];

function movement_badge(string $type): string
{
    [$l, $c] = MOVEMENT_LABELS[$type] ?? [$type, 'badge-gray'];
    return '<span class="badge ' . e($c) . '">' . e($l) . '</span>';
}

/** Tautan ke dokumen sumber bila halamannya tersedia. */
function doc_link(?string $refType, $refId, ?string $no): string
{
    if ($no === null || $no === '') {
        return '<span class="muted">-</span>';
    }
    $pages = ['RECEIPT' => 'admin/inventory/penerimaan.php', 'ISSUE' => 'admin/inventory/pengeluaran.php', 'OPENING' => 'admin/inventory/saldo-awal.php',
              'TRANSFER' => 'admin/inventory/transfer.php', 'REPACKING' => 'admin/inventory/repacking.php', 'OPNAME' => 'admin/inventory/opname.php'];
    if (isset($pages[(string)$refType])) {
        return '<a href="' . e(url($pages[$refType] . '?id=' . (int)$refId)) . '">' . e($no) . '</a>';
    }
    return e($no);
}

/** Fragmen SQL: nomor dokumen dari ref_type/ref_id pada alias stock_movements $m. */
const DOC_NO_JOINS = "
    LEFT JOIN receipts _r ON m.ref_type = 'RECEIPT' AND _r.id = m.ref_id
    LEFT JOIN issues _i ON m.ref_type = 'ISSUE' AND _i.id = m.ref_id
    LEFT JOIN opening_balances _o ON m.ref_type = 'OPENING' AND _o.id = m.ref_id
    LEFT JOIN transfers _t ON m.ref_type = 'TRANSFER' AND _t.id = m.ref_id
    LEFT JOIN repackings _p ON m.ref_type = 'REPACKING' AND _p.id = m.ref_id
    LEFT JOIN stock_adjustments _a ON m.ref_type = 'ADJUSTMENT' AND _a.id = m.ref_id
    LEFT JOIN stock_opname_sessions _s ON m.ref_type = 'OPNAME' AND _s.id = m.ref_id";
const DOC_NO_EXPR = 'COALESCE(_r.receipt_no, _i.issue_no, _o.doc_no, _t.transfer_no, _p.repack_no, _a.adj_no, _s.session_no)';

/**
 * Cari wadah (pallet/nicktanner) dari hasil scan/ketik: QR persis, label, atau QR tanpa nol di depan
 * (mis. PAL-123 -> PAL-0000000123). Bila tidak cocok, coba QR/kode bahan agar pengguna tetap diarahkan.
 * Mengembalikan ['type' => unit|material|ambiguous|none, 'unit' => ?array, 'material_id' => ?int, 'n' => int].
 * Hanya membaca database; tidak pernah membuat QR/identitas baru.
 */
function resolve_scan_code(string $raw): array
{
    $c = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $raw) ?? '');
    $none = ['type' => 'none', 'unit' => null, 'material_id' => null, 'n' => 0];
    if ($c === '') {
        return $none;
    }
    $cands = [$c];
    $path = parse_url($c, PHP_URL_PATH);
    if (is_string($path) && $path !== '' && basename($path) !== $c) {
        $cands[] = basename($path);
    }
    if (preg_match('/^(PAL|NKT|WDH)-(\d{1,10})$/i', $c, $mm)) {
        $cands[] = strtoupper($mm[1]) . '-' . str_pad($mm[2], 10, '0', STR_PAD_LEFT);
    }
    $sel = "SELECT su.id, su.balance_id, su.material_id, su.label, su.qr_code, su.qty_initial, su.qty_remaining, su.status, su.batch_no,
            m.code AS mcode, m.name AS mname, un.code AS ucode, b.supplier_id, b.warehouse_id, b.location_id, b.quality_status,
            sp.name AS sname, w.code AS wcode, l.code AS lcode
            FROM stock_units su JOIN materials m ON m.id = su.material_id JOIN units un ON un.id = m.unit_id
            JOIN stock_balances b ON b.id = su.balance_id LEFT JOIN suppliers sp ON sp.id = b.supplier_id
            JOIN warehouses w ON w.id = b.warehouse_id LEFT JOIN locations l ON l.id = b.location_id";
    foreach (array_unique($cands) as $k) {
        $u = Database::fetchOne($sel . ' WHERE su.qr_code = ? LIMIT 1', [$k]);
        if ($u) {
            return ['type' => 'unit', 'unit' => $u, 'material_id' => (int)$u['material_id'], 'n' => 1];
        }
    }
    foreach (array_unique($cands) as $k) {
        $rows = Database::fetchAll($sel . ' WHERE su.label = ? LIMIT 3', [$k]);
        if (count($rows) === 1) {
            return ['type' => 'unit', 'unit' => $rows[0], 'material_id' => (int)$rows[0]['material_id'], 'n' => 1];
        }
        if (count($rows) > 1) {
            return ['type' => 'ambiguous', 'unit' => null, 'material_id' => null, 'n' => count($rows)];
        }
    }
    foreach (array_unique($cands) as $k) {
        $mid = Database::fetchValue('SELECT id FROM materials WHERE is_active = 1 AND (qr_code = ? OR code = ?) LIMIT 1', [$k, $k]);
        if ($mid) {
            return ['type' => 'material', 'unit' => null, 'material_id' => (int)$mid, 'n' => 1];
        }
    }
    return $none;
}

/** Kotak scan: GET ke halaman yang sama. Pemindai barcode (mode keyboard) cukup mengetik + Enter. */
function scan_box_html(array $hidden, string $value = '', string $hint = '', string $extra = ''): string
{
    $h = '<form method="get" class="scan-box" autocomplete="off"><span class="scan-icon" aria-hidden="true">▦</span>';
    foreach ($hidden as $k => $v) {
        $h .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    }
    $h .= $extra . '<input type="search" name="qr" value="' . e($value) . '" placeholder="Scan atau ketik kode QR / barcode pallet (mis. PAL-0000000012)" autofocus aria-label="Kode QR atau barcode wadah" maxlength="120">'
        . '<button class="btn btn-primary" type="submit">Cari Wadah</button></form>';
    return $h . ($hint !== '' ? '<p class="hint">' . e($hint) . '</p>' : '');
}

/** Ringkasan wadah hasil scan. */
function scan_unit_card_html(array $u): string
{
    $st = ['ACTIVE' => 'Aktif', 'EMPTY' => 'Kosong', 'VOID' => 'Tidak berlaku'][$u['status']] ?? $u['status'];
    return '<div class="scan-result"><div><span class="scan-tag">Wadah terpilih</span> <strong>' . e((string)$u['label']) . '</strong> <code>' . e((string)$u['qr_code']) . '</code></div>'
        . '<div class="scan-grid"><span>Bahan</span><b>' . e($u['mcode'] . ' — ' . $u['mname']) . '</b>'
        . '<span>Supplier</span><b>' . e($u['sname'] ?: 'Tidak diketahui') . '</b>'
        . '<span>Gudang / lokasi</span><b>' . e($u['wcode'] . ($u['lcode'] ? ' · ' . $u['lcode'] : '')) . '</b>'
        . '<span>Isi aktual</span><b>' . e(fmt_qty($u['qty_remaining'])) . ' ' . e($u['ucode']) . ' <small class="muted">(awal ' . e(fmt_qty($u['qty_initial'])) . ')</small></b>'
        . '<span>Mutu / status</span><b>' . e($u['quality_status']) . ' · ' . e($st) . '</b></div></div>';
}

/** Pesan umum bila hasil scan tidak bisa dipakai. Mengembalikan null bila unit valid dan aktif. */
function scan_problem(array $r, string $code): ?string
{
    if ($code === '') {
        return null;
    }
    if ($r['type'] === 'none') {
        return 'Kode "' . $code . '" tidak ditemukan sebagai QR wadah maupun kode bahan.';
    }
    if ($r['type'] === 'ambiguous') {
        return 'Kode "' . $code . '" cocok dengan lebih dari satu wadah. Scan QR unik pada label (awalan PAL-/NKT-).';
    }
    if ($r['type'] === 'unit' && ($r['unit']['status'] !== 'ACTIVE' || (float)$r['unit']['qty_remaining'] <= 0)) {
        return 'Wadah ' . $r['unit']['label'] . ' tidak aktif atau isinya sudah kosong (' . fmt_qty($r['unit']['qty_remaining']) . ').';
    }
    return null;
}
