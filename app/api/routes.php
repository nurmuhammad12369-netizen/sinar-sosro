<?php
declare(strict_types=1);

require_once __DIR__ . '/routes_extra.php';


const API_MAX_BODY = 1048576;

/** Path relatif terhadap awalan API, mis. "/materials/by-qr/MAT-X". Mendukung "/index.php/..." tanpa rewrite. */
function api_path(?string $requestUri = null, ?string $apiBase = null): string
{
    $uri  = (string)parse_url($requestUri ?? (string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $base = rtrim((string)parse_url($apiBase ?? (string)config('app.api_base_url'), PHP_URL_PATH), '/');
    if ($base !== '' && str_starts_with($uri, $base)) {
        $uri = substr($uri, strlen($base));
    }
    if (str_starts_with($uri, '/index.php')) {
        $uri = substr($uri, strlen('/index.php'));
    }
    return '/' . trim($uri, '/');
}

/** JSON body sebagai array asosiatif. 415/413/400 bila tidak sesuai. */
function api_body(): array
{
    $ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!str_starts_with($ct, 'application/json')) {
        throw new ApiException('Content-Type harus application/json.', 415);
    }
    $raw = file_get_contents('php://input', false, null, 0, API_MAX_BODY + 1);
    if ($raw === false || strlen($raw) > API_MAX_BODY) {
        throw new ApiException('Body terlalu besar.', 413);
    }
    $d = json_decode($raw, true, 16, JSON_BIGINT_AS_STRING);
    if (!is_array($d) || ($d !== [] && array_keys($d) === range(0, count($d) - 1))) {
        throw new ApiException('Body harus berupa objek JSON yang valid.', 400);
    }
    return $d;
}

/** Kuantitas dari JSON: string atau angka -> string desimal. Tidak pernah menjumlahkan float. */
function api_qty($v, string $label): string
{
    if (is_int($v)) {
        return (string)$v;
    }
    if (is_float($v)) {
        return sprintf('%.3F', $v);
    }
    if (is_string($v) && trim($v) !== '') {
        return trim($v);
    }
    throw new ApiException($label . ' wajib diisi (angka, titik sebagai desimal).', 422);
}

function api_str($v, int $max = 500): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    return is_string($v) || is_int($v) ? mb_substr(trim((string)$v), 0, $max) : null;
}

function api_int($v): ?int
{
    return (is_int($v) || (is_string($v) && preg_match('/^\d{1,12}$/', $v))) ? (int)$v : null;
}

function api_iso(?string $dt): ?string
{
    return $dt === null ? null : date('c', (int)strtotime($dt));
}

function api_request_id(array $b): string
{
    $rid = $b['request_id'] ?? ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
    if (!is_string($rid) || $rid === '') {
        throw new ApiException('request_id wajib diisi (UUID unik per aksi petugas; kirim ulang ID yang sama saat mengulang).', 422);
    }
    return $rid;
}

function api_page(): array
{
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per  = min(100, max(1, (int)($_GET['per_page'] ?? 25)));
    return [$page, $per, ($page - 1) * $per];
}

function api_tx(array $ctx, string $endpoint, array $in, callable $service, string $okMessage): void
{
    $uid = (int)$ctx['auth']['user']['id'];
    $res = Idempotency::run((string)$in['request_id'], $endpoint, $in, 'API', $uid, fn() => $service(['api_user_id' => $uid]));
    ApiResponse::ok($res['replay'] ? 'Permintaan ini sudah diproses sebelumnya; tidak ada perubahan baru.' : $okMessage, $res['body'], $res['status']);
}

function api_material_by_qr(string $code): array
{
    if (!preg_match('/^[A-Za-z0-9._-]{1,60}$/', $code)) {
        throw new ApiException('Format QR tidak valid.', 422);
    }
    if (stripos($code, 'ALT-') === 0) {
        throw new ApiException('QR ini milik alat suhu, bukan bahan.', 422);
    }
    if (preg_match('/^(PAL|NKT|WDH)-/i', $code)) {
        throw new ApiException('QR ini milik unit wadah. Gunakan endpoint /stock-units/by-qr/{code}.', 422);
    }
    $m = StockPresenter::findMaterial('m.qr_code = ?', [$code]);
    if (!$m) {
        throw new ApiException('QR bahan tidak dikenali.', 404);
    }
    return $m;
}

// ----------------------------------------------------------------------------- handlers
function api_h_stock_unit_by_qr(array $ctx): void
{
    $code = rawurldecode((string)($ctx['params']['code'] ?? ''));
    if (!preg_match('/^(PAL|NKT|WDH)-[A-Za-z0-9_-]{1,70}$/', $code)) {
        throw new ApiException('Format QR wadah tidak valid.', 422);
    }
    $u = Database::fetchOne("SELECT su.id, su.label, su.qr_code, su.qty_initial, su.qty_remaining, su.status,
            su.source_type, su.source_id, su.production_line, su.production_shift, su.formation_code, su.batch_no,
            su.production_date, su.coding_start, su.coding_end,
            m.code AS material_code, m.name AS material_name, un.code AS unit_code,
            ct.code AS container_type, ct.name AS container_name, s.id AS supplier_id, s.code AS supplier_code,
            s.name AS supplier_name, w.code AS warehouse_code, w.name AS warehouse_name,
            l.code AS location_code, r.receipt_no, r.do_no, r.sj_no, r.received_at
        FROM stock_units su JOIN materials m ON m.id = su.material_id JOIN units un ON un.id = m.unit_id
        JOIN container_types ct ON ct.id = su.container_type_id JOIN stock_balances b ON b.id = su.balance_id
        LEFT JOIN suppliers s ON s.id = b.supplier_id JOIN warehouses w ON w.id = b.warehouse_id
        LEFT JOIN locations l ON l.id = b.location_id
        LEFT JOIN receipts r ON su.source_type = 'RECEIPT' AND r.id = su.source_id
        WHERE su.qr_code = ? LIMIT 1", [$code]);
    if (!$u) { throw new ApiException('QR wadah tidak ditemukan.', 404); }
    ApiResponse::ok('OK', ['stock_unit' => [
        'id' => (int)$u['id'], 'label' => $u['label'], 'qr_code' => $u['qr_code'],
        'material' => ['code' => $u['material_code'], 'name' => $u['material_name'], 'unit' => $u['unit_code']],
        'supplier' => $u['supplier_id'] === null ? null : ['id' => (int)$u['supplier_id'], 'code' => $u['supplier_code'], 'name' => $u['supplier_name']],
        'warehouse' => ['code' => $u['warehouse_code'], 'name' => $u['warehouse_name']],
        'location' => $u['location_code'], 'container_type' => $u['container_type'],
        'qty_initial' => $u['qty_initial'], 'qty_remaining' => $u['qty_remaining'], 'status' => $u['status'],
        'source_type' => $u['source_type'], 'source_id' => (int)$u['source_id'],
        'receipt' => $u['receipt_no'] === null ? null : ['receipt_no' => $u['receipt_no'], 'do_no' => $u['do_no'], 'sj_no' => $u['sj_no'], 'received_at' => $u['received_at']],
        'production' => ['line' => $u['production_line'], 'shift' => $u['production_shift'], 'formation' => $u['formation_code'], 'batch' => $u['batch_no'], 'date' => $u['production_date'], 'coding_start' => $u['coding_start'], 'coding_end' => $u['coding_end']]
    ]]);
}

function api_h_login(array $ctx): void
{
    $b = api_body();
    $u = $b['username'] ?? null;
    $p = $b['password'] ?? null;
    if (!is_string($u) || !is_string($p) || $u === '' || $p === '' || strlen($p) > 1024) {
        throw new ApiException('username dan password wajib diisi.', 422);
    }
    ApiResponse::ok('Login berhasil.', ApiAuth::login($u, $p, api_str($b['device'] ?? null, 100)));
}

function api_h_logout(array $ctx): void
{
    ApiAuth::revoke((int)$ctx['auth']['token_id'], (int)$ctx['auth']['user']['id']);
    ApiResponse::ok('Logout berhasil. Token dicabut.');
}

function api_h_me(array $ctx): void
{
    $now = new DateTimeImmutable('now');
    $sh = ShiftService::resolve($now);
    ApiResponse::ok('OK', ['user' => $ctx['auth']['user'], 'token_expires_at' => $ctx['auth']['expires_at'], 'server_time' => $now->format('c'), 'timezone' => date_default_timezone_get(),
        'current_shift' => $sh ? ['id' => (int)$sh['id'], 'shift_no' => (int)$sh['shift_no'], 'name' => $sh['name'], 'start' => substr($sh['start_time'], 0, 5), 'end' => substr($sh['end_time'], 0, 5)] : null]);
}

function api_h_lookups(array $ctx): void
{
    $rows = fn(string $sql) => Database::fetchAll($sql);
    $int = fn(array $r, array $keys) => array_map(function ($x) use ($keys) { foreach ($keys as $k) { $x[$k] = (int)$x[$k]; } return $x; }, $r);
    $shifts = array_map(static function (array $s): array {
        $start = substr((string)$s['start_time'], 0, 5);
        $end = substr((string)$s['end_time'], 0, 5);
        return [
            'id'         => (int)$s['id'],
            'shift_no'   => (int)$s['shift_no'],
            'name'       => (string)$s['name'],
            'start_time' => $start,
            'end_time'   => $end,
            'start'      => $start,
            'end'        => $end,
        ];
    }, ShiftService::activeOn(date('Y-m-d')));
    ApiResponse::ok('OK', [
        'warehouses'      => $int($rows('SELECT id, code, name FROM warehouses WHERE is_active = 1 ORDER BY code'), ['id']),
        'locations'       => $int($rows('SELECT id, warehouse_id, code, name FROM locations WHERE is_active = 1 ORDER BY warehouse_id, code'), ['id', 'warehouse_id']),
        'suppliers'       => $int($rows('SELECT id, code, name FROM suppliers WHERE is_active = 1 ORDER BY name'), ['id']),
        'units'           => $int($rows('SELECT id, code, name, decimals FROM units WHERE is_active = 1 ORDER BY code'), ['id', 'decimals']),
        'container_types' => $int($rows('SELECT id, code, name FROM container_types ORDER BY id'), ['id']),
        'shifts'          => $shifts,
    ]);
}

function api_h_materials(array $ctx): void
{
    [$page, $per, $off] = api_page();
    $w = ['1=1'];
    $p = [];
    if (($_GET['include_inactive'] ?? '') !== '1') {
        $w[] = 'm.is_active = 1';
    }
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
        $w[] = '(m.code LIKE ? OR m.name LIKE ? OR m.qr_code LIKE ?)';
        array_push($p, $like, $like, $like);
    }
    $cat = (string)($_GET['category'] ?? '');
    if (in_array($cat, ['BAHAN_BAKU', 'BAHAN_PENDUKUNG'], true)) {
        $w[] = 'c.code = ?';
        $p[] = $cat;
    }
    $ws = implode(' AND ', $w);
    $total = (int)Database::fetchValue("SELECT COUNT(*) FROM materials m JOIN material_categories c ON c.id = m.category_id WHERE $ws", $p);
    $rows = Database::fetchAll("SELECT m.*, c.code AS category_code, c.name AS category_name, u.code AS unit_code, u.name AS unit_name, u.decimals AS unit_decimals, ct.code AS container_code
        FROM materials m JOIN material_categories c ON c.id = m.category_id JOIN units u ON u.id = m.unit_id LEFT JOIN container_types ct ON ct.id = m.container_type_id
        WHERE $ws ORDER BY m.code LIMIT " . (int)$per . ' OFFSET ' . (int)$off, $p);
    ApiResponse::ok('OK', ['items' => array_map([StockPresenter::class, 'material'], $rows), 'page' => $page, 'per_page' => $per, 'total' => $total]);
}

function api_h_material_by_qr(array $ctx): void
{
    $m = api_material_by_qr(rawurldecode((string)$ctx['params']['code']));
    ApiResponse::ok('OK', ['material' => StockPresenter::material($m), 'stock' => StockPresenter::stock((int)$m['id'])]);
}

function api_h_material_stock(array $ctx): void
{
    $m = StockPresenter::findMaterial('m.id = ?', [(int)$ctx['params']['id']]);
    if (!$m) {
        throw new ApiException('Bahan tidak ditemukan.', 404);
    }
    ApiResponse::ok('OK', ['material' => StockPresenter::material($m), 'stock' => StockPresenter::stock((int)$m['id'])]);
}

/** body: {request_id, material_id | qr_code, items:[{balance_id, qty, unit_id?}], production_ref?, notes?} */
function api_h_issue_create(array $ctx): void
{
    $b = api_body();
    $rid = api_request_id($b);
    $mid = api_int($b['material_id'] ?? null);
    $raw = $b['items'] ?? ($b['allocations'] ?? null);
    if (!is_array($raw) || !$raw) {
        throw new ApiException('items wajib diisi (qr_code + qty, atau format lama balance_id + qty).', 422);
    }

    // QR wadah diselesaikan di server. balance_id/material_id dari klien tidak dipercaya
    // bila qr_code tersedia; ini juga menjaga kompatibilitas payload lama.
    $items = [];
    foreach ($raw as $i => $it) {
        if (!is_array($it)) {
            throw new ApiException('items[' . $i . '] harus berupa objek.', 422);
        }
        $qty = api_qty($it['qty'] ?? null, 'items[' . $i . '].qty');
        if (isset($it['qr_code']) && is_string($it['qr_code']) && trim($it['qr_code']) !== '') {
            $qr = trim($it['qr_code']);
            if (!preg_match('/^(PAL|NKT|WDH)-[A-Za-z0-9_-]{1,70}$/i', $qr)) {
                throw new ApiException('items[' . $i . '].qr_code bukan QR unit wadah yang valid.', 422);
            }
            $unit = Database::fetchOne("SELECT su.id, su.material_id, su.balance_id, su.status, su.qty_remaining, b.quality_status
                FROM stock_units su JOIN stock_balances b ON b.id = su.balance_id WHERE su.qr_code = ? LIMIT 1", [$qr]);
            if (!$unit) {
                throw new ApiException('QR wadah pada items[' . $i . '] tidak ditemukan.', 404);
            }
            if ($unit['status'] !== 'ACTIVE' || Qty::milli($unit['qty_remaining']) <= 0) {
                throw new ApiException('Wadah pada items[' . $i . '] kosong atau tidak aktif.', 422);
            }
            if ($unit['quality_status'] !== 'LAYAK') {
                throw new ApiException('Wadah pada items[' . $i . '] tidak berstatus layak untuk produksi.', 422);
            }
            $unitMaterial = (int)$unit['material_id'];
            if ($mid !== null && $mid !== $unitMaterial) {
                throw new ApiException('QR wadah tidak cocok dengan material_id yang dikirim.', 422);
            }
            if ($mid === null) { $mid = $unitMaterial; }
            if ($mid !== $unitMaterial) {
                throw new ApiException('Semua QR wadah dalam satu pengeluaran harus berasal dari bahan yang sama.', 422);
            }
            $clientBalance = api_int($it['balance_id'] ?? null);
            $clientUnit = api_int($it['unit_id'] ?? null);
            if (($clientBalance !== null && $clientBalance !== (int)$unit['balance_id']) || ($clientUnit !== null && $clientUnit !== (int)$unit['id'])) {
                throw new ApiException('Identitas unit/saldo tidak cocok dengan QR wadah.', 422);
            }
            $items[] = ['balance_id' => (int)$unit['balance_id'], 'qty' => $qty, 'unit_id' => (int)$unit['id']];
        } else {
            // Format lama dipertahankan untuk aplikasi Flutter yang belum mengirim QR unit.
            $items[] = ['balance_id' => api_int($it['balance_id'] ?? null) ?? 0, 'qty' => $qty, 'unit_id' => api_int($it['unit_id'] ?? null)];
        }
    }
    if ($mid === null && isset($b['qr_code']) && is_string($b['qr_code'])) {
        // Legacy top-level qr_code hanya menerima QR bahan; QR unit harus dikirim per item.
        $mid = (int)api_material_by_qr($b['qr_code'])['id'];
    }
    if ($mid === null) {
        throw new ApiException('material_id atau QR unit wadah pada items wajib diisi.', 422);
    }
    $in = ['request_id' => $rid, 'material_id' => $mid, 'items' => $items, 'production_ref' => api_str($b['production_ref'] ?? null, 100), 'notes' => api_str($b['notes'] ?? null)];
    if (isset($b['effective_date']) && is_string($b['effective_date']) && trim($b['effective_date']) !== '') {
        $in['effective_date'] = trim($b['effective_date']);
    }
    if (isset($b['shift_id']) && api_int($b['shift_id']) !== null && api_int($b['shift_id']) > 0) {
        $in['shift_id'] = (string)api_int($b['shift_id']);
    }
    api_tx($ctx, 'api.issue', $in, fn($actor) => StockService::postIssue($in, $actor), 'Pengeluaran berhasil dicatat.');
}

function api_h_issue_list(array $ctx): void
{
    [$page, $per, $off] = api_page();
    $w = ['i.api_user_id = ?'];
    $p = [(int)$ctx['auth']['user']['id']];
    if (($mid = api_int($_GET['material_id'] ?? null)) !== null) { $w[] = 'i.material_id = ?'; $p[] = $mid; }
    if (($f = valid_date((string)($_GET['from'] ?? ''))) !== '') { $w[] = 'i.effective_date >= ?'; $p[] = $f; }
    if (($t = valid_date((string)($_GET['to'] ?? ''))) !== '') { $w[] = 'i.effective_date <= ?'; $p[] = $t; }
    $ws = implode(' AND ', $w);
    $total = (int)Database::fetchValue("SELECT COUNT(*) FROM issues i WHERE $ws", $p);
    $rows = Database::fetchAll("SELECT i.id, i.issue_no, i.occurred_at, i.qty_total, i.status, i.production_ref, m.code AS mcode, m.name AS mname, u.code AS ucode, s.shift_no
        FROM issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id LEFT JOIN shifts s ON s.id = i.shift_id WHERE $ws ORDER BY i.id DESC LIMIT " . (int)$per . ' OFFSET ' . (int)$off, $p);
    $items = array_map(fn($r) => ['id' => (int)$r['id'], 'issue_no' => $r['issue_no'], 'occurred_at' => api_iso($r['occurred_at']), 'status' => $r['status'], 'shift' => $r['shift_no'] !== null ? (int)$r['shift_no'] : null,
        'material' => ['code' => $r['mcode'], 'name' => $r['mname']], 'qty_total' => Qty::dec(Qty::milli($r['qty_total'])), 'unit' => $r['ucode'], 'production_ref' => $r['production_ref']], $rows);
    ApiResponse::ok('OK', ['items' => $items, 'page' => $page, 'per_page' => $per, 'total' => $total]);
}

function api_h_issue_show(array $ctx): void
{
    $id = (int)$ctx['params']['id'];
    $i = Database::fetchOne("SELECT i.*, m.code AS mcode, m.name AS mname, u.code AS ucode, s.shift_no FROM issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id
        LEFT JOIN shifts s ON s.id = i.shift_id WHERE i.id = ? AND i.api_user_id = ?", [$id, (int)$ctx['auth']['user']['id']]);
    if (!$i) {
        throw new ApiException('Pengeluaran tidak ditemukan.', 404);   // transaksi petugas lain tidak terlihat
    }
    $items = Database::fetchAll('SELECT it.balance_id, it.qty, su.label FROM issue_items it LEFT JOIN stock_units su ON su.id = it.stock_unit_id WHERE it.issue_id = ? ORDER BY it.id', [$id]);
    ApiResponse::ok('OK', ['id' => (int)$i['id'], 'issue_no' => $i['issue_no'], 'occurred_at' => api_iso($i['occurred_at']), 'status' => $i['status'], 'shift' => $i['shift_no'] !== null ? (int)$i['shift_no'] : null,
        'material' => ['code' => $i['mcode'], 'name' => $i['mname']], 'qty_total' => Qty::dec(Qty::milli($i['qty_total'])), 'unit' => $i['ucode'], 'production_ref' => $i['production_ref'], 'notes' => $i['notes'],
        'items' => array_map(fn($x) => ['balance_id' => (int)$x['balance_id'], 'qty' => Qty::dec(Qty::milli($x['qty'])), 'container' => $x['label']], $items)]);
}

/** type INTERNAL: items [{balance_id, qty, unit_id?}]. type RETURN_PRODUCTION (sisa produksi): source_issue_id + items [{unit_id (wadah/QR yang dikeluarkan), qty}] - kembali ke QR yang sama, tidak membuat QR baru */
function api_h_transfer_create(array $ctx): void
{
    $b = api_body();
    $rid = api_request_id($b);
    $type = (string)($b['type'] ?? 'INTERNAL');
    if (!in_array($type, ['INTERNAL', 'RETURN_PRODUCTION'], true)) {
        throw new ApiException('type harus INTERNAL atau RETURN_PRODUCTION.', 422);
    }
    $raw = $b['items'] ?? null;
    if (!is_array($raw) || !$raw) {
        throw new ApiException('items wajib diisi.', 422);
    }
    $items = [];
    foreach ($raw as $i => $it) {
        if (!is_array($it)) {
            throw new ApiException('items[' . $i . '] harus berupa objek.', 422);
        }
        $row = ['qty' => api_qty($it['qty'] ?? null, 'items[' . $i . '].qty')];
        if ($type === 'INTERNAL') {
            $row += ['balance_id' => api_int($it['balance_id'] ?? null) ?? 0, 'unit_id' => api_int($it['unit_id'] ?? null)];
        } else {
            $row += ['unit_id' => api_int($it['unit_id'] ?? null), 'supplier_id' => api_int($it['supplier_id'] ?? null)];
        }
        $items[] = $row;
    }
    $in = ['request_id' => $rid, 'type' => $type, 'material_id' => api_int($b['material_id'] ?? null) ?? 0, 'to_warehouse_id' => api_int($b['to_warehouse_id'] ?? null) ?? 0,
           'to_location_id' => api_int($b['to_location_id'] ?? null), 'source_issue_id' => api_int($b['source_issue_id'] ?? null), 'production_ref' => api_str($b['production_ref'] ?? null, 100),
           'notes' => api_str($b['notes'] ?? null), 'items' => $items];
    api_tx($ctx, 'api.transfer', $in, fn($actor) => StockService::postTransfer($in, $actor), 'Transfer berhasil dicatat.');
}

/** body: {request_id, unit_id | qr_code (QR pallet/wadah yang di-repacking; wajib bila saldo berisi wadah ber-QR), balance_id?, qty_before, qty_good, qty_remaining_bad?, loss_reason?, notes?}
 *  Mutu tujuan = kebalikan mutu saldo sumber. Hanya wadah yang di-scan yang berkurang; tidak ada QR baru. */
function api_h_repacking_create(array $ctx): void
{
    $b = api_body();
    $rid = api_request_id($b);
    $unitId = api_int($b['unit_id'] ?? null);
    if ($unitId === null && isset($b['qr_code']) && is_string($b['qr_code']) && $b['qr_code'] !== '') {
        $unitId = (int)Database::fetchValue('SELECT id FROM stock_units WHERE qr_code = ? OR label = ?', [$b['qr_code'], $b['qr_code']]);
        if ($unitId === 0) { throw new ApiException('QR wadah tidak dikenali.', 404); }
    }
    $balId = api_int($b['balance_id'] ?? null) ?? 0;
    if ($unitId) { $balId = (int)Database::fetchValue('SELECT balance_id FROM stock_units WHERE id = ?', [$unitId]); }
    $bal = Database::fetchOne('SELECT * FROM stock_balances WHERE id = ?', [$balId]);
    if (!$bal) {
        throw new ApiException('balance_id tidak ditemukan.', 422);
    }
    $in = ['request_id' => $rid, 'unit_id' => $unitId ?: null, 'material_id' => (int)$bal['material_id'], 'supplier_id' => $bal['supplier_id'], 'warehouse_id' => (int)$bal['warehouse_id'], 'location_id' => $bal['location_id'],
           'source_quality' => $bal['quality_status'], 'target_quality' => $bal['quality_status'] === 'RUSAK' ? 'LAYAK' : 'RUSAK',
           'qty_before' => api_qty($b['qty_before'] ?? null, 'qty_before'), 'qty_good' => api_qty($b['qty_good'] ?? 0, 'qty_good'),
           'qty_remaining_bad' => api_qty($b['qty_remaining_bad'] ?? 0, 'qty_remaining_bad'), 'loss_reason' => api_str($b['loss_reason'] ?? null, 255), 'notes' => api_str($b['notes'] ?? null)];
    api_tx($ctx, 'api.repacking', $in, fn($actor) => StockService::postRepacking($in, $actor), 'Repacking berhasil dicatat.');
}

/** body: {request_id, material_id|qr_code, supplier_id, qty, warehouse_id, location_id?, received_at?, container_capacity?, container_manual?, vehicle_no?, do_no?, sj_no?, po_no?, notes?} */
function api_h_receipt_create(array $ctx): void
{
    $b = api_body();
    $rid = api_request_id($b);
    $mid = api_int($b['material_id'] ?? null);
    if ($mid === null && isset($b['qr_code']) && is_string($b['qr_code'])) {
        $mid = (int)api_material_by_qr($b['qr_code'])['id'];
    }
    $at = isset($b['received_at']) && is_string($b['received_at']) ? str_replace('T', ' ', substr($b['received_at'], 0, 19)) : date('Y-m-d H:i:s');
    $in = ['request_id' => $rid, 'material_id' => $mid ?? 0, 'supplier_id' => api_int($b['supplier_id'] ?? null) ?? 0, 'qty' => api_qty($b['qty'] ?? null, 'qty'),
           'warehouse_id' => api_int($b['warehouse_id'] ?? null) ?? 0, 'location_id' => api_int($b['location_id'] ?? null), 'received_at' => $at,
           'container_capacity' => isset($b['container_capacity']) ? api_qty($b['container_capacity'], 'container_capacity') : null, 'container_manual' => api_str($b['container_manual'] ?? null, 5000),
           'vehicle_no' => api_str($b['vehicle_no'] ?? null, 20), 'do_no' => api_str($b['do_no'] ?? null, 50), 'sj_no' => api_str($b['sj_no'] ?? null, 50), 'po_no' => api_str($b['po_no'] ?? null, 50),
           'notes' => api_str($b['notes'] ?? null)];
    api_tx($ctx, 'api.receipt', $in, fn($actor) => StockService::postReceipt($in, $actor), 'Penerimaan berhasil dicatat.');
}

// ----------------------------------------------------------------------------- stock opname (dihitung dari aplikasi; disetujui admin di website)
function api_opname_session(int $id): array
{
    $s = Database::fetchOne('SELECT s.id, s.session_no, s.status, s.warehouse_id, w.code AS warehouse_code, w.name AS warehouse_name, s.counted_by, s.counted_at, s.notes, s.created_at FROM stock_opname_sessions s JOIN warehouses w ON w.id = s.warehouse_id WHERE s.id = ?', [$id]);
    if (!$s) { throw new ApiException('Sesi opname tidak ditemukan.', 404); }
    return $s;
}

function api_opname_parse_cancel(?string $notes): array
{
    $raw = trim((string)($notes ?? ''));
    $reason = '';
    if (preg_match('/\[Dibatalkan:\s*(.*?)\]\s*$/us', $raw, $m)) {
        $reason = trim($m[1]);
        $raw = trim(preg_replace('/\[Dibatalkan:\s*(.*?)\]\s*$/us', '', $raw) ?? '');
    }
    return [$raw, $reason];
}

function api_h_opname_list(array $ctx): void
{
    $w = ['1=1']; $p = [];
    $scope = (string)($_GET['scope'] ?? '');
    $st = (string)($_GET['status'] ?? '');
    if (in_array($st, ['DRAFT', 'COUNTING', 'PENDING_APPROVAL', 'APPROVED', 'CANCELLED'], true)) {
        $w[] = 's.status = ?'; $p[] = $st;
    } elseif ($scope === 'active') {
        $w[] = "s.status IN ('DRAFT', 'COUNTING')";
    } elseif ($scope === 'history') {
        $w[] = "s.status IN ('PENDING_APPROVAL', 'APPROVED', 'CANCELLED')";
    }
    [$page, $per, $off] = api_page();
    $ws = implode(' AND ', $w);
    $total = (int)Database::fetchValue("SELECT COUNT(*) FROM stock_opname_sessions s WHERE $ws", $p);
    $rows = Database::fetchAll(
        "SELECT s.id, s.session_no, s.status, w.code AS warehouse_code, w.name AS warehouse_name,
                s.counted_by, s.notes, s.created_at, s.approved_at,
                (SELECT COUNT(*) FROM stock_opname_items i WHERE i.session_id = s.id) AS total,
                (SELECT COUNT(*) FROM stock_opname_items i WHERE i.session_id = s.id AND i.physical_qty IS NOT NULL) AS counted,
                (SELECT COUNT(*) FROM stock_opname_items i WHERE i.session_id = s.id AND i.physical_qty IS NOT NULL AND i.physical_qty <> i.system_qty) AS diffs,
                (SELECT GROUP_CONCAT(DISTINCT m.name ORDER BY m.name SEPARATOR ', ')
                 FROM stock_opname_items i JOIN stock_balances b ON b.id = i.balance_id JOIN materials m ON m.id = b.material_id
                 WHERE i.session_id = s.id) AS materials
         FROM stock_opname_sessions s JOIN warehouses w ON w.id = s.warehouse_id
         WHERE $ws ORDER BY s.id DESC LIMIT " . (int)$per . ' OFFSET ' . (int)$off,
        $p
    );
    $items = array_map(static function (array $r): array {
        [$cleanNotes, $cancelReason] = api_opname_parse_cancel($r['notes']);
        $status = (string)$r['status'];
        $info = match ($status) {
            'APPROVED' => 'Opname disetujui admin. Saldo sistem sudah disesuaikan bila ada selisih.',
            'CANCELLED' => $cancelReason !== ''
                ? 'Sesi dibatalkan admin: ' . $cancelReason
                : 'Sesi dibatalkan admin. Tidak ada saldo yang berubah.',
            'PENDING_APPROVAL' => 'Hitungan sudah diajukan dan sedang menunggu persetujuan admin di website.',
            default => 'Sesi sedang dalam proses penghitungan fisik.',
        };
        return [
            'id'             => (int)$r['id'],
            'session_no'     => $r['session_no'],
            'status'         => $status,
            'warehouse_code' => $r['warehouse_code'],
            'warehouse'      => $r['warehouse_name'],
            'materials'      => $r['materials'] ?: '',
            'items'          => (int)$r['total'],
            'total'          => (int)$r['total'],
            'counted'        => (int)$r['counted'],
            'diffs'          => (int)$r['diffs'],
            'counted_by'     => $r['counted_by'],
            'notes'          => $cleanNotes,
            'cancel_reason'  => $cancelReason,
            'info'           => $info,
            'created_at'     => api_iso((string)$r['created_at']),
            'approved_at'    => $r['approved_at'] ? api_iso((string)$r['approved_at']) : null,
        ];
    }, $rows);
    ApiResponse::ok('OK', ['items' => $items, 'page' => $page, 'per_page' => $per, 'total' => $total]);
}

/** body: {request_id, warehouse_id, material_ids?, notes?} -> membuat sesi COUNTING berisi snapshot saldo gudang. */
function api_h_opname_create(array $ctx): void
{
    $b = api_body();
    $rid = api_request_id($b);
    $rawMids = is_array($b['material_ids'] ?? null) ? $b['material_ids'] : [];
    $mids = array_values(array_unique(array_filter(array_map('intval', $rawMids), fn($v) => $v > 0)));
    $in = [
        'request_id'   => $rid,
        'warehouse_id' => api_int($b['warehouse_id'] ?? null) ?? 0,
        'material_ids' => $mids,
        'notes'        => api_str($b['notes'] ?? null, 500),
    ];
    api_tx($ctx, 'api.opname.create', $in, fn($actor) => StockOpnameService::create((int)$in['warehouse_id'], (string)($in['notes'] ?? ''), $actor, $mids), 'Sesi opname dibuat.');
}

function api_h_opname_show(array $ctx): void
{
    $s = api_opname_session((int)$ctx['params']['id']);
    [$cleanNotes, $cancelReason] = api_opname_parse_cancel($s['notes']);
    $items = Database::fetchAll(
        "SELECT i.id, i.id AS item_id, i.balance_id, m.id AS material_id, m.code AS material_code, m.name AS material_name,
                COALESCE(sp.name, '-') AS supplier, COALESCE(l.code, '-') AS location,
                b.quality_status, u.code AS unit, u.decimals, i.physical_qty, i.diff_qty, i.reason
         FROM stock_opname_items i JOIN stock_balances b ON b.id = i.balance_id JOIN materials m ON m.id = b.material_id JOIN units u ON u.id = m.unit_id
         LEFT JOIN suppliers sp ON sp.id = b.supplier_id LEFT JOIN locations l ON l.id = b.location_id
         WHERE i.session_id = ? ORDER BY m.name, sp.name, l.code, b.quality_status",
        [$s['id']]
    );
    // Hitungan buta: saldo sistem tidak dikirim; selisih hanya diberitahukan setelah baris diisi.
    ApiResponse::ok('OK', [
        'session' => [
            'id'             => (int)$s['id'],
            'session_no'     => $s['session_no'],
            'status'         => $s['status'],
            'warehouse_id'   => (int)$s['warehouse_id'],
            'warehouse_code' => $s['warehouse_code'],
            'warehouse'      => $s['warehouse_name'],
            'counted_by'     => $s['counted_by'],
            'notes'          => $cleanNotes,
            'cancel_reason'  => $cancelReason,
        ],
        'items' => array_map(static fn(array $r): array => [
            'id'             => (int)$r['id'],
            'item_id'        => (int)$r['item_id'],
            'balance_id'     => (int)$r['balance_id'],
            'material_id'    => (int)$r['material_id'],
            'material_code'  => $r['material_code'],
            'material_name'  => $r['material_name'],
            'supplier'       => $r['supplier'],
            'location'       => $r['location'],
            'quality_status' => $r['quality_status'],
            'unit'           => $r['unit'],
            'decimals'       => (int)$r['decimals'],
            'physical_qty'   => $r['physical_qty'] === null ? null : (float)$r['physical_qty'],
            'has_diff'       => $r['physical_qty'] !== null && abs((float)$r['diff_qty']) > 0.0004,
            'reason'         => $r['reason'],
        ], $items),
    ]);
}

/** body: {items:[{id, physical, reason?}], submit?:bool} ATAU {counts:[{item_id, physical_qty, reason?}], counted_by?}. */
function api_h_opname_counts(array $ctx): void
{
    $s = api_opname_session((int)$ctx['params']['id']);
    $b = api_body();
    $rows = [];
    if (is_array($b['items'] ?? null)) {
        foreach ($b['items'] as $it) {
            $id = is_array($it) ? api_int($it['id'] ?? $it['item_id'] ?? null) : null;
            if ($id === null) { throw new ApiException('Setiap item wajib punya id.', 422); }
            $phys = $it['physical'] ?? $it['physical_qty'] ?? '';
            $rows[$id] = ['physical' => is_scalar($phys) ? str_replace(',', '.', (string)$phys) : '', 'reason' => (string)($it['reason'] ?? '')];
        }
    } else {
        foreach ((array)($b['counts'] ?? []) as $c) {
            if (!is_array($c) || api_int($c['item_id'] ?? null) === null) { throw new ApiException('Setiap baris counts wajib punya item_id.', 422); }
            $rows[api_int($c['item_id'])] = ['physical' => isset($c['physical_qty']) ? str_replace(',', '.', (string)$c['physical_qty']) : '', 'reason' => (string)($c['reason'] ?? '')];
        }
    }
    if (!$rows) { throw new ApiException('Hitungan tidak boleh kosong.', 422); }
    $actor = ['api_user_id' => (int)$ctx['auth']['user']['id']];
    StockOpnameService::saveCounts((int)$s['id'], $rows, api_str($b['counted_by'] ?? null, 120) ?? (string)($ctx['auth']['user']['full_name'] ?? ''), $actor);
    $submitted = false;
    if (!empty($b['submit'])) {
        StockOpnameService::submit((int)$s['id'], $actor);
        $submitted = true;
    }
    ApiResponse::ok($submitted ? 'Hitungan diajukan untuk persetujuan admin.' : 'Hitungan disimpan.', ['session_id' => (int)$s['id'], 'saved' => count($rows), 'submitted' => $submitted]);
}

/** Ajukan sesi ke admin website untuk disetujui (menerapkan penyesuaian stok). Semua baris harus terhitung. */
function api_h_opname_submit(array $ctx): void
{
    $s = api_opname_session((int)$ctx['params']['id']);
    StockOpnameService::submit((int)$s['id'], ['api_user_id' => (int)$ctx['auth']['user']['id']]);
    ApiResponse::ok('Sesi opname diajukan. Menunggu persetujuan admin di website.', ['session_id' => (int)$s['id'], 'status' => 'PENDING_APPROVAL']);
}


// ----------------------------------------------------------------------------- monitoring suhu
function api_slot_json(array $r, string $date): array
{
    $t = new DateTimeImmutable($date . ' ' . $r['schedule_time']);
    $opens = ((int)$r['early_enabled'] === 1) ? $t->modify('-' . (int)$r['early_minutes'] . ' minutes') : $t;
    return ['schedule_id' => (int)$r['schedule_id'], 'name' => $r['sname'], 'time' => substr($r['schedule_time'], 0, 5), 'status' => $r['status'],
            'window_opens' => $opens->format('c'), 'late_after' => $t->modify('+' . (int)$r['grace_minutes'] . ' minutes')->format('c'),
            'window_closes' => $t->modify('+' . (int)$r['missed_after_minutes'] . ' minutes')->format('c'),
            'was_late' => $r['late_flagged_at'] !== null, 'reading_id' => $r['reading_id'] !== null ? (int)$r['reading_id'] : null, 'device_code' => $r['dcode']];
}

function api_h_temp_device_by_qr(array $ctx): void
{
    $code = rawurldecode((string)$ctx['params']['code']);
    if (!preg_match('/^[A-Za-z0-9._-]{1,60}$/', $code)) {
        throw new ApiException('Format QR tidak valid.', 422);
    }
    if (stripos($code, 'MAT-') === 0) {
        throw new ApiException('QR ini milik bahan, bukan alat suhu.', 422);
    }
    $d = TempService::deviceByQr($code);
    if (!$d) {
        throw new ApiException('QR alat suhu tidak dikenali.', 404);
    }
    $today = date('Y-m-d');
    $last = Database::fetchValue('SELECT id FROM temp_readings WHERE device_id = ? ORDER BY measured_at DESC, id DESC LIMIT 1', [$d['id']]);
    ApiResponse::ok('OK', ['device' => ['id' => (int)$d['id'], 'code' => $d['code'], 'name' => $d['name'], 'qr_code' => $d['qr_code'], 'is_active' => (int)$d['is_active'] === 1,
            'warehouse' => ['code' => $d['wcode'], 'name' => $d['wname']], 'location' => $d['lcode']],
        'standard' => ['name' => $d['standard_name'], 'temp_warn' => $d['temp_warn'], 'temp_max' => $d['temp_max'], 'hum_warn' => $d['hum_warn'], 'hum_max' => $d['hum_max']],
        'schedule_today' => array_map(fn($r) => api_slot_json($r, $today), TempService::slotsOn($today, (int)$d['id'])),
        'last_reading' => $last !== null ? TempService::summary((int)$last) : null, 'server_time' => date('c')]);
}

function api_h_schedules_today(array $ctx): void
{
    $today = date('Y-m-d');
    $devId = null;
    if (isset($_GET['device_code']) && $_GET['device_code'] !== '') {
        $devId = (int)Database::fetchValue('SELECT id FROM temp_devices WHERE code = ?', [(string)$_GET['device_code']]);
        if ($devId === 0) {
            throw new ApiException('Alat tidak ditemukan.', 404);
        }
    }
    ApiResponse::ok('OK', ['date' => $today, 'server_time' => date('c'), 'slots' => array_map(fn($r) => api_slot_json($r, $today), TempService::slotsOn($today, $devId))]);
}

function api_scalar($v)
{
    return (is_string($v) || is_int($v) || is_float($v)) ? $v : null;
}

/** body: {request_id, qr_code|device_code, measured_at?, temperature, humidity, ocr_temperature?, ocr_humidity?, correction_note?} */
function api_h_temp_reading_create(array $ctx): void
{
    $b = api_body();
    $rid = api_request_id($b);
    $in = ['request_id' => $rid, 'qr_code' => api_str($b['qr_code'] ?? null, 60), 'device_code' => api_str($b['device_code'] ?? null, 30),
           'measured_at' => api_str($b['measured_at'] ?? null, 40), 'temperature' => api_scalar($b['temperature'] ?? null), 'humidity' => api_scalar($b['humidity'] ?? null),
           'correction_note' => api_str($b['correction_note'] ?? null, 500)];
    if ($in['qr_code'] === null && $in['device_code'] === null) {
        throw new ApiException('qr_code atau device_code wajib diisi.', 422);
    }
    foreach (['ocr_temperature', 'ocr_humidity'] as $k) {
        if (array_key_exists($k, $b)) {
            $in[$k] = api_scalar($b[$k]);
        }
    }
    api_tx($ctx, 'api.temp.reading', $in, fn($actor) => TempService::submitReading($in, $actor), 'Pengukuran berhasil dicatat.');
}

/** body: {request_id, temperature?, humidity?, reason} */
function api_h_temp_correction(array $ctx): void
{
    $b = api_body();
    $in = ['request_id' => api_request_id($b), 'reading_id' => (int)$ctx['params']['id'], 'temperature' => api_scalar($b['temperature'] ?? null),
           'humidity' => api_scalar($b['humidity'] ?? null), 'reason' => api_str($b['reason'] ?? null, 500)];
    api_tx($ctx, 'api.temp.correction', $in, fn($actor) => TempService::correct((int)$in['reading_id'], $in, $actor), 'Koreksi manual dicatat.');
}

function api_h_temp_submission(array $ctx): void
{
    $id = Database::fetchValue('SELECT id FROM temp_readings WHERE request_id = ? AND api_user_id = ?', [(string)$ctx['params']['rid'], (int)$ctx['auth']['user']['id']]);
    if ($id === null) {
        throw new ApiException('Belum ada pengukuran dengan request_id ini (belum diterima server).', 404);
    }
    ApiResponse::ok('Pengukuran sudah diterima server.', TempService::summary((int)$id));
}

function api_h_temp_readings(array $ctx): void
{
    $code = (string)($_GET['device_code'] ?? '');
    $dev = $code !== '' ? Database::fetchOne('SELECT id, code, name FROM temp_devices WHERE code = ?', [$code]) : null;
    if (!$dev) {
        throw new ApiException('device_code wajib diisi dan harus dikenali.', 422);
    }
    [$page, $per, $off] = api_page();
    $w = ['r.device_id = ?'];
    $p = [(int)$dev['id']];
    if (($f = valid_date((string)($_GET['from'] ?? ''))) !== '') { $w[] = 'r.measured_at >= ?'; $p[] = $f . ' 00:00:00'; }
    if (($t = valid_date((string)($_GET['to'] ?? ''))) !== '') { $w[] = 'r.measured_at < DATE_ADD(?, INTERVAL 1 DAY)'; $p[] = $t; }
    $ws = implode(' AND ', $w);
    $total = (int)Database::fetchValue("SELECT COUNT(*) FROM temp_readings r WHERE $ws", $p);
    $ids = Database::fetchAll("SELECT r.id FROM temp_readings r WHERE $ws ORDER BY r.measured_at DESC, r.id DESC LIMIT " . (int)$per . ' OFFSET ' . (int)$off, $p);
    ApiResponse::ok('OK', ['device' => ['code' => $dev['code'], 'name' => $dev['name']], 'items' => array_map(fn($r) => TempService::summary((int)$r['id']), $ids), 'page' => $page, 'per_page' => $per, 'total' => $total]);
}
/**
 * Pemeriksaan koneksi aplikasi Flutter.
 * Tidak membutuhkan autentikasi.
 */
function api_h_server_info(array $ctx): void
{
    ApiResponse::ok(
        'Sinar Sosro WMS API aktif.',
        [
            'app' => 'sinar_sosro_wms',
            'api_version' => 'v1',
            'status' => 'ok',
            'server_time' => date('c'),
        ]
    );
}
// ----------------------------------------------------------------------------- tabel rute & dispatcher
/** @return array<int,array{0:string,1:string,2:callable,3:bool}> [metode, regex, handler, butuh autentikasi] */
function api_routes(): array
{
    $routes = [
        ['GET', '#^/server-info$#', 'api_h_server_info', false],
        ['POST', '#^/auth/login$#',                           'api_h_login',           false],
        ['POST', '#^/auth/logout$#',                          'api_h_logout',          true],
        ['GET',  '#^/auth/me$#',                              'api_h_me',              true],
        ['GET',  '#^/lookups$#',                              'api_h_lookups',         true],
        ['GET',  '#^/materials$#',                            'api_h_materials',       true],
        ['GET',  '#^/stock-units/by-qr/(?P<code>[^/]+)$#',     'api_h_stock_unit_by_qr', true],
        ['GET',  '#^/materials/by-qr/(?P<code>[^/]+)$#',      'api_h_material_by_qr',  true],
        ['GET',  '#^/materials/(?P<id>\d+)/stock$#',          'api_h_material_stock',  true],
        ['POST', '#^/issues$#',                               'api_h_issue_create',    true],
        ['GET',  '#^/issues$#',                               'api_h_issue_list',      true],
        ['GET',  '#^/issues/(?P<id>\d+)$#',                   'api_h_issue_show',      true],
        ['POST', '#^/transfers$#',                            'api_h_transfer_create', true],
        ['POST', '#^/repacking$#',                            'api_h_repacking_create', true],
        ['POST', '#^/receipts$#',                             'api_h_receipt_create',  true],
        ['GET',  '#^/opname/sessions$#',                      'api_h_opname_list',     true],
        ['POST', '#^/opname/sessions$#',                      'api_h_opname_create',   true],
        ['GET',  '#^/opname/sessions/(?P<id>\\d+)$#',          'api_h_opname_show',     true],
        ['POST', '#^/opname/sessions/(?P<id>\\d+)/counts$#',   'api_h_opname_counts',   true],
        ['POST', '#^/opname/sessions/(?P<id>\\d+)/submit$#',   'api_h_opname_submit',   true],
        ['GET',  '#^/temperatures/devices/by-qr/(?P<code>[^/]+)$#',            'api_h_temp_device_by_qr',    true],
        ['GET',  '#^/schedules/today$#',                                       'api_h_schedules_today',      true],
        ['POST', '#^/temperatures/readings$#',                                 'api_h_temp_reading_create',  true],
        ['GET',  '#^/temperatures/readings$#',                                 'api_h_temp_readings',        true],
        ['POST', '#^/temperatures/readings/(?P<id>\d+)/correction$#',          'api_h_temp_correction',      true],
        ['GET',  '#^/temperatures/submissions/(?P<rid>[A-Za-z0-9._:-]{8,64})$#', 'api_h_temp_submission',    true],
    ];

    return array_merge($routes, api_routes_extra());
}

function api_dispatch(): void
{
    try {
        $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = api_path();
        $allowed = [];
        foreach (api_routes() as [$m, $pattern, $handler, $auth]) {
            if (!preg_match($pattern, $path, $mm)) {
                continue;
            }
            if ($m !== $method) {
                $allowed[] = $m;
                continue;
            }
            $ctx = ['params' => array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY), 'auth' => $auth ? ApiAuth::authenticate() : null];
            $handler($ctx);
            throw new ApiException('Handler tidak memberi respons.', 500);
        }
        if ($allowed) {
            throw new ApiException('Metode tidak diizinkan.', 405, [], ['Allow' => implode(', ', array_unique($allowed))]);
        }
        throw new ApiException('Endpoint tidak ditemukan.', 404);
    } catch (ApiException $e) {
        ApiResponse::error($e->getMessage(), $e->status, $e->messages, $e->headers);
    } catch (StockException $e) {
        ApiResponse::error($e->getMessage(), $e->httpStatus, $e->errors ?: [$e->getMessage()]);
    } catch (Throwable $e) {
        log_error($e, 'api');
        ApiResponse::error('Terjadi kesalahan pada server.', 500, ['Transaksi dibatalkan; tidak ada stok yang berubah. Coba lagi dengan request_id yang sama.']);
    }
}
