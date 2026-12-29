<?php
declare(strict_types=1);

/**
 * Stock opname. Alur: COUNTING (snapshot saldo sistem + input hitung fisik) -> PENDING_APPROVAL -> APPROVED | CANCELLED.
 * Saldo sistem TIDAK berubah sebelum admin menyetujui. Saat disetujui, setiap selisih menjadi transaksi penyesuaian
 * (StockService::postAdjustment) yang dapat ditelusuri. Persetujuan ditolak bila saldo berubah sejak snapshot
 * (opname dilakukan saat transaksi gudang dihentikan sementara).
 */
final class StockOpnameService
{
    private static function session(int $id): array
    {
        $s = Database::fetchOne('SELECT * FROM stock_opname_sessions WHERE id = ? FOR UPDATE', [$id]);
        if (!$s) {
            throw new StockException('Sesi opname tidak ditemukan.', 404);
        }
        return $s;
    }

    public static function create(int $warehouseId, string $notes, array $actor, array $materialIds = []): array
    {
        return Database::transaction(function () use ($warehouseId, $notes, $actor, $materialIds) {
            $wh = Database::fetchOne('SELECT id, code, is_active FROM warehouses WHERE id = ?', [$warehouseId]);
            if (!$wh || !(int)$wh['is_active']) {
                throw new StockException('Gudang tidak valid atau nonaktif.', 422);
            }
            if ((int)Database::fetchValue("SELECT COUNT(*) FROM stock_opname_sessions WHERE warehouse_id = ? AND status IN ('DRAFT','COUNTING','PENDING_APPROVAL')", [$warehouseId]) > 0) {
                throw new StockException('Masih ada sesi opname yang belum selesai untuk gudang ini. Selesaikan atau batalkan lebih dulu.', 409);
            }
            $mids = array_values(array_unique(array_filter(array_map('intval', $materialIds), fn($v) => $v > 0)));
            if ($mids) {
                $ph = implode(',', array_fill(0, count($mids), '?'));
                $bals = Database::fetchAll("SELECT id, qty FROM stock_balances WHERE warehouse_id = ? AND material_id IN ($ph) ORDER BY material_id, supplier_id, location_id, quality_status FOR UPDATE", array_merge([$warehouseId], $mids));
                if (!$bals) {
                    throw new StockException('Belum ada catatan stok untuk bahan yang dipilih di gudang ini.', 422);
                }
            } else {
                $bals = Database::fetchAll('SELECT id, qty FROM stock_balances WHERE warehouse_id = ? ORDER BY material_id, supplier_id, location_id, quality_status FOR UPDATE', [$warehouseId]);
                if (!$bals) {
                    throw new StockException('Belum ada catatan stok di gudang ini. Masukkan saldo awal atau penerimaan lebih dulu.', 422);
                }
            }
            $no = DocNumber::next('OPNAME');
            $sid = Database::insert("INSERT INTO stock_opname_sessions (session_no, warehouse_id, status, notes, admin_id, api_user_id) VALUES (?,?,'COUNTING',?,?,?)",
                [$no, $warehouseId, trim($notes) === '' ? null : mb_substr(trim($notes), 0, 500), isset($actor['admin_id']) ? (int)$actor['admin_id'] : null, isset($actor['api_user_id']) ? (int)$actor['api_user_id'] : null]);
            foreach ($bals as $b) {
                Database::execute('INSERT INTO stock_opname_items (session_id, balance_id, system_qty) VALUES (?,?,?)', [$sid, $b['id'], $b['qty']]);
            }
            Audit::log('OPNAME_CREATE', 'stock_opname_sessions', $sid, 'Sesi opname ' . $no . ' dibuat untuk gudang ' . $wh['code'] . ' (' . count($bals) . ' saldo)');
            return ['id' => $sid, 'session_no' => $no, 'items' => count($bals)];
        });
    }

    /** @param array<int,array{physical:string,reason:string}> $rows kunci = id item; physical sudah dinormalkan ('.' desimal) atau '' */
    public static function saveCounts(int $sessionId, array $rows, string $countedBy, array $actor): void
    {
        Database::transaction(function () use ($sessionId, $rows, $countedBy) {
            $s = self::session($sessionId);
            if ($s['status'] !== 'COUNTING') {
                throw new StockException('Hitungan hanya dapat diubah saat sesi berstatus COUNTING.', 409);
            }
            $errors = [];
            foreach ($rows as $itemId => $r) {
                $it = Database::fetchOne('SELECT i.id, u.decimals, u.code FROM stock_opname_items i JOIN stock_balances b ON b.id = i.balance_id
                                          JOIN materials m ON m.id = b.material_id JOIN units u ON u.id = m.unit_id WHERE i.id = ? AND i.session_id = ?', [(int)$itemId, $sessionId]);
                if (!$it) {
                    continue;
                }
                $phys = null;
                if (trim((string)$r['physical']) !== '') {
                    try {
                        $q = Qty::milli($r['physical']);
                        if ($q < 0 || !Qty::scaleOk($q, (int)$it['decimals'])) {
                            $errors[] = 'Baris #' . $itemId . ': hitung fisik tidak valid untuk satuan ' . $it['code'] . '.';
                            continue;
                        }
                        $phys = Qty::dec($q);
                    } catch (InvalidArgumentException $e) {
                        $errors[] = 'Baris #' . $itemId . ': ' . $e->getMessage();
                        continue;
                    }
                }
                $reason = trim((string)($r['reason'] ?? ''));
                Database::execute('UPDATE stock_opname_items SET physical_qty = ?, reason = ? WHERE id = ?', [$phys, $reason === '' ? null : mb_substr($reason, 0, 500), $itemId]);
            }
            if ($errors) {
                throw new StockException('Sebagian hitungan tidak valid.', 422, $errors);
            }
            Database::execute('UPDATE stock_opname_sessions SET counted_by = ? WHERE id = ?', [trim($countedBy) === '' ? null : mb_substr(trim($countedBy), 0, 120), $sessionId]);
        });
    }

    /** Ajukan persetujuan: semua baris harus terhitung; selisih wajib beralasan. */
    public static function submit(int $sessionId, array $actor): void
    {
        Database::transaction(function () use ($sessionId) {
            $s = self::session($sessionId);
            if ($s['status'] !== 'COUNTING') {
                throw new StockException('Sesi tidak berstatus COUNTING.', 409);
            }
            $errors = [];
            $uncounted = (int)Database::fetchValue('SELECT COUNT(*) FROM stock_opname_items WHERE session_id = ? AND physical_qty IS NULL', [$sessionId]);
            if ($uncounted > 0) {
                $errors[] = $uncounted . ' baris belum diisi hitung fisiknya (isi 0 bila memang kosong).';
            }
            $noReason = (int)Database::fetchValue('SELECT COUNT(*) FROM stock_opname_items WHERE session_id = ? AND physical_qty IS NOT NULL AND physical_qty <> system_qty AND (reason IS NULL OR CHAR_LENGTH(reason) < 3)', [$sessionId]);
            if ($noReason > 0) {
                $errors[] = $noReason . ' baris memiliki selisih tetapi alasan selisih belum diisi.';
            }
            if ($errors) {
                throw new StockException('Belum dapat diajukan.', 422, $errors);
            }
            Database::execute("UPDATE stock_opname_sessions SET status = 'PENDING_APPROVAL', counted_at = NOW() WHERE id = ?", [$sessionId]);
            Audit::log('OPNAME_SUBMIT', 'stock_opname_sessions', $sessionId, 'Sesi opname ' . $s['session_no'] . ' diajukan untuk persetujuan');
        });
    }

    public static function reopen(int $sessionId, array $actor): void
    {
        Database::transaction(function () use ($sessionId) {
            $s = self::session($sessionId);
            if ($s['status'] !== 'PENDING_APPROVAL') {
                throw new StockException('Hanya sesi yang menunggu persetujuan dapat dibuka kembali.', 409);
            }
            Database::execute("UPDATE stock_opname_sessions SET status = 'COUNTING' WHERE id = ?", [$sessionId]);
            Audit::log('OPNAME_REOPEN', 'stock_opname_sessions', $sessionId, 'Sesi opname ' . $s['session_no'] . ' dikembalikan ke penghitungan');
        });
    }

    /** Setujui: buat penyesuaian untuk setiap selisih. Semua atau tidak sama sekali (satu transaksi). */
    public static function approve(int $sessionId, array $actor): array
    {
        return Database::transaction(function () use ($sessionId, $actor) {
            $s = self::session($sessionId);
            if ($s['status'] !== 'PENDING_APPROVAL') {
                throw new StockException('Sesi tidak menunggu persetujuan (mungkin sudah disetujui atau dibatalkan).', 409);
            }
            $items = Database::fetchAll('SELECT i.id, i.balance_id, i.system_qty, i.physical_qty, i.reason, b.qty AS current_qty
                                         FROM stock_opname_items i JOIN stock_balances b ON b.id = i.balance_id WHERE i.session_id = ? ORDER BY i.balance_id FOR UPDATE', [$sessionId]);
            $changed = [];
            foreach ($items as $it) {
                if (Qty::milli($it['current_qty']) !== Qty::milli($it['system_qty'])) {
                    $changed[] = 'Saldo #' . $it['balance_id'] . ' berubah sejak sesi dibuat (snapshot ' . Qty::fmt(Qty::milli($it['system_qty'])) . ', kini ' . Qty::fmt(Qty::milli($it['current_qty'])) . ').';
                }
            }
            if ($changed) {
                throw new StockException('Persetujuan ditolak: ada transaksi pada gudang ini setelah sesi dibuat. Batalkan sesi lalu ulangi opname saat gudang tidak bertransaksi.', 409, $changed);
            }
            $n = 0;
            foreach ($items as $it) {
                $diff = Qty::milli($it['physical_qty']) - Qty::milli($it['system_qty']);
                if ($diff === 0) {
                    continue;
                }
                $res = StockService::postAdjustment([
                    'request_id' => 'OPNAME-' . $sessionId . '-' . $it['id'], 'balance_id' => (int)$it['balance_id'], 'delta' => Qty::dec($diff),
                    'reason_type' => 'OPNAME', 'reason' => 'Opname ' . $s['session_no'] . ': ' . $it['reason'], 'ref_type' => 'OPNAME', 'ref_id' => $sessionId,
                    'approved_by_admin_id' => (int)$actor['admin_id'],
                ], $actor);
                Database::execute('UPDATE stock_opname_items SET adjustment_id = ? WHERE id = ?', [$res['id'], $it['id']]);
                $n++;
            }
            Database::execute("UPDATE stock_opname_sessions SET status = 'APPROVED', approved_by_admin_id = ?, approved_at = NOW() WHERE id = ?", [(int)$actor['admin_id'], $sessionId]);
            if ($n > 0) {
                Notifier::create('OPNAME_SELISIH', 'WARNING', 'Selisih stock opname ' . $s['session_no'], $n . ' baris memiliki selisih dan sudah disesuaikan setelah persetujuan.',
                    'stock_opname_sessions', $sessionId, 'OPNAME:' . $sessionId);
            }
            Audit::log('OPNAME_APPROVE', 'stock_opname_sessions', $sessionId, 'Sesi opname ' . $s['session_no'] . ' disetujui; ' . $n . ' penyesuaian diposting');
            return ['id' => $sessionId, 'adjustments' => $n];
        });
    }

    public static function cancel(int $sessionId, string $reason, array $actor): void
    {
        Database::transaction(function () use ($sessionId, $reason) {
            $s = self::session($sessionId);
            if (!in_array($s['status'], ['DRAFT', 'COUNTING', 'PENDING_APPROVAL'], true)) {
                throw new StockException('Sesi ini sudah selesai atau dibatalkan.', 409);
            }
            Database::execute("UPDATE stock_opname_sessions SET status = 'CANCELLED', notes = CONCAT(COALESCE(notes, ''), ?) WHERE id = ?",
                [' [Dibatalkan: ' . mb_substr(trim($reason), 0, 200) . ']', $sessionId]);
            Audit::log('OPNAME_CANCEL', 'stock_opname_sessions', $sessionId, 'Sesi opname ' . $s['session_no'] . ' dibatalkan: ' . $reason);
        });
    }
}
