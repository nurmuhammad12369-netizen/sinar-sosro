<?php
declare(strict_types=1);



function api_routes_extra(): array
{
    return [
        ['GET',  '#^/stock-units/by-qr/(?P<code>[^/]+)/returnable$#',        'api_x_unit_returnable',     true],
        ['GET',  '#^/transactions/(?P<type>issue|transfer|repacking)/(?P<id>\d+)/units$#', 'api_x_transaction_units', true],
        ['GET',  '#^/dashboard/summary$#',                                  'api_x_dashboard_summary',   true],
        ['GET',  '#^/stock/totals$#',                                       'api_x_stock_totals',        true],
        ['GET',  '#^/dashboard/overview$#',                                 'api_x_overview',            true],
        ['GET',  '#^/temperature/overview$#',                               'api_x_temp_overview',       true],
        ['GET',  '#^/dashboard/temperature-trend$#',                        'api_x_temperature_trend',   true],
        ['GET',  '#^/materials/(?P<id>\d+)/trend$#',                        'api_x_material_trend',      true],
        ['GET',  '#^/stock-units/by-qr/(?P<code>[^/]+)/history$#',          'api_x_unit_history',        true],
        ['GET',  '#^/notifications$#',                                      'api_x_notifications',       true],
        ['GET',  '#^/reports/shift-summary$#',                              'api_x_shift_summary',       true],
        ['GET',  '#^/opname/sessions$#',                                    'api_x_opname_list',         true],
        ['GET',  '#^/opname/sessions/(?P<id>\d+)$#',                        'api_x_opname_show',         true],
        ['POST', '#^/opname/sessions/(?P<id>\d+)/counts$#',                 'api_x_opname_counts',       true],
        ['GET',  '#^/receipts/recent$#',                                    'api_x_receipts_recent',     true],
        ['GET',  '#^/reports/monthly-usage$#',                              'api_x_monthly_usage',       true],
    ];
}

function api_x_dec($v): float
{
    return (float)$v;
}

/** Ringkasan untuk layar Home: perlu perhatian, komposisi gudang, top bahan, per shift. */
function api_x_dashboard_summary(array $ctx): void
{
    $today = date('Y-m-d');

    $low = Database::fetchAll(
        "SELECT m.id, m.code, m.name, u.code AS unit, m.min_stock, COALESCE(SUM(b.qty), 0) AS qty
         FROM materials m JOIN units u ON u.id = m.unit_id
         LEFT JOIN stock_balances b ON b.material_id = m.id AND b.quality_status = 'LAYAK'
         WHERE m.is_active = 1 AND m.min_stock IS NOT NULL AND m.min_stock > 0
         GROUP BY m.id, m.code, m.name, u.code, m.min_stock
         HAVING COALESCE(SUM(b.qty), 0) < m.min_stock
         ORDER BY (COALESCE(SUM(b.qty), 0) / m.min_stock) ASC LIMIT 20"
    );
    $lowOut = array_map(fn($r) => ['material_id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name'], 'unit' => $r['unit'],
        'qty' => api_x_dec($r['qty']), 'min_stock' => api_x_dec($r['min_stock'])], $low);

    $missed = (int)Database::fetchValue("SELECT COUNT(*) FROM temp_schedule_status WHERE check_date = ? AND status = 'TERLEWAT'", [$today]);
    $late = (int)Database::fetchValue("SELECT COUNT(*) FROM temp_schedule_status WHERE check_date = ? AND status = 'TERLAMBAT'", [$today]);
    $alarms = (int)Database::fetchValue('SELECT COUNT(*) FROM temp_alarms WHERE DATE(occurred_at) = ? AND acknowledged_at IS NULL', [$today]);

    $share = Database::fetchAll(
        "SELECT w.id, w.code, w.name, COALESCE(SUM(b.qty), 0) AS qty
         FROM warehouses w LEFT JOIN stock_balances b ON b.warehouse_id = w.id AND b.quality_status = 'LAYAK'
         WHERE w.is_active = 1 GROUP BY w.id, w.code, w.name ORDER BY w.code"
    );
    $shareOut = array_map(fn($r) => ['warehouse_id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name'], 'qty' => api_x_dec($r['qty'])], $share);

    $top = Database::fetchAll(
        "SELECT m.id, m.code, m.name, u.code AS unit, SUM(i.qty_total) AS qty, COUNT(*) AS trx
         FROM issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id
         WHERE i.status = 'POSTED' AND i.effective_date >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
         GROUP BY m.id, m.code, m.name, u.code ORDER BY trx DESC, qty DESC LIMIT 5"
    );
    $topOut = array_map(fn($r) => ['material_id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name'], 'unit' => $r['unit'],
        'qty' => api_x_dec($r['qty']), 'transactions' => (int)$r['trx']], $top);

    $rows = Database::fetchAll(
        "SELECT i.effective_date AS d, COALESCE(s.shift_no, 0) AS sn, COUNT(*) AS trx
         FROM issues i LEFT JOIN shifts s ON s.id = i.shift_id
         WHERE i.status = 'POSTED' AND i.effective_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
         GROUP BY i.effective_date, COALESCE(s.shift_no, 0)"
    );
    $byDay = [];
    for ($k = 6; $k >= 0; $k--) {
        $d = date('Y-m-d', strtotime("-$k day"));
        $byDay[$d] = ['date' => $d, 's1' => 0, 's2' => 0, 's3' => 0, 'none' => 0];
    }
    foreach ($rows as $r) {
        $d = (string)$r['d'];
        if (!isset($byDay[$d])) {
            continue;
        }
        $key = (int)$r['sn'] === 0 ? 'none' : 's' . (int)$r['sn'];
        if (isset($byDay[$d][$key])) {
            $byDay[$d][$key] += (int)$r['trx'];
        }
    }

    ApiResponse::ok('OK', [
        'date' => $today,
        'attention' => ['low_stock' => $lowOut, 'temp_missed' => $missed, 'temp_late' => $late, 'temp_alarms' => $alarms],
        'warehouse_share' => $shareOut,
        'top_issued' => $topOut,
        'issues_by_shift' => array_values($byDay),
    ]);
}

/** Suhu & kelembapan hari ini per alat (titik pengukuran + ambang). */
function api_x_temperature_trend(array $ctx): void
{
    $date = (string)($_GET['date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new ApiException('date harus berformat YYYY-MM-DD.', 422);
    }
    $devs = Database::fetchAll(
        'SELECT d.id, d.code, d.name, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max
         FROM temp_devices d JOIN temp_standards s ON s.id = d.standard_id WHERE d.is_active = 1 ORDER BY d.code'
    );
    $out = [];
    foreach ($devs as $d) {
        $pts = Database::fetchAll(
            'SELECT measured_at, final_temperature, final_humidity FROM temp_readings
             WHERE device_id = ? AND DATE(measured_at) = ? AND final_temperature IS NOT NULL ORDER BY measured_at',
            [(int)$d['id'], $date]
        );
        $out[] = [
            'device_code' => $d['code'], 'name' => $d['name'],
            'temp_warn' => api_x_dec($d['temp_warn']), 'temp_max' => api_x_dec($d['temp_max']),
            'hum_warn' => api_x_dec($d['hum_warn']), 'hum_max' => api_x_dec($d['hum_max']),
            'points' => array_map(fn($p) => ['t' => substr((string)$p['measured_at'], 11, 5), 'temp' => api_x_dec($p['final_temperature']),
                'hum' => $p['final_humidity'] === null ? null : api_x_dec($p['final_humidity'])], $pts),
        ];
    }
    ApiResponse::ok('OK', ['date' => $date, 'devices' => $out]);
}

/** Tren total saldo LAYAK suatu bahan 14 hari terakhir (dihitung mundur dari saldo sekarang). */
function api_x_material_trend(array $ctx): void
{
    $id = (int)$ctx['params']['id'];
    if (!Database::fetchValue('SELECT COUNT(*) FROM materials WHERE id = ?', [$id])) {
        throw new ApiException('Bahan tidak ditemukan.', 404);
    }
    $cur = api_x_dec(Database::fetchValue("SELECT COALESCE(SUM(qty), 0) FROM stock_balances WHERE material_id = ? AND quality_status = 'LAYAK'", [$id]));
    $net = [];
    foreach (Database::fetchAll(
        "SELECT effective_date AS d, SUM(qty_signed) AS n FROM stock_movements
         WHERE material_id = ? AND quality_status = 'LAYAK' AND effective_date >= DATE_SUB(CURDATE(), INTERVAL 13 DAY) GROUP BY effective_date",
        [$id]
    ) as $r) {
        $net[(string)$r['d']] = api_x_dec($r['n']);
    }
    $days = [];
    $level = $cur;
    for ($k = 0; $k <= 13; $k++) {
        $d = date('Y-m-d', strtotime("-$k day"));
        array_unshift($days, ['date' => $d, 'qty' => round($level, 3)]);
        $level -= $net[$d] ?? 0.0;   // saldo akhir hari sebelumnya
    }
    ApiResponse::ok('OK', ['material_id' => $id, 'points' => $days]);
}

/** Linimasa satu pallet/wadah dari QR-nya. */
function api_x_unit_history(array $ctx): void
{
    $code = (string)$ctx['params']['code'];
    $u = Database::fetchOne(
        'SELECT su.id, su.qr_code, su.label, su.status, su.qty_initial, su.qty_remaining, su.batch_no, su.production_date, su.source_type,
                m.code AS mcode, m.name AS mname, un.code AS ucode
         FROM stock_units su JOIN materials m ON m.id = su.material_id JOIN units un ON un.id = m.unit_id WHERE su.qr_code = ? LIMIT 1',
        [$code]
    );
    if (!$u) {
        throw new ApiException('QR wadah tidak ditemukan.', 404);
    }
    $rows = Database::fetchAll(
        "SELECT mv.occurred_at, mv.movement_type, mu.qty_signed, mv.ref_type, mv.notes, w.name AS wh, s.name AS shift_name
         FROM stock_movement_units mu JOIN stock_movements mv ON mv.id = mu.movement_id
         JOIN warehouses w ON w.id = mv.warehouse_id LEFT JOIN shifts s ON s.id = mv.shift_id
         WHERE mu.stock_unit_id = ? ORDER BY mv.occurred_at DESC, mv.id DESC LIMIT 100",
        [(int)$u['id']]
    );
    ApiResponse::ok('OK', [
        'unit' => ['qr_code' => $u['qr_code'], 'label' => $u['label'], 'status' => $u['status'], 'material_code' => $u['mcode'], 'material_name' => $u['mname'],
            'unit_code' => $u['ucode'], 'qty_initial' => api_x_dec($u['qty_initial']), 'qty_remaining' => api_x_dec($u['qty_remaining']),
            'batch_no' => $u['batch_no'], 'production_date' => $u['production_date'], 'source_type' => $u['source_type']],
        'events' => array_map(fn($r) => ['at' => api_iso((string)$r['occurred_at']), 'type' => $r['movement_type'], 'qty' => api_x_dec($r['qty_signed']),
            'ref_type' => $r['ref_type'], 'warehouse' => $r['wh'], 'shift' => $r['shift_name'], 'notes' => $r['notes']], $rows),
    ]);
}

/** Notifikasi server (stok minimum, suhu di luar batas, dll.) 7 hari terakhir. Tidak menandai terbaca. */
function api_x_notifications(array $ctx): void
{
    $rows = Database::fetchAll(
        "SELECT id, type, severity, title, message, ref_type, ref_id, created_at FROM notifications
         WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND type IN ('STOK_MINIMUM','SUHU_LUAR_BATAS','KELEMBAPAN_LUAR_BATAS','JADWAL_TERLEWAT','STOK_TIDAK_CUKUP','SISTEM')
         ORDER BY created_at DESC LIMIT 40"
    );
    ApiResponse::ok('OK', ['items' => array_map(fn($r) => ['id' => (int)$r['id'], 'type' => $r['type'], 'severity' => $r['severity'], 'title' => $r['title'],
        'message' => $r['message'], 'ref_type' => $r['ref_type'], 'ref_id' => $r['ref_id'] === null ? null : (int)$r['ref_id'], 'created_at' => api_iso((string)$r['created_at'])], $rows)]);
}

/** Rekap pengeluaran suatu tanggal (opsional per shift) untuk dibagikan. */
function api_x_shift_summary(array $ctx): void
{
    $date = (string)($_GET['date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new ApiException('date harus berformat YYYY-MM-DD.', 422);
    }
    $w = ["i.status = 'POSTED'", 'i.effective_date = ?'];
    $p = [$date];
    $shiftName = 'Semua shift';
    $sid = api_int($_GET['shift_id'] ?? null);
    if ($sid) {
        $sh = Database::fetchOne('SELECT name FROM shifts WHERE id = ?', [$sid]);
        if (!$sh) {
            throw new ApiException('Shift tidak ditemukan.', 404);
        }
        $w[] = 'i.shift_id = ?';
        $p[] = $sid;
        $shiftName = (string)$sh['name'];
    }
    if (($_GET['mine'] ?? '') === '1') {
        $w[] = 'i.api_user_id = ?';
        $p[] = (int)$ctx['auth']['user']['id'];
    }
    $rows = Database::fetchAll(
        'SELECT m.code, m.name, u.code AS unit, SUM(i.qty_total) AS qty, COUNT(*) AS trx
         FROM issues i JOIN materials m ON m.id = i.material_id JOIN units u ON u.id = i.unit_id
         WHERE ' . implode(' AND ', $w) . ' GROUP BY m.id, m.code, m.name, u.code ORDER BY m.name',
        $p
    );
    ApiResponse::ok('OK', ['date' => $date, 'shift' => $shiftName, 'items' => array_map(fn($r) => ['code' => $r['code'], 'name' => $r['name'], 'unit' => $r['unit'],
        'qty' => api_x_dec($r['qty']), 'transactions' => (int)$r['trx']], $rows)]);
}

// ----------------------------------------------------------------------------- opname

function api_x_opname_list(array $ctx): void
{
    $rows = Database::fetchAll(
        "SELECT s.id, s.session_no, s.status, s.notes, s.created_at, w.name AS wh,
                (SELECT COUNT(*) FROM stock_opname_items i WHERE i.session_id = s.id) AS total,
                (SELECT COUNT(*) FROM stock_opname_items i WHERE i.session_id = s.id AND i.physical_qty IS NOT NULL) AS counted
         FROM stock_opname_sessions s JOIN warehouses w ON w.id = s.warehouse_id WHERE s.status = 'COUNTING' ORDER BY s.id DESC LIMIT 30"
    );
    ApiResponse::ok('OK', ['items' => array_map(fn($r) => ['id' => (int)$r['id'], 'session_no' => $r['session_no'], 'status' => $r['status'], 'warehouse' => $r['wh'],
        'notes' => $r['notes'], 'total' => (int)$r['total'], 'counted' => (int)$r['counted'], 'created_at' => api_iso((string)$r['created_at'])], $rows)]);
}

function api_x_opname_show(array $ctx): void
{
    $id = (int)$ctx['params']['id'];
    $s = Database::fetchOne('SELECT s.id, s.session_no, s.status, s.notes, w.name AS wh FROM stock_opname_sessions s JOIN warehouses w ON w.id = s.warehouse_id WHERE s.id = ?', [$id]);
    if (!$s) {
        throw new ApiException('Sesi opname tidak ditemukan.', 404);
    }
    $items = Database::fetchAll(
        'SELECT i.id, i.physical_qty, i.diff_qty, i.reason, m.code, m.name, u.code AS unit, u.decimals, l.code AS loc, sp.name AS supplier
         FROM stock_opname_items i JOIN stock_balances b ON b.id = i.balance_id JOIN materials m ON m.id = b.material_id JOIN units u ON u.id = m.unit_id
         LEFT JOIN locations l ON l.id = b.location_id LEFT JOIN suppliers sp ON sp.id = b.supplier_id
         WHERE i.session_id = ? ORDER BY m.name, l.code',
        [$id]
    );
    // Hitungan buta: saldo sistem tidak dikirim; selisih hanya diberitahukan setelah baris diisi.
    ApiResponse::ok('OK', ['session' => ['id' => (int)$s['id'], 'session_no' => $s['session_no'], 'status' => $s['status'], 'warehouse' => $s['wh'], 'notes' => $s['notes']],
        'items' => array_map(fn($r) => ['id' => (int)$r['id'], 'material_code' => $r['code'], 'material_name' => $r['name'], 'unit' => $r['unit'], 'decimals' => (int)$r['decimals'],
            'location' => $r['loc'], 'supplier' => $r['supplier'], 'physical_qty' => $r['physical_qty'] === null ? null : api_x_dec($r['physical_qty']),
            'has_diff' => $r['physical_qty'] !== null && abs(api_x_dec($r['diff_qty'])) > 0.0004, 'reason' => $r['reason']], $items)]);
}

/** body: {items:[{id, physical, reason?}], submit?:bool}. Simpan hitungan; bila submit=true ajukan persetujuan admin. */
function api_x_opname_counts(array $ctx): void
{
    $id = (int)$ctx['params']['id'];
    $b = api_body();
    $raw = $b['items'] ?? null;
    if (!is_array($raw) || !$raw || count($raw) > 500) {
        throw new ApiException('items wajib diisi (maks. 500 baris).', 422);
    }
    $rows = [];
    foreach ($raw as $it) {
        if (!is_array($it) || api_int($it['id'] ?? null) === null) {
            throw new ApiException('Setiap item harus punya id.', 422);
        }
        $phys = $it['physical'] ?? '';
        $rows[api_int($it['id'])] = ['physical' => is_scalar($phys) ? (string)$phys : '', 'reason' => api_str($it['reason'] ?? null, 500) ?? ''];
    }
    $user = $ctx['auth']['user'];
    $name = (string)($user['full_name'] ?? $user['username'] ?? 'petugas');
    $actor = ['api_user_id' => (int)$user['id']];
    StockOpnameService::saveCounts($id, $rows, $name, $actor);
    $submitted = false;
    if (!empty($b['submit'])) {
        StockOpnameService::submit($id, $actor);
        $submitted = true;
    }
    ApiResponse::ok($submitted ? 'Hitungan diajukan untuk persetujuan admin.' : 'Hitungan disimpan.', ['submitted' => $submitted]);
}


/**
 * Pengeluaran yang dapat dikembalikan (sisa produksi) untuk satu pallet yang dipindai.
 * Dicari dari pengeluaran yang mengambil dari wadah itu (atau saldo yang sama bila data lama
 * belum mencatat wadah), terbaru lebih dulu. Hanya yang masih punya sisa untuk dikembalikan.
 */
function api_x_unit_returnable(array $ctx): void
{
    $code = (string)$ctx['params']['code'];
    $u = Database::fetchOne('SELECT id, balance_id, material_id FROM stock_units WHERE qr_code = ? LIMIT 1', [$code]);
    if (!$u) {
        throw new ApiException('QR wadah tidak ditemukan.', 404);
    }
    $rows = Database::fetchAll(
        "SELECT i.id, i.issue_no, i.occurred_at, i.qty_total, i.status, un.code AS ucode, s.shift_no,
                SUM(CASE WHEN ii.stock_unit_id = ? THEN ii.qty ELSE 0 END) AS from_unit,
                (SELECT COALESCE(SUM(t.qty_total), 0) FROM transfers t WHERE t.source_issue_id = i.id AND t.transfer_type = 'RETURN_PRODUCTION' AND t.status = 'POSTED') AS returned
         FROM issues i JOIN issue_items ii ON ii.issue_id = i.id JOIN units un ON un.id = i.unit_id LEFT JOIN shifts s ON s.id = i.shift_id
         WHERE i.status = 'POSTED' AND i.material_id = ? AND (ii.stock_unit_id = ? OR (ii.stock_unit_id IS NULL AND ii.balance_id = ?))
         GROUP BY i.id, i.issue_no, i.occurred_at, i.qty_total, i.status, un.code, s.shift_no
         ORDER BY i.id DESC LIMIT 10",
        [(int)$u['id'], (int)$u['material_id'], (int)$u['id'], (int)$u['balance_id']]
    );
    $out = [];
    foreach ($rows as $r) {
        $issued = api_x_dec($r['qty_total']);
        $ret = api_x_dec($r['returned']);
        if ($issued - $ret <= 0.0004) {
            continue;
        }
        $out[] = ['id' => (int)$r['id'], 'issue_no' => $r['issue_no'], 'occurred_at' => api_iso((string)$r['occurred_at']), 'status' => $r['status'],
            'shift' => $r['shift_no'] === null ? null : (int)$r['shift_no'], 'unit' => $r['ucode'], 'qty_total' => $issued,
            'from_unit' => api_x_dec($r['from_unit']), 'already_returned' => $ret, 'returnable' => round($issued - $ret, 3)];
    }
    ApiResponse::ok('OK', ['items' => $out]);
}

/** Wadah/pallet yang terlibat dalam satu transaksi (untuk riwayat): QR, label, perubahan jumlah, gudang. */
function api_x_transaction_units(array $ctx): void
{
    $type = (string)$ctx['params']['type'];
    $id = (int)$ctx['params']['id'];
    $map = ['issue' => 'ISSUE', 'transfer' => 'TRANSFER', 'repacking' => 'REPACKING'];
    $ref = $map[$type];

    $rows = Database::fetchAll(
        "SELECT su.qr_code, su.label, su.status, mu.qty_signed, mv.movement_type, w.name AS wh, l.code AS loc
         FROM stock_movements mv JOIN stock_movement_units mu ON mu.movement_id = mv.id JOIN stock_units su ON su.id = mu.stock_unit_id
         JOIN warehouses w ON w.id = mv.warehouse_id LEFT JOIN locations l ON l.id = mv.location_id
         WHERE mv.ref_type = ? AND mv.ref_id = ? ORDER BY mv.id, su.id",
        [$ref, $id]
    );
    $units = array_map(fn($r) => ['qr_code' => $r['qr_code'], 'label' => $r['label'], 'status' => $r['status'], 'qty' => api_x_dec($r['qty_signed']),
        'movement' => $r['movement_type'], 'warehouse' => $r['wh'], 'location' => $r['loc']], $rows);

    // Wadah baru yang dibuat transaksi ini (transfer sebagian, sisa produksi, repacking).
    $seen = array_column($units, 'qr_code');
    if ($ref !== 'ISSUE') {
        foreach (Database::fetchAll("SELECT su.qr_code, su.label, su.status, su.qty_initial, w.name AS wh FROM stock_units su JOIN stock_balances b ON b.id = su.balance_id JOIN warehouses w ON w.id = b.warehouse_id
                                     WHERE su.source_type = ? AND su.source_id = ? ORDER BY su.id", [$ref, $id]) as $r) {
            if (!in_array($r['qr_code'], $seen, true)) {
                $units[] = ['qr_code' => $r['qr_code'], 'label' => $r['label'], 'status' => $r['status'], 'qty' => api_x_dec($r['qty_initial']), 'movement' => 'NEW_UNIT', 'warehouse' => $r['wh'], 'location' => null];
            }
        }
    }
    ApiResponse::ok('OK', ['ref_type' => $ref, 'ref_id' => $id, 'units' => $units]);
}


/** Angka kartu Home bergaya mockup: total bahan, transaksi masuk/keluar hari ini dan 7 hari terakhir. */
function api_x_overview(array $ctx): void
{
    $today = date('Y-m-d');
    $from = date('Y-m-d', strtotime('-6 days'));
    $items = (int)Database::fetchValue('SELECT COUNT(*) FROM materials WHERE is_active = 1');
    $rows = Database::fetchAll(
        "SELECT effective_date AS d, movement_type AS t, COUNT(DISTINCT ref_id) AS n
         FROM stock_movements WHERE effective_date BETWEEN ? AND ? AND movement_type IN ('RECEIPT','ISSUE')
         GROUP BY effective_date, movement_type",
        [$from, $today]
    );
    $map = [];
    foreach ($rows as $r) {
        $map[$r['d']][$r['t']] = (int)$r['n'];
    }
    $days = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $days[] = ['date' => $d, 'in' => $map[$d]['RECEIPT'] ?? 0, 'out' => $map[$d]['ISSUE'] ?? 0];
    }
    $last = end($days);
    // Jumlah (qty) hari ini per satuan, karena satuan bahan berbeda (pcs, kg, liter, ...).
    $qty = ['RECEIPT' => [], 'ISSUE' => []];
    foreach (Database::fetchAll(
        "SELECT sm.movement_type AS t, u.code AS unit, SUM(ABS(sm.qty_signed)) AS q
         FROM stock_movements sm JOIN units u ON u.id = sm.unit_id
         WHERE sm.effective_date = ? AND sm.movement_type IN ('RECEIPT','ISSUE') GROUP BY sm.movement_type, u.code ORDER BY q DESC",
        [$today]
    ) as $r) {
        $qty[$r['t']][] = ['unit' => $r['unit'], 'qty' => api_x_dec($r['q'])];
    }
    ApiResponse::ok('OK', ['total_items' => $items, 'in_today' => $last['in'], 'out_today' => $last['out'],
        'in_qty' => $qty['RECEIPT'], 'out_qty' => $qty['ISSUE'], 'days' => $days]);
}

/** Pembacaan suhu/RH terakhir per alat aktif, beserta status dan batas aman. */
function api_x_temp_overview(array $ctx): void
{
    $rows = Database::fetchAll(
        "SELECT d.id, d.code, d.name, w.name AS wname, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max,
                r.final_temperature AS t, r.final_humidity AS h, r.temp_status, r.humidity_status, r.measured_at
         FROM temp_devices d
         JOIN warehouses w ON w.id = d.warehouse_id
         JOIN temp_standards s ON s.id = d.standard_id
         LEFT JOIN temp_readings r ON r.id = (SELECT r2.id FROM temp_readings r2 WHERE r2.device_id = d.id AND r2.final_temperature IS NOT NULL ORDER BY r2.measured_at DESC, r2.id DESC LIMIT 1)
         WHERE d.is_active = 1 ORDER BY d.code"
    );
    $rank = ['AMAN' => 0, 'PERLU_KOREKSI' => 1, 'WASPADA' => 2, 'BAHAYA' => 3];
    $out = [];
    $sumT = 0; $nT = 0; $sumH = 0; $nH = 0; $worst = 'AMAN'; $latest = null;
    foreach ($rows as $r) {
        $st = $r['t'] === null ? null : (($rank[$r['temp_status']] ?? 0) >= ($rank[$r['humidity_status']] ?? 0) ? $r['temp_status'] : $r['humidity_status']);
        if ($r['t'] !== null) { $sumT += (float)$r['t']; $nT++; }
        if ($r['h'] !== null) { $sumH += (float)$r['h']; $nH++; }
        if ($st !== null && ($rank[$st] ?? 0) > ($rank[$worst] ?? 0)) { $worst = $st; }
        if ($r['measured_at'] !== null && ($latest === null || $r['measured_at'] > $latest)) { $latest = $r['measured_at']; }
        $out[] = ['device_id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name'], 'warehouse' => $r['wname'],
            'temperature' => $r['t'] === null ? null : (float)$r['t'], 'humidity' => $r['h'] === null ? null : (float)$r['h'],
            'status' => $st, 'measured_at' => $r['measured_at'],
            'temp_warn' => (float)$r['temp_warn'], 'temp_max' => (float)$r['temp_max'], 'hum_warn' => (float)$r['hum_warn'], 'hum_max' => (float)$r['hum_max']];
    }
    $alarms = array_map(fn($a) => ['device' => $a['dname'], 'warehouse' => $a['wname'], 'kind' => $a['kind'], 'level' => $a['level'],
        'value' => api_x_dec($a['value']), 'threshold' => api_x_dec($a['threshold']), 'occurred_at' => $a['occurred_at'], 'acknowledged' => $a['acknowledged_at'] !== null],
        Database::fetchAll("SELECT a.kind, a.level, a.value, a.threshold, a.occurred_at, a.acknowledged_at, d.name AS dname, w.name AS wname
            FROM temp_alarms a JOIN temp_devices d ON d.id = a.device_id JOIN warehouses w ON w.id = d.warehouse_id
            WHERE a.occurred_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY a.occurred_at DESC LIMIT 40"));
    ApiResponse::ok('OK', ['alarms' => $alarms, 'avg_temperature' => $nT ? round($sumT / $nT, 1) : null, 'avg_humidity' => $nH ? round($sumH / $nH, 1) : null,
        'overall' => $nT ? $worst : null, 'updated_at' => $latest, 'devices' => $out]);
}


/** Total stok per bahan (layak/rusak) dan jumlah wadah aktif, untuk daftar Data Stok. */
function api_x_stock_totals(array $ctx): void
{
    $rows = Database::fetchAll("SELECT material_id, quality_status, SUM(qty) AS q FROM stock_balances GROUP BY material_id, quality_status");
    $out = [];
    foreach ($rows as $r) {
        $k = (int)$r['material_id'];
        $out[$k] ??= ['material_id' => $k, 'layak' => 0.0, 'rusak' => 0.0, 'containers' => 0];
        $out[$k][$r['quality_status'] === 'LAYAK' ? 'layak' : 'rusak'] = api_x_dec($r['q']);
    }
    foreach (Database::fetchAll("SELECT material_id, COUNT(*) AS n FROM stock_units WHERE status = 'ACTIVE' AND qty_remaining > 0 GROUP BY material_id") as $r) {
        $k = (int)$r['material_id'];
        $out[$k] ??= ['material_id' => $k, 'layak' => 0.0, 'rusak' => 0.0, 'containers' => 0];
        $out[$k]['containers'] = (int)$r['n'];
    }
    ApiResponse::ok('OK', ['items' => array_values($out)]);
}

/** Rincian bahan masuk (penerimaan): ?days=1 (hari ini) | 7 | 30. Per baris: bahan, jumlah, supplier, gudang, no. DO/SJ, QR wadah. */
function api_x_receipts_recent(array $ctx): void
{
    $days = max(1, min(60, (int)($_GET['days'] ?? 1)));
    $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $rows = Database::fetchAll(
        "SELECT mv.id, mv.effective_date, m.code AS mcode, m.name AS mname, un.code AS ucode, ABS(mv.qty_signed) AS qty, mv.quality_status,
                w.name AS wh, r.receipt_no, r.do_no, r.sj_no, r.received_at,
                (SELECT GROUP_CONCAT(DISTINCT sp.name SEPARATOR ', ') FROM stock_movement_units mu JOIN stock_units su ON su.id = mu.stock_unit_id
                   JOIN stock_balances b ON b.id = su.balance_id LEFT JOIN suppliers sp ON sp.id = b.supplier_id WHERE mu.movement_id = mv.id) AS suppliers,
                (SELECT GROUP_CONCAT(su.qr_code SEPARATOR ',') FROM stock_movement_units mu JOIN stock_units su ON su.id = mu.stock_unit_id WHERE mu.movement_id = mv.id) AS qrs
         FROM stock_movements mv JOIN materials m ON m.id = mv.material_id JOIN units un ON un.id = mv.unit_id JOIN warehouses w ON w.id = mv.warehouse_id
         LEFT JOIN receipts r ON r.id = mv.ref_id
         WHERE mv.movement_type = 'RECEIPT' AND mv.effective_date BETWEEN ? AND ? ORDER BY mv.id DESC LIMIT 200",
        [$from, date('Y-m-d')]
    );
    $items = array_map(fn($r) => [
        'id' => (int)$r['id'], 'date' => $r['effective_date'], 'material' => ['code' => $r['mcode'], 'name' => $r['mname']],
        'qty' => api_x_dec($r['qty']), 'unit' => $r['ucode'], 'quality' => $r['quality_status'], 'warehouse' => $r['wh'],
        'supplier' => $r['suppliers'], 'receipt_no' => $r['receipt_no'], 'do_no' => $r['do_no'], 'sj_no' => $r['sj_no'],
        'received_at' => $r['received_at'],
        'qr_codes' => $r['qrs'] === null ? [] : array_values(array_unique(explode(',', (string)$r['qrs']))),
    ], $rows);
    $totals = [];
    foreach ($items as $it) {
        $totals[$it['unit']] = ($totals[$it['unit']] ?? 0) + $it['qty'];
    }
    $tot = [];
    foreach ($totals as $u => $q) {
        $tot[] = ['unit' => $u, 'qty' => $q];
    }
    ApiResponse::ok('OK', ['items' => $items, 'totals' => $tot, 'days' => $days]);
}

/** Pemakaian bulanan: ?months=6&material_id=ID. Tanpa material_id hanya mengembalikan peringkat pemakaian bulan ini. */
function api_x_monthly_usage(array $ctx): void
{
    $months = max(2, min(12, (int)($_GET['months'] ?? 6)));
    $mid = api_int($_GET['material_id'] ?? null);
    $from = date('Y-m-01', strtotime('-' . ($months - 1) . ' months'));

    $top = array_map(fn($r) => ['material_id' => (int)$r['id'], 'code' => $r['code'], 'name' => $r['name'], 'unit' => $r['unit'], 'out' => api_x_dec($r['q'])],
        Database::fetchAll(
            "SELECT m.id, m.code, m.name, u.code AS unit, SUM(ABS(sm.qty_signed)) AS q
             FROM stock_movements sm JOIN materials m ON m.id = sm.material_id JOIN units u ON u.id = m.unit_id
             WHERE sm.movement_type = 'ISSUE' AND sm.effective_date >= ?
             GROUP BY m.id, m.code, m.name, u.code ORDER BY q DESC LIMIT 10",
            [date('Y-m-01')]
        ));

    $out = ['top' => $top, 'material' => null, 'months' => [], 'avg_out' => 0, 'avg_week' => 0, 'suggest_min' => 0];
    if ($mid !== null) {
        $m = Database::fetchAll('SELECT m.id, m.code, m.name, u.code AS unit FROM materials m JOIN units u ON u.id = m.unit_id WHERE m.id = ?', [$mid]);
        if (!$m) {
            throw new ApiException('Bahan tidak ditemukan.', 404);
        }
        $map = [];
        foreach (Database::fetchAll(
            "SELECT DATE_FORMAT(effective_date, '%Y-%m') AS ym, movement_type AS t, SUM(ABS(qty_signed)) AS q
             FROM stock_movements WHERE material_id = ? AND movement_type IN ('RECEIPT','ISSUE') AND effective_date >= ?
             GROUP BY ym, t",
            [$mid, $from]
        ) as $r) {
            $map[$r['ym']][$r['t']] = api_x_dec($r['q']);
        }
        $list = [];
        $sum = 0.0;
        $n = 0;
        for ($i = $months - 1; $i >= 0; $i--) {
            $ym = date('Y-m', strtotime(date('Y-m-01') . " -$i months"));
            $o = $map[$ym]['ISSUE'] ?? 0.0;
            $list[] = ['month' => $ym, 'in' => $map[$ym]['RECEIPT'] ?? 0.0, 'out' => $o];
            // rata-rata hanya dari bulan penuh sebelumnya yang punya pemakaian
            if ($i > 0 && $o > 0) {
                $sum += $o;
                $n++;
            }
        }
        $avg = $n > 0 ? $sum / $n : 0.0;
        $out['material'] = ['id' => (int)$m[0]['id'], 'code' => $m[0]['code'], 'name' => $m[0]['name'], 'unit' => $m[0]['unit']];
        $out['months'] = $list;
        $out['avg_out'] = round($avg, 3);
        $out['avg_week'] = round($avg / 4.345, 3);
        $out['suggest_min'] = round($avg / 4.345 * 2, 3); // saran: pemakaian 2 minggu
    }
    ApiResponse::ok('OK', $out);
}
