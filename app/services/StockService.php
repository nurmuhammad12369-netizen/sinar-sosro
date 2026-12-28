<?php
declare(strict_types=1);

/**
 * SATU-SATUNYA jalur yang boleh mengubah stok (admin web dan API memakai kelas ini).
 *  - stock_movements (ledger) append-only = sumber kebenaran; stock_balances = saldo berjalan;
 *    stock_units = isi aktual pallet/nicktanner.
 *  - Setiap operasi berjalan dalam transaksi DB; saldo terkunci (SELECT ... FOR UPDATE) dalam urutan id naik
 *    agar tidak deadlock; stok negatif ditolak; kuantitas dihitung sebagai bilangan bulat milli (lihat Qty).
 *  - Koreksi = REVERSAL / ADJUSTMENT baru, tidak pernah menghapus atau mengubah baris ledger.
 * Pemanggil membungkus dengan Idempotency::run() agar request ulang tidak menggandakan transaksi.
 */
final class StockService
{
    private const LABEL_PREFIX = ['PALLET' => 'PLT', 'NICKTANNER' => 'NKT'];

    /**
     * Pratinjau: menjalankan operasi SUNGGUHAN di dalam transaksi lalu SELALU rollback.
     * Validasi dan ringkasan identik dengan posting, tetapi tidak ada yang tersimpan (nomor dokumen, audit, notifikasi ikut dibatalkan).
     */
    public static function dryRun(callable $fn): array
    {
        $pdo = Database::pdo();
        if ($pdo->inTransaction()) {
            throw new LogicException('dryRun tidak boleh dipanggil di dalam transaksi.');
        }
        $pdo->beginTransaction();
        try {
            return $fn();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    // =================================================================== utilitas
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now');
    }

    /** @return array{0:?int,1:?int} [admin_id, api_user_id] */
    private static function actor(array $a): array
    {
        return [isset($a['admin_id']) ? (int)$a['admin_id'] : null, isset($a['api_user_id']) ? (int)$a['api_user_id'] : null];
    }

    private static function fail(array $errors, string $msg = 'Validasi gagal.'): void
    {
        if ($errors) {
            throw new StockException($msg, 422, $errors);
        }
    }

    private static function material(int $id): array
    {
        $m = Database::fetchOne('SELECT m.*, u.code AS unit_code, u.decimals AS unit_decimals, ct.code AS container_code
                                 FROM materials m JOIN units u ON u.id = m.unit_id
                                 LEFT JOIN container_types ct ON ct.id = m.container_type_id WHERE m.id = ?', [$id]);
        if (!$m) {
            throw new StockException('Bahan tidak ditemukan.', 404);
        }
        return $m;
    }

    /** Validasi gudang+lokasi; kembalikan [warehouseId, locationId|null] atau tambahkan error. */
    private static function place($warehouseId, $locationId, array &$errors, string $prefix = ''): array
    {
        $wh = Database::fetchOne('SELECT id, is_active FROM warehouses WHERE id = ?', [(int)$warehouseId]);
        if (!$wh || !(int)$wh['is_active']) {
            $errors[] = $prefix . 'Gudang tidak valid atau nonaktif.';
            return [0, null];
        }
        $loc = null;
        if ($locationId !== null && $locationId !== '' && (int)$locationId > 0) {
            $l = Database::fetchOne('SELECT id, is_active FROM locations WHERE id = ? AND warehouse_id = ?', [(int)$locationId, (int)$wh['id']]);
            if (!$l || !(int)$l['is_active']) {
                $errors[] = $prefix . 'Lokasi/rak tidak valid atau bukan milik gudang tersebut.';
            } else {
                $loc = (int)$l['id'];
            }
        }
        return [(int)$wh['id'], $loc];
    }

    private static function qtyOrError($v, array $material, array &$errors, string $label): int
    {
        try {
            $q = Qty::milli($v);
        } catch (InvalidArgumentException $e) {
            $errors[] = $label . ': ' . $e->getMessage();
            return 0;
        }
        if ($q <= 0) {
            $errors[] = $label . ' harus lebih besar dari 0.';
        } elseif (!Qty::scaleOk($q, (int)$material['unit_decimals'])) {
            $errors[] = $label . ': satuan ' . $material['unit_code'] . ' hanya mengizinkan ' . (int)$material['unit_decimals'] . ' angka di belakang koma.';
        }
        return $q;
    }

    private static function capacityMilli($override, array $material): ?int
    {
        $v = ($override !== null && $override !== '') ? $override : $material['container_capacity'];
        if ($v === null || $v === '') {
            return null;
        }
        $n = is_string($v) ? parse_decimal($v) : (string)$v;
        return $n === null ? null : Qty::milli($n);
    }

    private static function parseWhen($v, array &$errors, string $label): ?DateTimeImmutable
    {
        $v = trim((string)$v);
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $f) {
            $d = DateTimeImmutable::createFromFormat('!' . $f, $v);
            if ($d && $d->format($f) === $v) {
                return $d;
            }
        }
        $errors[] = $label . ' tidak valid.';
        return null;
    }

    // =================================================================== saldo, wadah, ledger
    private static function balanceId(int $mat, ?int $sup, int $wh, ?int $loc, string $quality): int
    {
        $sql = 'SELECT id FROM stock_balances WHERE material_id = ? AND supplier_key = ? AND warehouse_id = ? AND location_key = ? AND quality_status = ?';
        $p = [$mat, $sup ?? 0, $wh, $loc ?? 0, $quality];
        $id = Database::fetchValue($sql, $p);
        if ($id !== null) {
            return (int)$id;
        }
        try {
            return Database::insert('INSERT INTO stock_balances (material_id, supplier_id, warehouse_id, location_id, quality_status, qty) VALUES (?,?,?,?,?,0)',
                [$mat, $sup, $wh, $loc, $quality]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '23000') {
                throw $e;
            }
            $id = Database::fetchValue($sql, $p);   // dibuat bersamaan oleh proses lain
            if ($id === null) {
                throw $e;
            }
            return (int)$id;
        }
    }

    /** Kunci saldo (urutan id naik). @return array<int,array> */
    private static function lockBalances(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach (Database::fetchAll("SELECT * FROM stock_balances WHERE id IN ($in) ORDER BY id FOR UPDATE", $ids) as $r) {
            $out[(int)$r['id']] = $r;
        }
        return $out;
    }

    /** Tulis satu baris ledger + perbarui saldo. Saldo harus sudah dikunci. @return int movement id */
    private static function move(array $p): int
    {
        $b = Database::fetchOne('SELECT b.*, m.unit_id FROM stock_balances b JOIN materials m ON m.id = b.material_id WHERE b.id = ? FOR UPDATE', [$p['balance_id']]);
        if (!$b) {
            throw new StockException('Saldo stok tidak ditemukan.', 404);
        }
        $new = Qty::milli($b['qty']) + (int)$p['qty'];
        if ($new < 0) {
            throw new StockException('Stok tidak mencukupi.', 422, ['Stok tersedia ' . Qty::fmt(Qty::milli($b['qty'])) . ', diminta ' . Qty::fmt(-(int)$p['qty']) . '.']);
        }
        Database::execute('UPDATE stock_balances SET qty = ? WHERE id = ?', [Qty::dec($new), $b['id']]);
        [$adminId, $apiId] = self::actor($p['actor']);
        return Database::insert(
            'INSERT INTO stock_movements (movement_type, balance_id, material_id, supplier_id, warehouse_id, location_id, quality_status, unit_id,
                qty_signed, balance_after, effective_date, occurred_at, shift_id, ref_type, ref_id, reversal_of_id, admin_id, api_user_id, notes)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$p['type'], $b['id'], $b['material_id'], $b['supplier_id'], $b['warehouse_id'], $b['location_id'], $b['quality_status'], $b['unit_id'],
             Qty::dec((int)$p['qty']), Qty::dec($new), $p['effective_date'], $p['occurred_at'], $p['shift_id'] ?? null,
             $p['ref_type'], $p['ref_id'], $p['reversal_of'] ?? null, $adminId, $apiId, isset($p['notes']) ? mb_substr((string)$p['notes'], 0, 500) : null]
        );
    }

    private static function moveUnit(int $movementId, int $unitId, int $qtySigned): void
    {
        Database::execute('INSERT INTO stock_movement_units (movement_id, stock_unit_id, qty_signed) VALUES (?,?,?)', [$movementId, $unitId, Qty::dec($qtySigned)]);
    }

    private static function createUnit(int $balanceId, int $materialId, int $ctypeId, string $ctypeCode, int $qty, string $srcType, int $srcId, ?string $note = null): int
    {
        $id = Database::insert('INSERT INTO stock_units (balance_id, material_id, container_type_id, qty_initial, qty_remaining, status, source_type, source_id, packaging_note, qr_code)
                                VALUES (?,?,?,?,?,\'ACTIVE\',?,?,?,?)',
            [$balanceId, $materialId, $ctypeId, Qty::dec($qty), Qty::dec($qty), $srcType, $srcId, $note, 'TMP-' . bin2hex(random_bytes(16))]);
        $prefix = (strtoupper($ctypeCode) === 'NICKTANNER') ? 'NKT' : ((strtoupper($ctypeCode) === 'PALLET') ? 'PAL' : 'WDH');
        $label = (self::LABEL_PREFIX[$ctypeCode] ?? $prefix) . '-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
        $qr = $prefix . '-' . str_pad((string)$id, 10, '0', STR_PAD_LEFT);
        Database::execute('UPDATE stock_units SET label = ?, qr_code = ? WHERE id = ?', [$label, $qr, $id]);
        return $id;
    }

    /** Ubah isi wadah (delta bertanda). Wadah kosong -> EMPTY. */
    private static function unitDelta(int $unitId, int $delta): void
    {
        $u = Database::fetchOne('SELECT qty_initial, qty_remaining, status FROM stock_units WHERE id = ? FOR UPDATE', [$unitId]);
        if (!$u || $u['status'] === 'VOID') {
            throw new StockException('Wadah tidak ditemukan atau sudah dibatalkan.', 422);
        }
        $new = Qty::milli($u['qty_remaining']) + $delta;
        if ($new < 0) {
            throw new StockException('Isi wadah tidak mencukupi.', 422);
        }
        if ($new > Qty::milli($u['qty_initial'])) {
            throw new StockException('Isi wadah melebihi isi awalnya.', 422);
        }
        Database::execute('UPDATE stock_units SET qty_remaining = ?, status = ? WHERE id = ?', [Qty::dec($new), $new === 0 ? 'EMPTY' : 'ACTIVE', $unitId]);
    }

    /**
     * Rencana alokasi pengurangan $qty dari satu saldo: wadah eksplisit bila diberi, selain itu FIFO (id terkecil).
     * Sisa yang tidak terlacak di wadah dialokasikan ke unit null. TIDAK menerapkan perubahan.
     * @return array<int,array{0:?int,1:int,2:int}> [unitId|null, qty, remainingBefore]
     */
    private static function plan(array $balance, int $qty, ?int $unitId): array
    {
        if ($unitId !== null) {
            $u = Database::fetchOne('SELECT id, qty_remaining, status FROM stock_units WHERE id = ? AND balance_id = ? FOR UPDATE', [$unitId, $balance['id']]);
            if (!$u || $u['status'] !== 'ACTIVE') {
                throw new StockException('Wadah tidak ditemukan pada saldo tersebut atau sudah kosong.', 422);
            }
            $rem = Qty::milli($u['qty_remaining']);
            if ($rem < $qty) {
                throw new StockException('Isi wadah tidak mencukupi (tersedia ' . Qty::fmt($rem) . ', diminta ' . Qty::fmt($qty) . ').', 422);
            }
            return [[(int)$u['id'], $qty, $rem]];
        }
        $units = Database::fetchAll("SELECT id, qty_remaining FROM stock_units WHERE balance_id = ? AND status = 'ACTIVE' AND qty_remaining > 0 ORDER BY id FOR UPDATE", [$balance['id']]);
        $out = [];
        $left = $qty;
        $tracked = 0;
        foreach ($units as $u) {
            $tracked += Qty::milli($u['qty_remaining']);
        }
        foreach ($units as $u) {
            if ($left <= 0) {
                break;
            }
            $rem = Qty::milli($u['qty_remaining']);
            $take = min($rem, $left);
            $out[] = [(int)$u['id'], $take, $rem];
            $left -= $take;
        }
        if ($left > 0) {
            if ($left > Qty::milli($balance['qty']) - $tracked) {
                throw new StockException('Stok tidak mencukupi.', 422);
            }
            $out[] = [null, $left, 0];
        }
        return $out;
    }

    private static function checkMinStock(array $material): void
    {
        if ($material['min_stock'] === null || !(int)Settings::get('low_stock_notifications', 1)) {
            return;
        }
        $total = Qty::milli(Database::fetchValue("SELECT COALESCE(SUM(qty), 0) FROM stock_balances WHERE material_id = ? AND quality_status = 'LAYAK'", [$material['id']]));
        $min = Qty::milli($material['min_stock']);
        if ($total < $min) {
            Notifier::create('STOK_MINIMUM', 'WARNING', 'Stok di bawah batas minimum: ' . $material['code'],
                $material['name'] . ': stok ' . Qty::fmt($total) . ' ' . $material['unit_code'] . ', batas minimum ' . Qty::fmt($min) . '.',
                'materials', (int)$material['id'], 'MINSTOCK:' . $material['id'] . ':' . date('Y-m-d'));
        }
    }

    // =================================================================== SALDO AWAL
    /**
     * @param array $in ['request_id','effective_date','physical_check_ref','notes','items'=>[['material_id','supplier_id'?,'warehouse_id','location_id'?,
     *                   'quality'?,'qty','container_capacity'?,'container_manual'?,'packaging_note'?],...]]
     */
    public static function postOpening(array $in, array $actor): array
    {
        return Database::transaction(function () use ($in, $actor) {
            $errors = [];
            $eff = valid_date((string)($in['effective_date'] ?? ''));
            if ($eff === '') {
                $errors[] = 'Tanggal efektif tidak valid.';
            } elseif ($eff > date('Y-m-d')) {
                $errors[] = 'Tanggal efektif saldo awal tidak boleh di masa depan.';
            }
            $items = $in['items'] ?? [];
            if (!is_array($items) || !$items) {
                $errors[] = 'Isi minimal satu baris saldo awal.';
            } elseif (count($items) > 200) {
                $errors[] = 'Maksimal 200 baris per dokumen.';
            }
            self::fail($errors);

            $rows = [];
            $seen = [];
            foreach ($items as $i => $it) {
                $n = 'Baris ' . ($i + 1) . ': ';
                $m = self::material((int)($it['material_id'] ?? 0));
                if (!(int)$m['is_active']) {
                    $errors[] = $n . 'bahan nonaktif.';
                }
                $sup = null;
                if (!empty($it['supplier_id'])) {
                    $s = Database::fetchOne('SELECT id, is_active FROM suppliers WHERE id = ?', [(int)$it['supplier_id']]);
                    if (!$s || !(int)$s['is_active']) {
                        $errors[] = $n . 'supplier tidak valid atau nonaktif.';
                    } else {
                        $sup = (int)$s['id'];
                    }
                }
                [$wh, $loc] = self::place($it['warehouse_id'] ?? 0, $it['location_id'] ?? null, $errors, $n);
                $quality = (string)($it['quality'] ?? 'LAYAK');
                if (!in_array($quality, ['LAYAK', 'RUSAK'], true)) {
                    $errors[] = $n . 'status mutu tidak valid.';
                }
                $qty = self::qtyOrError($it['qty'] ?? '', $m, $errors, $n . 'jumlah');
                $plan = ContainerPlan::build($qty, self::capacityMilli($it['container_capacity'] ?? null, $m),
                    isset($it['container_manual']) ? (string)$it['container_manual'] : null, $m['container_type_id'] !== null, (int)$m['unit_decimals']);
                foreach ($plan['errors'] as $pe) {
                    $errors[] = $n . $pe;
                }
                $key = implode('|', [$m['id'], $sup ?? 0, $wh, $loc ?? 0, $quality]);
                if (isset($seen[$key])) {
                    $errors[] = $n . 'kombinasi bahan/supplier/gudang/lokasi/mutu sama dengan baris ' . $seen[$key] . '.';
                }
                $seen[$key] = $i + 1;
                if (!$errors) {
                    $bid = self::balanceId((int)$m['id'], $sup, $wh, $loc, $quality);
                    $dup = (int)Database::fetchValue('SELECT COUNT(*) FROM opening_balance_items WHERE material_id = ? AND supplier_key = ? AND warehouse_id = ? AND location_key = ? AND quality_status = ? AND is_posted = 1',
                        [$m['id'], $sup ?? 0, $wh, $loc ?? 0, $quality]);
                    $used = (int)Database::fetchValue('SELECT COUNT(*) FROM stock_movements WHERE balance_id = ?', [$bid]);
                    if ($dup > 0 || $used > 0) {
                        $errors[] = $n . 'saldo ini sudah memiliki saldo awal atau transaksi. Gunakan penyesuaian stok untuk koreksi.';
                    }
                }
                $rows[] = ['m' => $m, 'sup' => $sup, 'wh' => $wh, 'loc' => $loc, 'q' => $quality, 'qty' => $qty, 'plan' => $plan, 'note' => $it['packaging_note'] ?? null];
            }
            self::fail($errors);

            $now = self::now();
            $docNo = DocNumber::next('OPENING', $now);
            [$adminId] = self::actor($actor);
            if ($adminId === null) {
                throw new StockException('Saldo awal hanya dapat dibuat oleh admin.', 403);
            }
            $openId = Database::insert('INSERT INTO opening_balances (doc_no, request_id, effective_date, status, physical_check_ref, notes, admin_id, posted_at) VALUES (?,?,?,\'POSTED\',?,?,?,NOW())',
                [$docNo, (string)$in['request_id'], $eff, self::cut($in['physical_check_ref'] ?? null, 150), self::cut($in['notes'] ?? null, 500), $adminId]);

            $lines = [];
            $balIds = [];
            foreach ($rows as &$r) {
                $r['bid'] = self::balanceId((int)$r['m']['id'], $r['sup'], $r['wh'], $r['loc'], $r['q']);
                $balIds[] = $r['bid'];
            }
            unset($r);
            self::lockBalances($balIds);

            foreach ($rows as $r) {
                $m = $r['m'];
                try {
                    $itemId = Database::insert('INSERT INTO opening_balance_items (opening_id, material_id, supplier_id, warehouse_id, location_id, quality_status, qty, unit_id, container_type_id, packaging_note, is_posted)
                                                VALUES (?,?,?,?,?,?,?,?,?,?,1)',
                        [$openId, $m['id'], $r['sup'], $r['wh'], $r['loc'], $r['q'], Qty::dec($r['qty']), $m['unit_id'], $m['container_type_id'], self::cut($r['note'], 255)]);
                } catch (PDOException $e) {
                    if ((string)$e->getCode() === '23000') {
                        throw new StockException('Saldo awal untuk salah satu kombinasi sudah pernah diposting. Gunakan penyesuaian stok.', 409);
                    }
                    throw $e;
                }
                $mid = self::move(['type' => 'OPENING', 'balance_id' => $r['bid'], 'qty' => $r['qty'], 'effective_date' => $eff,
                    'occurred_at' => $now->format('Y-m-d H:i:s'), 'ref_type' => 'OPENING', 'ref_id' => $openId, 'actor' => $actor, 'notes' => 'Saldo awal ' . $docNo]);
                $lines[] = ['material_code' => $m['code'], 'material_name' => $m['name'], 'unit' => $m['unit_code'], 'qty' => Qty::dec($r['qty']), 'quality' => $r['q'],
                            'containers' => count($r['plan']['units']), 'summary' => ContainerPlan::summary($r['plan'], strtolower((string)$m['container_code']))];
                foreach ($r['plan']['units'] as $seq => $uq) {
                    $uid = self::createUnit($r['bid'], (int)$m['id'], (int)$m['container_type_id'], (string)$m['container_code'], $uq, 'OPENING', $openId, $r['note'] ? self::cut($r['note'], 255) : null);
                    self::moveUnit($mid, $uid, $uq);
                    Database::execute('INSERT INTO opening_balance_containers (item_id, seq, container_type_id, qty, stock_unit_id) VALUES (?,?,?,?,?)',
                        [$itemId, $seq + 1, $m['container_type_id'], Qty::dec($uq), $uid]);
                }
            }
            Audit::log('STOCK_OPENING', 'opening_balances', $openId, 'Saldo awal ' . $docNo . ' diposting (' . count($rows) . ' baris), efektif ' . $eff);
            return ['id' => $openId, 'doc_no' => $docNo, 'items' => count($rows), 'effective_date' => $eff, 'lines' => $lines];
        });
    }

    private static function cut($v, int $max): ?string
    {
        $v = trim((string)($v ?? ''));
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    // =================================================================== PENERIMAAN
    /**
     * @param array $in ['request_id','received_at','material_id','supplier_id','qty','warehouse_id','location_id'?,'container_capacity'?,
     *                   'container_manual'?,'vehicle_no','do_no','sj_no','po_no','notes']
     */
    public static function postReceipt(array $in, array $actor): array
    {
        return Database::transaction(function () use ($in, $actor) {
            $errors = [];
            $m = self::material((int)($in['material_id'] ?? 0));
            if (!(int)$m['is_active']) {
                $errors[] = 'Bahan nonaktif.';
            }
            if ($m['container_type_id'] === null) {
                $errors[] = 'Bahan belum memiliki jenis wadah. Atur di Master Bahan (PALLET atau NICKTANNER) lebih dulu.';
            }
            $sup = Database::fetchOne('SELECT id, is_active FROM suppliers WHERE id = ?', [(int)($in['supplier_id'] ?? 0)]);
            if (!$sup || !(int)$sup['is_active']) {
                $errors[] = 'Supplier tidak valid atau nonaktif.';
            }
            [$wh, $loc] = self::place($in['warehouse_id'] ?? 0, $in['location_id'] ?? null, $errors);
            $total = self::qtyOrError($in['qty'] ?? '', $m, $errors, 'Jumlah diterima');
            $when = self::parseWhen($in['received_at'] ?? '', $errors, 'Tanggal/waktu diterima');
            if ($when && $when->getTimestamp() > time() + 300) {
                $errors[] = 'Waktu diterima tidak boleh di masa depan.';
            }
            if ($when) {
                $open = Database::fetchValue("SELECT MIN(effective_date) FROM stock_movements WHERE material_id = ? AND movement_type = 'OPENING'", [$m['id']]);
                if ($open !== null && $when->format('Y-m-d') < $open) {
                    $errors[] = 'Tanggal penerimaan lebih awal dari tanggal saldo awal bahan ini (' . fmt_date((string)$open) . ').';
                }
            }
            $plan = ContainerPlan::build($total, self::capacityMilli($in['container_capacity'] ?? null, $m),
                isset($in['container_manual']) ? (string)$in['container_manual'] : null, true, (int)$m['unit_decimals']);
            $errors = array_merge($errors, $plan['errors']);
            self::fail($errors);

            $bid = self::balanceId((int)$m['id'], (int)$sup['id'], $wh, $loc, 'LAYAK');
            self::lockBalances([$bid]);
            $no = DocNumber::next('RECEIPT', $when);
            [$adminId, $apiId] = self::actor($actor);
            $rid = Database::insert(
                'INSERT INTO receipts (receipt_no, request_id, received_at, effective_date, material_id, supplier_id, qty_total, unit_id, container_type_id, container_capacity,
                    container_count, vehicle_no, do_no, sj_no, po_no, warehouse_id, location_id, status, notes, admin_id, api_user_id, posted_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'POSTED\',?,?,?,NOW())',
                [$no, (string)$in['request_id'], $when->format('Y-m-d H:i:s'), $when->format('Y-m-d'), $m['id'], $sup['id'], Qty::dec($total), $m['unit_id'], $m['container_type_id'],
                 $plan['capacity'] !== null ? Qty::dec((int)$plan['capacity']) : null, count($plan['units']),
                 self::cut($in['vehicle_no'] ?? null, 20), self::cut($in['do_no'] ?? null, 50), self::cut($in['sj_no'] ?? null, 50), self::cut($in['po_no'] ?? null, 50),
                 $wh, $loc, self::cut($in['notes'] ?? null, 500), $adminId, $apiId]
            );
            $mid = self::move(['type' => 'RECEIPT', 'balance_id' => $bid, 'qty' => $total, 'effective_date' => $when->format('Y-m-d'),
                'occurred_at' => $when->format('Y-m-d H:i:s'), 'ref_type' => 'RECEIPT', 'ref_id' => $rid, 'actor' => $actor, 'notes' => 'Penerimaan ' . $no]);
            foreach ($plan['units'] as $seq => $uq) {
                $uid = self::createUnit($bid, (int)$m['id'], (int)$m['container_type_id'], (string)$m['container_code'], $uq, 'RECEIPT', $rid);
                self::moveUnit($mid, $uid, $uq);
                Database::execute('INSERT INTO receipt_containers (receipt_id, seq, container_type_id, qty, stock_unit_id) VALUES (?,?,?,?,?)',
                    [$rid, $seq + 1, $m['container_type_id'], Qty::dec($uq), $uid]);
            }
            Audit::log('STOCK_RECEIPT', 'receipts', $rid, 'Penerimaan ' . $no . ': ' . $m['code'] . ' ' . Qty::fmt($total) . ' ' . $m['unit_code']
                . ' (' . ContainerPlan::summary($plan, strtolower((string)$m['container_code'])) . ')');
            return ['id' => $rid, 'receipt_no' => $no, 'qty_total' => Qty::dec($total), 'container_count' => count($plan['units']),
                    'containers' => array_map(fn($q) => Qty::dec($q), $plan['units']), 'container_summary' => ContainerPlan::summary($plan, strtolower((string)$m['container_code'])), 'balance_id' => $bid];
        });
    }

    /** Batalkan penerimaan (REVERSAL). Hanya bila seluruh wadah belum disentuh. */
    public static function cancelReceipt(int $receiptId, string $reason, array $actor): array
    {
        return Database::transaction(function () use ($receiptId, $reason, $actor) {
            $reason = trim($reason);
            if (mb_strlen($reason) < 3) {
                throw new StockException('Alasan pembatalan wajib diisi.', 422, ['Alasan pembatalan wajib diisi (minimal 3 karakter).']);
            }
            $r = Database::fetchOne('SELECT * FROM receipts WHERE id = ? FOR UPDATE', [$receiptId]);
            if (!$r) {
                throw new StockException('Penerimaan tidak ditemukan.', 404);
            }
            if ($r['status'] !== 'POSTED') {
                throw new StockException('Penerimaan ini sudah dibatalkan.', 409);
            }
            $orig = Database::fetchOne("SELECT id, balance_id FROM stock_movements WHERE ref_type = 'RECEIPT' AND ref_id = ? AND movement_type = 'RECEIPT'", [$receiptId]);
            if (!$orig) {
                throw new StockException('Ledger penerimaan tidak ditemukan.', 500);
            }
            self::lockBalances([(int)$orig['balance_id']]);
            $units = Database::fetchAll('SELECT u.* FROM receipt_containers rc JOIN stock_units u ON u.id = rc.stock_unit_id WHERE rc.receipt_id = ? ORDER BY u.id FOR UPDATE', [$receiptId]);
            foreach ($units as $u) {
                if ((int)$u['balance_id'] !== (int)$orig['balance_id'] || $u['status'] !== 'ACTIVE' || Qty::milli($u['qty_remaining']) !== Qty::milli($u['qty_initial'])) {
                    throw new StockException('Penerimaan tidak dapat dibatalkan: sebagian isi sudah dipakai, dipindah, atau diubah. Gunakan penyesuaian stok.', 409);
                }
            }
            $total = Qty::milli($r['qty_total']);
            $now = self::now();
            $mid = self::move(['type' => 'REVERSAL', 'balance_id' => (int)$orig['balance_id'], 'qty' => -$total, 'effective_date' => $now->format('Y-m-d'),
                'occurred_at' => $now->format('Y-m-d H:i:s'), 'ref_type' => 'RECEIPT', 'ref_id' => $receiptId, 'reversal_of' => (int)$orig['id'],
                'actor' => $actor, 'notes' => 'Pembatalan ' . $r['receipt_no'] . ': ' . $reason]);
            foreach ($units as $u) {
                self::moveUnit($mid, (int)$u['id'], -Qty::milli($u['qty_remaining']));
                Database::execute("UPDATE stock_units SET qty_remaining = 0, status = 'VOID' WHERE id = ?", [$u['id']]);
            }
            Database::execute("UPDATE receipts SET status = 'CANCELLED', cancelled_at = NOW(), cancel_reason = ? WHERE id = ?", [mb_substr($reason, 0, 255), $receiptId]);
            Audit::log('STOCK_RECEIPT_CANCEL', 'receipts', $receiptId, 'Penerimaan ' . $r['receipt_no'] . ' dibatalkan: ' . $reason);
            return ['id' => $receiptId, 'receipt_no' => $r['receipt_no'], 'status' => 'CANCELLED'];
        });
    }

    // =================================================================== PENGELUARAN KE PRODUKSI
    /**
     * @param array $in ['request_id','material_id','items'=>[['balance_id','qty','unit_id'?],...],'production_ref'?,'notes'?]
     * Shift SELALU ditentukan server dari waktu posting.
     */
    public static function postIssue(array $in, array $actor): array
    {
        return Database::transaction(function () use ($in, $actor) {
            $errors = [];
            $m = self::material((int)($in['material_id'] ?? 0));
            if (!(int)$m['is_active']) {
                $errors[] = 'Bahan nonaktif.';
            }
            $items = $in['items'] ?? [];
            if (!is_array($items) || !$items) {
                $errors[] = 'Pilih sumber stok (supplier/gudang) yang dikeluarkan.';
            }
            $req = [];
            foreach ((array)$items as $i => $it) {
                $bid = (int)($it['balance_id'] ?? 0);
                $q = self::qtyOrError($it['qty'] ?? '', $m, $errors, 'Item ' . ($i + 1) . ': jumlah');
                if ($bid <= 0) {
                    $errors[] = 'Item ' . ($i + 1) . ': saldo sumber wajib dipilih.';
                }
                $req[] = [$bid, (isset($it['unit_id']) && $it['unit_id'] !== '' && $it['unit_id'] !== null) ? (int)$it['unit_id'] : null, $q];
            }
            self::fail($errors);

            $balances = self::lockBalances(array_column($req, 0));
            $perBal = [];
            foreach ($req as [$bid, $uid, $q]) {
                if (!isset($balances[$bid]) || (int)$balances[$bid]['material_id'] !== (int)$m['id']) {
                    $errors[] = 'Saldo #' . $bid . ' bukan milik bahan ini.';
                    continue;
                }
                if ($balances[$bid]['quality_status'] !== 'LAYAK') {
                    $errors[] = 'Saldo #' . $bid . ' berstatus RUSAK dan tidak dapat dikeluarkan ke produksi.';
                    continue;
                }
                $perBal[$bid] = ($perBal[$bid] ?? 0) + $q;
            }
            self::fail($errors);
            foreach ($perBal as $bid => $q) {
                $have = Qty::milli($balances[$bid]['qty']);
                if ($q > $have) {
                    $msg = 'Stok tidak mencukupi: tersedia ' . Qty::fmt($have) . ' ' . $m['unit_code'] . ', diminta ' . Qty::fmt($q) . ' ' . $m['unit_code'] . '.';
                    throw new StockException('Stok tidak mencukupi.', 422, [$msg], [
                        'type' => 'STOK_TIDAK_CUKUP', 'severity' => 'WARNING', 'title' => 'Pengeluaran ditolak, stok tidak cukup: ' . $m['code'],
                        'message' => $m['name'] . ': ' . $msg, 'ref_type' => 'materials', 'ref_id' => (int)$m['id'], 'dedupe' => 'NOSTOCK:' . $m['id'] . ':' . date('YmdHi'),
                    ]);
                }
            }

            $now = self::now();
            $effectiveDate = trim((string)($in['effective_date'] ?? $now->format('Y-m-d')));
            $dateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveDate);
            if (!$dateObj || $dateObj->format('Y-m-d') !== $effectiveDate) {
                throw new StockException('Tanggal transaksi tidak valid.', 422, ['Pilih tanggal dengan format YYYY-MM-DD.']);
            }
            // Simpan waktu aktual server, tetapi tanggal efektif mengikuti pilihan pengguna.
            $occurredAt = $effectiveDate . ' ' . $now->format('H:i:s');
            $shiftChoice = trim((string)($in['shift_id'] ?? 'auto'));
            if ($shiftChoice !== '' && $shiftChoice !== 'auto') {
                $shift = Database::fetchOne('SELECT id, shift_no, name, start_time, end_time FROM shifts WHERE id = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)', [(int)$shiftChoice, $effectiveDate, $effectiveDate]);
                if (!$shift) {
                    throw new StockException('Shift tidak valid untuk tanggal transaksi.', 422);
                }
            } else {
                $shift = ShiftService::resolve(new DateTimeImmutable($occurredAt));
            }
            if ($shift === null) {
                Notifier::create('SHIFT_TIDAK_TERCAKUP', 'INFO', 'Transaksi di luar cakupan shift',
                    'Pengeluaran ' . $m['code'] . ' pada ' . $occurredAt . ' tidak termasuk shift mana pun dan dicatat tanpa shift.', 'materials', (int)$m['id'], 'SHIFTGAP:' . $effectiveDate . ' ' . $now->format('H'));
            }
            $docDate = new DateTimeImmutable($effectiveDate . ' ' . $now->format('H:i:s'));
            $no = DocNumber::next('ISSUE', $docDate);
            [$adminId, $apiId] = self::actor($actor);
            $total = array_sum($perBal);
            $issueId = Database::insert(
                'INSERT INTO issues (issue_no, request_id, material_id, unit_id, qty_total, occurred_at, effective_date, shift_id, production_ref, notes, status, admin_id, api_user_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,\'POSTED\',?,?)',
                [$no, (string)$in['request_id'], $m['id'], $m['unit_id'], Qty::dec($total), $occurredAt, $effectiveDate, $shift['id'] ?? null,
                 self::cut($in['production_ref'] ?? null, 100), self::cut($in['notes'] ?? null, 500), $adminId, $apiId]
            );

            foreach ($perBal as $bid => $qSum) {
                $bal = $balances[$bid];
                $pieces = [];
                $left = $qSum;
                foreach ($req as [$rb, $ru, $rq]) {          // wadah yang dipilih eksplisit lebih dulu
                    if ($rb === $bid && $ru !== null) {
                        foreach (self::plan($bal, $rq, $ru) as $p) {
                            if ($p[0] !== null) {
                                self::unitDelta($p[0], -$p[1]);
                            }
                            $pieces[] = $p;
                        }
                        $left -= $rq;
                    }
                }
                if ($left > 0) {                              // sisanya FIFO
                    foreach (self::plan(self::freshBalance($bid), $left, null) as $p) {
                        if ($p[0] !== null) {
                            self::unitDelta($p[0], -$p[1]);
                        }
                        $pieces[] = $p;
                    }
                }
                $mid = self::move(['type' => 'ISSUE', 'balance_id' => $bid, 'qty' => -$qSum, 'effective_date' => $effectiveDate,
                    'occurred_at' => $occurredAt, 'shift_id' => $shift['id'] ?? null, 'ref_type' => 'ISSUE', 'ref_id' => $issueId,
                    'actor' => $actor, 'notes' => 'Pengeluaran ' . $no]);
                $perUnit = [];
                foreach ($pieces as $p) {
                    Database::execute('INSERT INTO issue_items (issue_id, balance_id, stock_unit_id, qty, movement_id) VALUES (?,?,?,?,?)', [$issueId, $bid, $p[0], Qty::dec($p[1]), $mid]);
                    if ($p[0] !== null) {
                        $perUnit[$p[0]] = ($perUnit[$p[0]] ?? 0) + $p[1];
                    }
                }
                foreach ($perUnit as $uid => $uq) {
                    self::moveUnit($mid, (int)$uid, -$uq);
                }
            }
            self::checkMinStock($m);
            Audit::log('STOCK_ISSUE', 'issues', $issueId, 'Pengeluaran ' . $no . ': ' . $m['code'] . ' ' . Qty::fmt($total) . ' ' . $m['unit_code'] . ' (' . ($shift['name'] ?? 'tanpa shift') . ')');
            $after = [];
            foreach (array_keys($perBal) as $bid) {
                $after[] = ['balance_id' => $bid, 'qty' => Database::fetchValue('SELECT qty FROM stock_balances WHERE id = ?', [$bid])];
            }
            return ['id' => $issueId, 'issue_no' => $no, 'shift' => $shift ? $shift['name'] : null, 'qty_total' => Qty::dec($total), 'balances' => $after];
        });
    }

    private static function freshBalance(int $id): array
    {
        return Database::fetchOne('SELECT * FROM stock_balances WHERE id = ? FOR UPDATE', [$id]) ?? [];
    }

    /** Batalkan pengeluaran: stok dan wadah dikembalikan ke saldo/wadah asal lewat REVERSAL. */
    public static function reverseIssue(int $issueId, string $reason, array $actor): array
    {
        return Database::transaction(function () use ($issueId, $reason, $actor) {
            $reason = trim($reason);
            if (mb_strlen($reason) < 3) {
                throw new StockException('Alasan pembatalan wajib diisi.', 422, ['Alasan pembatalan wajib diisi (minimal 3 karakter).']);
            }
            $is = Database::fetchOne('SELECT * FROM issues WHERE id = ? FOR UPDATE', [$issueId]);
            if (!$is) {
                throw new StockException('Pengeluaran tidak ditemukan.', 404);
            }
            if ($is['status'] !== 'POSTED') {
                throw new StockException('Pengeluaran ini sudah dibatalkan.', 409);
            }
            $items = Database::fetchAll('SELECT * FROM issue_items WHERE issue_id = ? ORDER BY balance_id, id', [$issueId]);
            self::lockBalances(array_column($items, 'balance_id'));
            $byMove = [];
            foreach ($items as $it) {
                $byMove[(int)$it['movement_id']][] = $it;
            }
            $now = self::now();
            foreach ($byMove as $origMid => $its) {
                $sum = 0;
                foreach ($its as $it) {
                    $sum += Qty::milli($it['qty']);
                }
                $mid = self::move(['type' => 'REVERSAL', 'balance_id' => (int)$its[0]['balance_id'], 'qty' => $sum, 'effective_date' => $now->format('Y-m-d'),
                    'occurred_at' => $now->format('Y-m-d H:i:s'), 'shift_id' => $is['shift_id'], 'ref_type' => 'ISSUE', 'ref_id' => $issueId,
                    'reversal_of' => $origMid, 'actor' => $actor, 'notes' => 'Pembatalan ' . $is['issue_no'] . ': ' . $reason]);
                $perUnit = [];
                foreach ($its as $it) {
                    if ($it['stock_unit_id'] !== null) {
                        self::unitDelta((int)$it['stock_unit_id'], Qty::milli($it['qty']));
                        $perUnit[(int)$it['stock_unit_id']] = ($perUnit[(int)$it['stock_unit_id']] ?? 0) + Qty::milli($it['qty']);
                    }
                }
                foreach ($perUnit as $uid => $uq) {
                    self::moveUnit($mid, $uid, $uq);
                }
            }
            Database::execute("UPDATE issues SET status = 'REVERSED', reversed_at = NOW(), reverse_reason = ? WHERE id = ?", [mb_substr($reason, 0, 255), $issueId]);
            Audit::log('STOCK_ISSUE_REVERSE', 'issues', $issueId, 'Pengeluaran ' . $is['issue_no'] . ' dibatalkan: ' . $reason);
            return ['id' => $issueId, 'issue_no' => $is['issue_no'], 'status' => 'REVERSED'];
        });
    }

    // =================================================================== TRANSFER & SISA PRODUKSI
    /**
     * INTERNAL: pindah antar gudang/lokasi. items = [['balance_id','qty','unit_id'?]].
     * RETURN_PRODUCTION: sisa produksi kembali; wajib source_issue_id; items = [['supplier_id'?,'qty','container_capacity'?,'container_manual'?]].
     * @param array $in ['request_id','type','material_id','to_warehouse_id','to_location_id'?,'items','source_issue_id'?,'production_ref'?,'notes'?]
     */
    public static function postTransfer(array $in, array $actor): array
    {
        return Database::transaction(function () use ($in, $actor) {
            $errors = [];
            $type = (string)($in['type'] ?? 'INTERNAL');
            if (!in_array($type, ['INTERNAL', 'RETURN_PRODUCTION'], true)) {
                throw new StockException('Jenis transfer tidak valid.', 422);
            }
            $m = self::material((int)($in['material_id'] ?? 0));
            if (!(int)$m['is_active']) {
                $errors[] = 'Bahan nonaktif.';
            }
            [$toWh, $toLoc] = self::place($in['to_warehouse_id'] ?? 0, $in['to_location_id'] ?? null, $errors, 'Tujuan: ');
            $items = $in['items'] ?? [];
            if (!is_array($items) || !$items) {
                $errors[] = 'Isi minimal satu baris transfer.';
            }
            self::fail($errors);
            $now = self::now();
            $no = DocNumber::next('TRANSFER', $now);
            [$adminId, $apiId] = self::actor($actor);

            if ($type === 'RETURN_PRODUCTION') {
                return self::postReturn($in, $actor, $m, $toWh, $toLoc, $items, $no, $now, $adminId, $apiId);
            }

            // ---------- INTERNAL ----------
            $req = [];
            foreach ($items as $i => $it) {
                $bid = (int)($it['balance_id'] ?? 0);
                $q = self::qtyOrError($it['qty'] ?? '', $m, $errors, 'Item ' . ($i + 1) . ': jumlah');
                if ($bid <= 0) {
                    $errors[] = 'Item ' . ($i + 1) . ': saldo asal wajib dipilih.';
                }
                $req[] = [$bid, (isset($it['unit_id']) && $it['unit_id'] !== '' && $it['unit_id'] !== null) ? (int)$it['unit_id'] : null, $q];
            }
            self::fail($errors);
            $src = Database::fetchAll('SELECT * FROM stock_balances WHERE id IN (' . implode(',', array_fill(0, count($req), '?')) . ')', array_column($req, 0));
            $srcById = [];
            foreach ($src as $s) {
                $srcById[(int)$s['id']] = $s;
            }
            $destOf = [];
            foreach ($req as [$bid, , ]) {
                $s = $srcById[$bid] ?? null;
                if (!$s || (int)$s['material_id'] !== (int)$m['id']) {
                    $errors[] = 'Saldo #' . $bid . ' bukan milik bahan ini.';
                    continue;
                }
                if ((int)$s['warehouse_id'] === $toWh && (int)($s['location_id'] ?? 0) === (int)($toLoc ?? 0)) {
                    $errors[] = 'Tujuan transfer sama dengan lokasi asal (saldo #' . $bid . ').';
                    continue;
                }
                $destOf[$bid] = self::balanceId((int)$m['id'], $s['supplier_id'] !== null ? (int)$s['supplier_id'] : null, $toWh, $toLoc, (string)$s['quality_status']);
            }
            self::fail($errors);
            $locked = self::lockBalances(array_merge(array_keys($destOf), array_values($destOf)));
            $perBal = [];
            foreach ($req as [$bid, , $q]) {
                $perBal[$bid] = ($perBal[$bid] ?? 0) + $q;
            }
            foreach ($perBal as $bid => $q) {
                if ($q > Qty::milli($locked[$bid]['qty'])) {
                    throw new StockException('Stok tidak mencukupi.', 422, ['Saldo #' . $bid . ': tersedia ' . Qty::fmt(Qty::milli($locked[$bid]['qty'])) . ', diminta ' . Qty::fmt($q) . '.']);
                }
            }
            $total = array_sum($perBal);
            $tid = Database::insert(
                'INSERT INTO transfers (transfer_no, request_id, transfer_type, material_id, unit_id, to_warehouse_id, to_location_id, qty_total, occurred_at, effective_date, production_ref, notes, status, admin_id, api_user_id, posted_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,\'POSTED\',?,?,NOW())',
                [$no, (string)$in['request_id'], 'INTERNAL', $m['id'], $m['unit_id'], $toWh, $toLoc, Qty::dec($total), $now->format('Y-m-d H:i:s'), $now->format('Y-m-d'),
                 self::cut($in['production_ref'] ?? null, 100), self::cut($in['notes'] ?? null, 500), $adminId, $apiId]
            );
            foreach ($perBal as $bid => $qSum) {
                $dest = $destOf[$bid];
                $pieces = [];
                $left = $qSum;
                foreach ($req as [$rb, $ru, $rq]) {
                    if ($rb === $bid && $ru !== null) {
                        foreach (self::plan(self::freshBalance($bid), $rq, $ru) as $p) {
                            self::applyTransferPiece($p, $dest, $tid, $m);
                            $pieces[] = $p;
                        }
                        $left -= $rq;
                    }
                }
                if ($left > 0) {
                    foreach (self::plan(self::freshBalance($bid), $left, null) as $p) {
                        self::applyTransferPiece($p, $dest, $tid, $m);
                        $pieces[] = $p;
                    }
                }
                $common = ['effective_date' => $now->format('Y-m-d'), 'occurred_at' => $now->format('Y-m-d H:i:s'), 'ref_type' => 'TRANSFER', 'ref_id' => $tid, 'actor' => $actor, 'notes' => 'Transfer ' . $no];
                $outMid = self::move($common + ['type' => 'TRANSFER_OUT', 'balance_id' => $bid, 'qty' => -$qSum]);
                $inMid  = self::move($common + ['type' => 'TRANSFER_IN', 'balance_id' => $dest, 'qty' => $qSum]);
                foreach ($pieces as $p) {
                    $newUnit = $p[3] ?? null;   // wadah di tujuan (sama bila dipindah utuh, baru bila dipecah)
                    if ($p[0] !== null) {
                        self::moveUnit($outMid, (int)$p[0], -$p[1]);
                        self::moveUnit($inMid, (int)$newUnit, $p[1]);
                    }
                    Database::execute('INSERT INTO transfer_items (transfer_id, from_balance_id, to_balance_id, stock_unit_id, qty, out_movement_id, in_movement_id) VALUES (?,?,?,?,?,?,?)',
                        [$tid, $bid, $dest, $newUnit, Qty::dec($p[1]), $outMid, $inMid]);
                }
            }
            Audit::log('STOCK_TRANSFER', 'transfers', $tid, 'Transfer ' . $no . ': ' . $m['code'] . ' ' . Qty::fmt($total) . ' ' . $m['unit_code']);
            return ['id' => $tid, 'transfer_no' => $no, 'qty_total' => Qty::dec($total)];
        });
    }

    /** Terapkan satu potongan transfer: wadah dipindah UTUH dengan QR yang sama. Wadah tidak pernah dipecah menjadi QR baru. Mengisi $p[3] = id wadah di tujuan. */
    private static function applyTransferPiece(array &$p, int $destBalanceId, int $transferId, array $m): void
    {
        [$unitId, $take, $remBefore] = $p;
        if ($unitId === null) {
            return;
        }
        if ($take !== $remBefore) {
            $lbl = (string)Database::fetchValue('SELECT COALESCE(label, qr_code) FROM stock_units WHERE id = ?', [$unitId]);
            throw new StockException('Wadah tidak dapat dipecah saat transfer.', 422, ['Wadah ' . $lbl . ' berisi ' . Qty::fmt($remBefore) . ' ' . $m['unit_code'] . ', diminta ' . Qty::fmt($take) . '. '
                . 'Transfer memindahkan wadah utuh dengan QR yang sama (tidak membuat QR baru): isi jumlah sama dengan isi wadah, atau pilih wadah lain.']);
        }
        Database::execute('UPDATE stock_units SET balance_id = ? WHERE id = ?', [$destBalanceId, $unitId]);   // QR sama, hanya lokasi/saldo berpindah
        $p[3] = $unitId;
    }

    private static function postReturn(array $in, array $actor, array $m, int $toWh, ?int $toLoc, array $items, string $no, DateTimeImmutable $now, ?int $adminId, ?int $apiId): array
    {
        $errors = [];
        $issueId = (int)($in['source_issue_id'] ?? 0);
        $issue = $issueId > 0 ? Database::fetchOne('SELECT * FROM issues WHERE id = ? FOR UPDATE', [$issueId]) : null;
        if (!$issue || $issue['status'] !== 'POSTED' || (int)$issue['material_id'] !== (int)$m['id']) {
            throw new StockException('Pengembalian sisa produksi wajib merujuk pengeluaran yang valid untuk bahan yang sama.', 422,
                ['Pilih transaksi pengeluaran asal (belum dibatalkan, bahan sama).']);
        }
        $issueSup = array_map(fn($r) => $r['supplier_id'] === null ? null : (int)$r['supplier_id'], Database::fetchAll(
            'SELECT DISTINCT b.supplier_id FROM issue_items ii JOIN stock_balances b ON b.id = ii.balance_id WHERE ii.issue_id = ?', [$issueId]));
        // Dikeluarkan per wadah (QR) pada pengeluaran asal, dan yang sudah dikembalikan sebelumnya.
        $issuedBy = []; $returnedBy = [];
        foreach (Database::fetchAll('SELECT ii.stock_unit_id AS uid, SUM(ii.qty) AS q FROM issue_items ii WHERE ii.issue_id = ? GROUP BY ii.stock_unit_id', [$issueId]) as $r) {
            $issuedBy[(int)($r['uid'] ?? 0)] = Qty::milli($r['q']);
        }
        foreach (Database::fetchAll("SELECT ti.stock_unit_id AS uid, SUM(ti.qty) AS q FROM transfer_items ti JOIN transfers t ON t.id = ti.transfer_id
                WHERE t.source_issue_id = ? AND t.transfer_type = 'RETURN_PRODUCTION' AND t.status = 'POSTED' GROUP BY ti.stock_unit_id", [$issueId]) as $r) {
            $returnedBy[(int)($r['uid'] ?? 0)] = Qty::milli($r['q']);
        }
        $rows = [];
        $total = 0;
        $takenNow = [];
        foreach ($items as $i => $it) {
            $n = 'Item ' . ($i + 1) . ': ';
            $q = self::qtyOrError($it['qty'] ?? '', $m, $errors, $n . 'jumlah');
            $uid = (isset($it['unit_id']) && $it['unit_id'] !== '' && $it['unit_id'] !== null) ? (int)$it['unit_id'] : 0;
            $room = ($issuedBy[$uid] ?? 0) - ($returnedBy[$uid] ?? 0) - ($takenNow[$uid] ?? 0);
            if ($uid > 0 && !isset($issuedBy[$uid])) {
                $errors[] = $n . 'wadah (QR) ini tidak termasuk dalam pengeluaran asal. Scan QR wadah yang dikeluarkan ke produksi.';
            } elseif ($uid === 0 && !isset($issuedBy[0])) {
                $errors[] = $n . 'scan QR wadah yang dikeluarkan ke produksi; sisa produksi dicatat kembali ke QR yang sama (tidak membuat QR baru).';
            } elseif ($q > $room) {
                $errors[] = $n . 'jumlah kembali ' . Qty::fmt($q) . ' melebihi yang masih dapat dikembalikan ke ' . ($uid > 0 ? 'wadah ini' : 'bagian tanpa QR') . ' (' . Qty::fmt(max(0, $room)) . ').';
            }
            $takenNow[$uid] = ($takenNow[$uid] ?? 0) + $q;
            $sup = null; $unit = null;
            if ($uid > 0) {
                $unit = Database::fetchOne('SELECT su.id, su.status, su.qty_remaining, su.balance_id, b.supplier_id FROM stock_units su JOIN stock_balances b ON b.id = su.balance_id WHERE su.id = ? AND su.material_id = ?', [$uid, $m['id']]);
                if (!$unit || $unit['status'] === 'VOID') { $errors[] = $n . 'wadah tidak ditemukan atau sudah dibatalkan.'; }
                else { $sup = $unit['supplier_id'] !== null ? (int)$unit['supplier_id'] : null; }
            } else {
                $sup = !empty($it['supplier_id']) ? (int)$it['supplier_id'] : null;
                if ($sup === null) {
                    if (count($issueSup) === 1) { $sup = $issueSup[0]; }
                    else { $errors[] = $n . 'pengeluaran asal memakai lebih dari satu supplier; pilih supplier asal stok.'; }
                } elseif (!in_array($sup, $issueSup, true)) {
                    $errors[] = $n . 'supplier bukan salah satu sumber pengeluaran asal.';
                }
            }
            $rows[] = [$sup, $q, $uid, $unit];
            $total += $q;
        }
        self::fail($errors);
        $already = Qty::milli(Database::fetchValue("SELECT COALESCE(SUM(qty_total), 0) FROM transfers WHERE source_issue_id = ? AND transfer_type = 'RETURN_PRODUCTION' AND status = 'POSTED'", [$issueId]));
        $issued = Qty::milli($issue['qty_total']);
        if ($already + $total > $issued) {
            throw new StockException('Pengembalian melebihi jumlah yang dikeluarkan.', 422,
                ['Dikeluarkan ' . Qty::fmt($issued) . ', sudah dikembalikan ' . Qty::fmt($already) . ', diminta ' . Qty::fmt($total) . '.']);
        }
        $dests = [];
        foreach ($rows as [$sup, , ]) {
            $dests[] = self::balanceId((int)$m['id'], $sup, $toWh, $toLoc, 'LAYAK');
        }
        // Wadah yang masih berisi sisa di lokasi lain tidak boleh dipindah diam-diam: isinya tidak ikut tercatat.
        foreach ($rows as $k => [, , $uid, $unit]) {
            if ($unit && Qty::milli($unit['qty_remaining']) > 0 && (int)$unit['balance_id'] !== $dests[$k]) {
                throw new StockException('Tujuan tidak sesuai lokasi wadah.', 422, ['Wadah ' . $uid . ' masih berisi stok di gudang/lokasi lain. Kembalikan ke gudang/lokasi tempat wadah itu berada, lalu pindahkan lewat Transfer Internal bila perlu.']);
            }
        }
        $tid = Database::insert(
            'INSERT INTO transfers (transfer_no, request_id, transfer_type, material_id, unit_id, to_warehouse_id, to_location_id, qty_total, occurred_at, effective_date, source_issue_id, production_ref, notes, status, admin_id, api_user_id, posted_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,\'POSTED\',?,?,NOW())',
            [$no, (string)$in['request_id'], 'RETURN_PRODUCTION', $m['id'], $m['unit_id'], $toWh, $toLoc, Qty::dec($total), $now->format('Y-m-d H:i:s'), $now->format('Y-m-d'),
             $issueId, self::cut($in['production_ref'] ?? $issue['production_ref'], 100), self::cut($in['notes'] ?? null, 500), $adminId, $apiId]
        );
        self::lockBalances($dests);
        foreach ($rows as $k => [$sup, $q, $uid, $unit]) {
            $dest = $dests[$k];
            $mid = self::move(['type' => 'RETURN_PRODUCTION', 'balance_id' => $dest, 'qty' => $q, 'effective_date' => $now->format('Y-m-d'),
                'occurred_at' => $now->format('Y-m-d H:i:s'), 'ref_type' => 'TRANSFER', 'ref_id' => $tid, 'actor' => $actor, 'notes' => 'Sisa produksi ' . $no . ' dari ' . $issue['issue_no']]);
            if ($uid > 0) {
                // QR yang sama: isi wadah bertambah kembali (wadah kosong menjadi aktif lagi). Tidak ada QR baru.
                if ((int)$unit['balance_id'] !== $dest) { Database::execute('UPDATE stock_units SET balance_id = ? WHERE id = ?', [$dest, $uid]); }
                self::unitDelta($uid, $q);
                self::moveUnit($mid, $uid, $q);
            }
            Database::execute('INSERT INTO transfer_items (transfer_id, from_balance_id, to_balance_id, stock_unit_id, qty, in_movement_id) VALUES (?,?,?,?,?,?)', [$tid, null, $dest, $uid > 0 ? $uid : null, Qty::dec($q), $mid]);
        }
        Audit::log('STOCK_RETURN_PRODUCTION', 'transfers', $tid, 'Sisa produksi ' . $no . ' dari ' . $issue['issue_no'] . ': ' . $m['code'] . ' ' . Qty::fmt($total) . ' ' . $m['unit_code']);
        return ['id' => $tid, 'transfer_no' => $no, 'qty_total' => Qty::dec($total)];
    }

    // =================================================================== PENYESUAIAN
    /** Tulis dokumen + ledger penyesuaian. Wadah sudah diubah pemanggil; $pieces = [[unitId|null, qtySigned],...]. */
    private static function writeAdjustment(array $bal, int $delta, string $reasonType, string $reason, ?string $refType, ?int $refId, array $pieces, array $actor,
                                            DateTimeImmutable $now, ?string $requestId = null, ?int $approvedBy = null): array
    {
        [$adminId, $apiId] = self::actor($actor);
        $no = DocNumber::next('ADJUST', $now);
        $aid = Database::insert(
            'INSERT INTO stock_adjustments (adj_no, request_id, reason_type, balance_id, qty_delta, reason, effective_date, occurred_at, ref_type, ref_id, status, admin_id, api_user_id, approved_by_admin_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,\'POSTED\',?,?,?)',
            [$no, $requestId ?? ('AUTO-' . bin2hex(random_bytes(12))), $reasonType, $bal['id'], Qty::dec($delta), mb_substr($reason, 0, 500), $now->format('Y-m-d'),
             $now->format('Y-m-d H:i:s'), $refType, $refId, $adminId, $apiId, $approvedBy]
        );
        $mid = self::move(['type' => 'ADJUSTMENT', 'balance_id' => (int)$bal['id'], 'qty' => $delta, 'effective_date' => $now->format('Y-m-d'),
            'occurred_at' => $now->format('Y-m-d H:i:s'), 'ref_type' => $reasonType === 'OPNAME' ? 'OPNAME' : 'ADJUSTMENT', 'ref_id' => $reasonType === 'OPNAME' && $refId ? $refId : $aid,
            'actor' => $actor, 'notes' => $no . ': ' . $reason]);
        foreach ($pieces as [$uid, $q]) {
            if ($uid !== null) {
                self::moveUnit($mid, (int)$uid, (int)$q);
            }
        }
        Database::execute('UPDATE stock_adjustments SET movement_id = ? WHERE id = ?', [$mid, $aid]);
        return ['id' => $aid, 'adj_no' => $no, 'movement_id' => $mid];
    }

    /**
     * Penyesuaian stok pada satu saldo. Wajib alasan. Negatif: mengurangi wadah (FIFO atau unit_id). Positif: membuat wadah baru bila bahan melacak wadah.
     * @param array $in ['request_id','balance_id','delta' (bertanda),'reason_type','reason','unit_id'?,'ref_type'?,'ref_id'?,'approved_by_admin_id'?]
     */
    public static function postAdjustment(array $in, array $actor): array
    {
        return Database::transaction(function () use ($in, $actor) {
            $errors = [];
            $reason = trim((string)($in['reason'] ?? ''));
            if (mb_strlen($reason) < 3) {
                $errors[] = 'Alasan penyesuaian wajib diisi (minimal 3 karakter).';
            }
            $rt = (string)($in['reason_type'] ?? 'KOREKSI');
            if (!in_array($rt, ['OPNAME', 'KOREKSI', 'SELISIH_REPACKING', 'LAINNYA'], true)) {
                $errors[] = 'Jenis penyesuaian tidak valid.';
            }
            $bid = (int)($in['balance_id'] ?? 0);
            $bals = self::lockBalances([$bid]);
            if (!isset($bals[$bid])) {
                throw new StockException('Saldo tidak ditemukan.', 404);
            }
            $bal = $bals[$bid];
            $m = self::material((int)$bal['material_id']);
            try {
                $delta = Qty::milli($in['delta'] ?? '');
            } catch (InvalidArgumentException $e) {
                $delta = 0;
                $errors[] = $e->getMessage();
            }
            if ($delta === 0) {
                $errors[] = 'Selisih tidak boleh 0.';
            } elseif (!Qty::scaleOk(abs($delta), (int)$m['unit_decimals'])) {
                $errors[] = 'Selisih melebihi jumlah desimal yang diizinkan satuan ' . $m['unit_code'] . '.';
            }
            self::fail($errors);
            $now = self::now();
            $pieces = [];
            if ($delta < 0) {
                if (-$delta > Qty::milli($bal['qty'])) {
                    throw new StockException('Stok tidak mencukupi.', 422, ['Penyesuaian -' . Qty::fmt(-$delta) . ' melebihi saldo ' . Qty::fmt(Qty::milli($bal['qty'])) . '.']);
                }
                foreach (self::plan($bal, -$delta, !empty($in['unit_id']) ? (int)$in['unit_id'] : null) as $p) {
                    if ($p[0] !== null) {
                        self::unitDelta($p[0], -$p[1]);
                        $pieces[] = [$p[0], -$p[1]];
                    }
                }
            }
            $res = self::writeAdjustment($bal, $delta, $rt, $reason, $in['ref_type'] ?? null, isset($in['ref_id']) ? (int)$in['ref_id'] : null, $pieces, $actor, $now,
                (string)($in['request_id'] ?? ''), isset($in['approved_by_admin_id']) ? (int)$in['approved_by_admin_id'] : null);
            if ($delta > 0 && $m['container_type_id'] !== null) {   // surplus: wadah baru agar rincian wadah tetap sama dengan saldo
                $uid = self::createUnit($bid, (int)$m['id'], (int)$m['container_type_id'], (string)$m['container_code'], $delta, 'ADJUSTMENT', (int)$res['id'], 'Selisih lebih: ' . mb_substr($reason, 0, 150));
                self::moveUnit((int)$res['movement_id'], $uid, $delta);
            }
            Audit::log('STOCK_ADJUSTMENT', 'stock_adjustments', (int)$res['id'], $res['adj_no'] . ': ' . $m['code'] . ' ' . ($delta > 0 ? '+' : '') . Qty::fmt($delta) . ' ' . $m['unit_code'] . ' — ' . $reason);
            return ['id' => $res['id'], 'adj_no' => $res['adj_no'], 'balance_id' => $bid, 'qty' => Database::fetchValue('SELECT qty FROM stock_balances WHERE id = ?', [$bid])];
        });
    }

    // =================================================================== REPACKING
    /**
     * Memindahkan jumlah layak antar status mutu (mis. RUSAK -> LAYAK). Tidak menciptakan stok: selisih (qty_before - good - remaining_bad)
     * dicatat sebagai penyesuaian bernegatif dengan alasan.
     * @param array $in ['request_id','material_id','supplier_id'?,'warehouse_id','location_id'?,'source_quality','target_quality','qty_before','qty_good',
     *                   'qty_remaining_bad'?,'loss_reason'?,'notes'?]
     */
    public static function postRepacking(array $in, array $actor): array
    {
        return Database::transaction(function () use ($in, $actor) {
            $errors = [];
            $m = self::material((int)($in['material_id'] ?? 0));
            $srcQ = (string)($in['source_quality'] ?? 'RUSAK');
            $dstQ = (string)($in['target_quality'] ?? 'LAYAK');
            if (!in_array($srcQ, ['LAYAK', 'RUSAK'], true) || !in_array($dstQ, ['LAYAK', 'RUSAK'], true) || $srcQ === $dstQ) {
                $errors[] = 'Status mutu asal dan tujuan harus berbeda (LAYAK/RUSAK).';
            }
            if (!empty($in['conversion_factor'])) {
                $errors[] = 'Perubahan satuan pada repacking belum didukung.';
            }
            $sup = !empty($in['supplier_id']) ? (int)$in['supplier_id'] : null;
            [$wh, $loc] = self::place($in['warehouse_id'] ?? 0, $in['location_id'] ?? null, $errors);
            $before = self::qtyOrError($in['qty_before'] ?? '', $m, $errors, 'Jumlah sebelum proses');
            $good = 0;
            $bad = 0;
            try {
                $good = Qty::milli($in['qty_good'] ?? '0');
                $bad = Qty::milli($in['qty_remaining_bad'] ?? '0');
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
            foreach ([['good', $good, 'Jumlah layak pakai'], ['bad', $bad, 'Jumlah rusak/sisa']] as [, $v, $lbl]) {
                if ($v < 0 || !Qty::scaleOk($v, (int)$m['unit_decimals'])) {
                    $errors[] = $lbl . ' tidak valid.';
                }
            }
            $loss = $before - $good - $bad;
            $lossReason = trim((string)($in['loss_reason'] ?? ''));
            if ($loss < 0) {
                $errors[] = 'Hasil (layak + rusak) melebihi jumlah sebelum proses. Repacking tidak boleh menciptakan stok baru.';
            } elseif ($loss > 0 && mb_strlen($lossReason) < 3) {
                $errors[] = 'Ada selisih ' . Qty::fmt($loss) . ' ' . $m['unit_code'] . ': alasan selisih wajib diisi.';
            }
            self::fail($errors);

            $srcId = Database::fetchValue('SELECT id FROM stock_balances WHERE material_id = ? AND supplier_key = ? AND warehouse_id = ? AND location_key = ? AND quality_status = ?',
                [$m['id'], $sup ?? 0, $wh, $loc ?? 0, $srcQ]);
            if ($srcId === null) {
                throw new StockException('Tidak ada stok ' . $srcQ . ' pada kombinasi tersebut.', 422, ['Tidak ada stok ' . $srcQ . ' untuk bahan/supplier/gudang/lokasi yang dipilih.']);
            }
            $dstId = self::balanceId((int)$m['id'], $sup, $wh, $loc, $dstQ);
            $locked = self::lockBalances([(int)$srcId, $dstId]);
            $srcBal = $locked[(int)$srcId];
            if ($before > Qty::milli($srcBal['qty'])) {
                throw new StockException('Stok tidak mencukupi.', 422, ['Stok ' . $srcQ . ' tersedia ' . Qty::fmt(Qty::milli($srcBal['qty'])) . ', jumlah sebelum proses ' . Qty::fmt($before) . '.']);
            }
            $now = self::now();
            $no = DocNumber::next('REPACK', $now);
            [$adminId, $apiId] = self::actor($actor);
            $rid = Database::insert(
                'INSERT INTO repackings (repack_no, request_id, material_id, supplier_id, warehouse_id, location_id, source_quality, target_quality, unit_id, qty_before, qty_good, qty_remaining_bad,
                    loss_reason, occurred_at, effective_date, notes, status, admin_id, api_user_id, posted_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'POSTED\',?,?,NOW())',
                [$no, (string)$in['request_id'], $m['id'], $sup, $wh, $loc, $srcQ, $dstQ, $m['unit_id'], Qty::dec($before), Qty::dec($good), Qty::dec($bad),
                 $loss > 0 ? mb_substr($lossReason, 0, 255) : null, $now->format('Y-m-d H:i:s'), $now->format('Y-m-d'), self::cut($in['notes'] ?? null, 500), $adminId, $apiId]
            );
            // Repacking hanya memproses PALLET/WADAH yang di-scan (unit_id); tidak pernah memilih wadah acak.
            // Potongan wadah dari saldo asal untuk (good + loss); bagian "remaining_bad" tetap di wadah/saldo asal.
            $unitId = !empty($in['unit_id']) ? (int)$in['unit_id'] : 0;
            if ($unitId > 0) {
                $u = Database::fetchOne('SELECT id, label, qr_code, status, qty_remaining, balance_id FROM stock_units WHERE id = ? FOR UPDATE', [$unitId]);
                if (!$u || (int)$u['balance_id'] !== (int)$srcId || $u['status'] !== 'ACTIVE' || Qty::milli($u['qty_remaining']) <= 0) {
                    throw new StockException('Wadah tidak dapat di-repacking.', 422, ['QR wadah tidak berada di saldo sumber (bahan/supplier/gudang/lokasi/mutu) yang dipilih, atau wadah sudah kosong.']);
                }
                $remU = Qty::milli($u['qty_remaining']);
                if ($before > $remU) {
                    throw new StockException('Jumlah melebihi isi wadah.', 422, ['Wadah ' . ($u['label'] ?: $u['qr_code']) . ' berisi ' . Qty::fmt($remU) . ' ' . $m['unit_code'] . ', jumlah sebelum proses ' . Qty::fmt($before) . '.']);
                }
                $pieces = $good + $loss > 0 ? [[$unitId, $good + $loss, $remU]] : [];
            } else {
                $tracked = (int)Database::fetchValue("SELECT COUNT(*) FROM stock_units WHERE balance_id = ? AND status = 'ACTIVE' AND qty_remaining > 0", [$srcId]);
                if ($tracked > 0) {
                    throw new StockException('Scan QR pallet/wadah yang di-repacking.', 422, ['Saldo sumber berisi wadah ber-QR. Scan QR pallet yang di-repacking; sistem tidak memilih wadah secara acak.']);
                }
                $pieces = [];
            }
            $goodLeft = $good;
            $common = ['effective_date' => $now->format('Y-m-d'), 'occurred_at' => $now->format('Y-m-d H:i:s'), 'ref_type' => 'REPACKING', 'ref_id' => $rid, 'actor' => $actor, 'notes' => 'Repacking ' . $no];
            $outMid = $inMid = null;
            if ($good > 0) {
                $outMid = self::move($common + ['type' => 'REPACK_OUT', 'balance_id' => (int)$srcId, 'qty' => -$good]);
                $inMid  = self::move($common + ['type' => 'REPACK_IN', 'balance_id' => $dstId, 'qty' => $good]);
            }
            $adjPieces = [];
            foreach ($pieces as [$uid, $q, $rem]) {
                $g = min($q, $goodLeft);
                $goodLeft -= $g;
                $l = $q - $g;
                if ($uid === null) { continue; }   // bagian tanpa wadah: hanya saldo
                // Repacking TIDAK membuat QR baru. Bila seluruh isi wadah diproses, wadah yang sama pindah ke saldo tujuan (isi = bagian layak).
                // Bila hanya sebagian isi wadah, wadah tetap di saldo asal dengan sisa isinya; bagian layak dicatat sebagai saldo tanpa QR.
                $whole = ($q === $rem);
                if ($l > 0) {
                    self::unitDelta((int)$uid, -$l);
                    $adjPieces[] = [$uid, -$l];
                    Database::execute('INSERT INTO repacking_links (repacking_id, from_stock_unit_id, qty_before, to_stock_unit_id, qty_after) VALUES (?,?,?,?,?)', [$rid, $uid, Qty::dec($l), null, '0.000']);
                }
                if ($g > 0) {
                    if ($whole) {
                        Database::execute('UPDATE stock_units SET balance_id = ? WHERE id = ?', [$dstId, $uid]);
                        self::moveUnit($outMid, (int)$uid, -$g);
                        self::moveUnit($inMid, (int)$uid, $g);
                        $to = $uid;
                    } else {
                        self::unitDelta((int)$uid, -$g);
                        self::moveUnit($outMid, (int)$uid, -$g);
                        $to = null;
                    }
                    Database::execute('INSERT INTO repacking_links (repacking_id, from_stock_unit_id, qty_before, to_stock_unit_id, qty_after) VALUES (?,?,?,?,?)', [$rid, $uid, Qty::dec($g), $to, Qty::dec($g)]);
                }
            }
            if ($loss > 0) {
                self::writeAdjustment(self::freshBalance((int)$srcId), -$loss, 'SELISIH_REPACKING', 'Selisih repacking ' . $no . ': ' . $lossReason, 'REPACKING', $rid, $adjPieces, $actor, $now);
            }
            Audit::log('STOCK_REPACKING', 'repackings', $rid, 'Repacking ' . $no . ': ' . $m['code'] . ' sebelum ' . Qty::fmt($before) . ', layak ' . Qty::fmt($good) . ', sisa ' . Qty::fmt($bad) . ', selisih ' . Qty::fmt($loss));
            return ['id' => $rid, 'repack_no' => $no, 'qty_good' => Qty::dec($good), 'qty_loss' => Qty::dec($loss)];
        });
    }
}
