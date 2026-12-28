<?php
declare(strict_types=1);

/** Laporan stok dibaca LANGSUNG dari ledger (stock_movements). Tidak ada angka saldo yang bisa diubah bebas. */
final class StockReport
{
    /** Mutu (LAYAK/RUSAK) digabung: Master Stok menampilkan SATU baris per bahan per gudang. Perpindahan LAYAK<->RUSAK oleh repacking tampil di kolom Repacking. */
    private const ALL = 'ALL';

    private static function key(array $r): string
    {
        return $r['mid'] . '|' . $r['wid'] . '|' . self::ALL;
    }

    private static function minDate(array &$a, string $k, string $d): void
    {
        if (!isset($a[$k]) || $d < $a[$k]) {
            $a[$k] = $d;
        }
    }

    /** Jumlahkan kolom agregat ke kunci yang sama (mutu digabung). */
    private static function addAgg(?array &$bucket, string $k, array $vals): void
    {
        $bucket ??= [];
        foreach ($vals as $c => $v) {
            $bucket[$k][$c] = ($bucket[$k][$c] ?? 0) + $v;
        }
    }

    public static function sql(string $name, string $filters): string
    {
        return str_replace('{FILTERS}', $filters, (string)file_get_contents(APP_PATH . '/services/sql/' . $name . '.sql'));
    }

    /**
     * @param array $f ['material_ids'=>int[]|null,'warehouse_id'=>?int,'supplier_id'=>?int]
     * @param array $params diisi parameter filter (urut)
     */
    public static function filterClause(array $f, array &$params): string
    {
        $c = '';
        if (isset($f['material_ids']) && is_array($f['material_ids'])) {
            $ids = array_values(array_map('intval', $f['material_ids']));
            if (!$ids) {
                return ' AND 1 = 0';
            }
            $c .= ' AND m.material_id IN (' . implode(',', $ids) . ')';
        }
        if (!empty($f['warehouse_id'])) {
            $c .= ' AND m.warehouse_id = ?';
            $params[] = (int)$f['warehouse_id'];
        }
        if (!empty($f['supplier_id'])) {
            $c .= ' AND m.supplier_id = ?';
            $params[] = (int)$f['supplier_id'];
        }
        return $c;
    }

    /**
     * Susun baris Master Stok harian untuk satu bulan. Fungsi murni (tanpa DB) agar dapat diuji.
     * Kunci = "bahan|gudang|mutu". Semua angka dalam milli (int).
     * Hari sebelum gerakan pertama sebuah kunci TIDAK dibuat (tidak ada histori fiktif).
     * @param array<string,int> $opening saldo sebelum $first
     * @param array<string,array<string,array>> $agg [tanggal][kunci] => kolom agregat
     * @param array<string,string> $firstDate kunci => tanggal gerakan pertama
     */
    public static function assemble(string $first, string $limit, array $opening, array $agg, array $firstDate): array
    {
        $keys = array_keys($opening + $firstDate);
        sort($keys);
        $rows = [];
        foreach ($keys as $key) {
            $fd = $firstDate[$key] ?? null;
            if ($fd === null || $fd > $limit) {
                continue;
            }
            $run = $opening[$key] ?? 0;
            $start = max($first, $fd);
            [$mid, $wid, $q] = explode('|', $key);
            for ($d = new DateTimeImmutable($start); $d->format('Y-m-d') <= $limit; $d = $d->modify('+1 day')) {
                $day = $d->format('Y-m-d');
                $a = $agg[$day][$key] ?? ['in' => 0, 's1' => 0, 's2' => 0, 's3' => 0, 'none' => 0, 'tin' => 0, 'tout' => 0, 'adj' => 0, 'rin' => 0, 'rout' => 0, 'net' => 0];
                $out = $a['s1'] + $a['s2'] + $a['s3'] + $a['none'];
                $closing = $run + $a['net'];
                $rows[] = ['date' => $day, 'material_id' => (int)$mid, 'warehouse_id' => (int)$wid, 'quality' => $q,
                    'opening' => $run, 'in' => $a['in'], 's1' => $a['s1'], 's2' => $a['s2'], 's3' => $a['s3'], 'none' => $a['none'], 'out' => $out,
                    'tin' => $a['tin'], 'tout' => $a['tout'], 'rin' => $a['rin'], 'rout' => $a['rout'], 'adj' => $a['adj'], 'closing' => $closing];
                $run = $closing;
            }
        }
        return $rows;
    }

    /** Baris Master Stok bulan $year-$month dari database. */
    public static function month(int $year, int $month, array $filters, ?string $today = null): array
    {
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last  = (new DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d');
        $today = $today ?? date('Y-m-d');
        $limit = min($last, $today);
        if ($first > $today) {
            return [];
        }
        $p1 = [];
        $f1 = self::filterClause($filters, $p1);
        $opening = [];
        foreach (Database::fetchAll(self::sql('stock_opening', $f1), array_merge([$first], $p1)) as $r) {
            $k = self::key($r);
            $opening[$k] = ($opening[$k] ?? 0) + Qty::milli($r['qty']);
        }
        $firstDate = [];
        foreach (Database::fetchAll(self::sql('stock_first_date', $f1), array_merge([$limit], $p1)) as $r) {
            self::minDate($firstDate, self::key($r), (string)$r['first_date']);
        }
        // Semua bahan aktif tetap tampil meski belum pernah bergerak. Gunakan gudang utama
        // bila tersedia; bila tidak, tampilkan pada gudang aktif agar bahan tanpa transaksi tidak hilang.
        // Saat filter supplier dipakai, jangan membuat baris nol karena supplier tidak diketahui.
        if (empty($filters['supplier_id'])) {
            $activeSql = 'SELECT id, primary_warehouse_id FROM materials WHERE is_active = 1';
            $activeParams = [];
            if (isset($filters['material_ids']) && is_array($filters['material_ids'])) {
                $ids = array_values(array_map('intval', $filters['material_ids']));
                if (!$ids) { $activeSql .= ' AND 1=0'; }
                else { $activeSql .= ' AND id IN (' . implode(',', $ids) . ')'; }
            }
            $activeMaterials = Database::fetchAll($activeSql, $activeParams);
            $warehouses = !empty($filters['warehouse_id'])
                ? [(int)$filters['warehouse_id']]
                : array_map('intval', array_column(Database::fetchAll('SELECT id FROM warehouses WHERE is_active=1'), 'id'));
            foreach ($activeMaterials as $am) {
                $mid = (int)$am['id'];
                $targetWhs = !empty($filters['warehouse_id']) ? $warehouses : (!empty($am['primary_warehouse_id']) ? [(int)$am['primary_warehouse_id']] : $warehouses);
                foreach ($targetWhs as $wid) {
                    $key = $mid . '|' . $wid . '|' . self::ALL;
                    if (!isset($firstDate[$key]) && !isset($opening[$key])) {
                        $firstDate[$key] = $first;
                        $opening[$key] = 0;
                    }
                }
            }
        }
        $agg = [];
        foreach (Database::fetchAll(self::sql('stock_daily_agg', $f1), array_merge([$first, $limit], $p1)) as $r) {
            self::addAgg($agg[(string)$r['d']], self::key($r), [
                'in' => Qty::milli($r['in_qty']), 's1' => Qty::milli($r['out_s1']), 's2' => Qty::milli($r['out_s2']), 's3' => Qty::milli($r['out_s3']),
                'none' => Qty::milli($r['out_none']), 'tin' => Qty::milli($r['tin']), 'tout' => Qty::milli($r['tout']), 'adj' => Qty::milli($r['adj']), 'rin' => Qty::milli($r['rin']), 'rout' => Qty::milli($r['rout']), 'net' => Qty::milli($r['net']),
            ]);
        }
        return self::assemble($first, $limit, $opening, $agg, $firstDate);
    }

    /**
     * Riwayat bulanan satu tahun (Januari-Desember). Fungsi murni.
     * Status bulan per kunci: OK (ada data), NODATA (sebelum gerakan pertama kunci), FUTURE (bulan belum berjalan).
     * @param array<string,int> $opening saldo sebelum 1 Januari
     * @param array<string,array<string,array>> $agg [ym][kunci] => ['in','out','tin','tout','adj','net']
     * @param array<string,string> $firstDate kunci => tanggal gerakan pertama
     * @return array<string,array<int,array>> kunci => [bulan => baris]
     */
    public static function assembleYear(int $year, string $todayYm, array $opening, array $agg, array $firstDate): array
    {
        $keys = array_keys($opening + $firstDate);
        sort($keys);
        $out = [];
        foreach ($keys as $key) {
            $fd = $firstDate[$key] ?? null;
            if ($fd === null || substr($fd, 0, 4) > (string)$year) {
                continue;
            }
            $run = $opening[$key] ?? 0;
            for ($m = 1; $m <= 12; $m++) {
                $ym = sprintf('%04d-%02d', $year, $m);
                if ($ym > $todayYm) {
                    $out[$key][$m] = ['status' => 'FUTURE'];
                    continue;
                }
                if ($ym < substr($fd, 0, 7)) {
                    $out[$key][$m] = ['status' => 'NODATA'];
                    continue;
                }
                $a = $agg[$ym][$key] ?? ['in' => 0, 'out' => 0, 'tin' => 0, 'tout' => 0, 'adj' => 0, 'rin' => 0, 'rout' => 0, 'net' => 0];
                $closing = $run + $a['net'];
                $out[$key][$m] = ['status' => 'OK', 'opening' => $run, 'in' => $a['in'], 'out' => $a['out'], 'tin' => $a['tin'], 'tout' => $a['tout'], 'adj' => $a['adj'], 'rin' => $a['rin'], 'rout' => $a['rout'], 'closing' => $closing];
                $run = $closing;
            }
        }
        return $out;
    }

    /** Riwayat bulanan tahun $year dari database. */
    public static function year(int $year, array $filters, ?string $todayYm = null): array
    {
        $todayYm = $todayYm ?? date('Y-m');
        $first = sprintf('%04d-01-01', $year);
        $last  = sprintf('%04d-12-31', $year);
        $p1 = [];
        $f1 = self::filterClause($filters, $p1);
        $opening = [];
        foreach (Database::fetchAll(self::sql('stock_opening', $f1), array_merge([$first], $p1)) as $r) {
            $k = self::key($r);
            $opening[$k] = ($opening[$k] ?? 0) + Qty::milli($r['qty']);
        }
        $firstDate = [];
        foreach (Database::fetchAll(self::sql('stock_first_date', $f1), array_merge([$last], $p1)) as $r) {
            self::minDate($firstDate, self::key($r), (string)$r['first_date']);
        }
        $agg = [];
        foreach (Database::fetchAll(self::sql('stock_monthly_agg', $f1), array_merge([$first, $last], $p1)) as $r) {
            self::addAgg($agg[(string)$r['ym']], self::key($r), [
                'in' => Qty::milli($r['in_qty']), 'out' => Qty::milli($r['out_qty']), 'tin' => Qty::milli($r['tin']), 'tout' => Qty::milli($r['tout']),
                'adj' => Qty::milli($r['adj']), 'rin' => Qty::milli($r['rin']), 'rout' => Qty::milli($r['rout']), 'net' => Qty::milli($r['net']),
            ]);
        }
        return self::assembleYear($year, $todayYm, $opening, $agg, $firstDate);
    }
}
