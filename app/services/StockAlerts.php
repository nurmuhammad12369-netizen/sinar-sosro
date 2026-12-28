<?php
declare(strict_types=1);

/**
 * Pemeriksa peringatan stok: di bawah minimum, di atas maksimum, dan kedaluwarsa.
 * Aman dipanggil berulang: Notifier memakai dedupe_key per hari sehingga tidak ada notifikasi ganda.
 * Dipanggil dari dashboard (maksimal sekali per 30 menit per sesi) dan dari scripts/check_stock_alerts.php (Task Scheduler).
 */
final class StockAlerts
{
    /** @return array{min:int,max:int,expired:int,soon:int} jumlah notifikasi yang diperiksa */
    public static function run(): array
    {
        $today = date('Y-m-d');
        $n = ['min' => 0, 'max' => 0, 'expired' => 0, 'soon' => 0];

        // 1) Minimum / maksimum: total stok LAYAK seluruh gudang per bahan.
        if ((int)Settings::get('low_stock_notifications', 1)) {
            $rows = Database::fetchAll("SELECT mt.id, mt.code, mt.name, mt.min_stock, mt.max_stock, u.code AS unit_code, COALESCE(b.tot, 0) AS tot
                FROM materials mt JOIN units u ON u.id = mt.unit_id
                LEFT JOIN (SELECT material_id, SUM(qty) AS tot FROM stock_balances WHERE quality_status = 'LAYAK' GROUP BY material_id) b ON b.material_id = mt.id
                WHERE mt.is_active = 1 AND (mt.min_stock IS NOT NULL OR mt.max_stock IS NOT NULL)");
            foreach ($rows as $r) {
                $tot = Qty::milli($r['tot']);
                if ($r['min_stock'] !== null && $tot < Qty::milli($r['min_stock'])) {
                    Notifier::create('STOK_MINIMUM', 'WARNING', 'Stok di bawah batas minimum: ' . $r['code'],
                        $r['name'] . ': stok ' . Qty::fmt($tot) . ' ' . $r['unit_code'] . ', batas minimum ' . Qty::fmt(Qty::milli($r['min_stock'])) . '.',
                        'materials', (int)$r['id'], 'MINSTOCK:' . $r['id'] . ':' . $today);
                    $n['min']++;
                }
                if ($r['max_stock'] !== null && $tot > Qty::milli($r['max_stock'])) {
                    Notifier::create('STOK_MAKSIMUM', 'INFO', 'Stok melebihi batas maksimum: ' . $r['code'],
                        $r['name'] . ': stok ' . Qty::fmt($tot) . ' ' . $r['unit_code'] . ', batas maksimum ' . Qty::fmt(Qty::milli($r['max_stock'])) . '.',
                        'materials', (int)$r['id'], 'MAXSTOCK:' . $r['id'] . ':' . $today);
                    $n['max']++;
                }
            }
        }

        // 2) Kedaluwarsa: ringkasan per bahan (bukan per wadah) agar notifikasi tidak membanjir.
        $warn = max(0, (int)Settings::get('expiry_warning_days', 30));
        $rows = Database::fetchAll("SELECT x.material_id, x.code, x.name, u.code AS unit_code, COUNT(*) AS wadah, SUM(x.qty_remaining) AS qty, MIN(x.exp) AS first_exp,
                MAX(CASE WHEN x.exp < ? THEN 1 ELSE 0 END) AS has_expired
            FROM (SELECT su.material_id, mt.code, mt.name, mt.unit_id, su.qty_remaining, COALESCE(su.expiry_date, DATE_ADD(su.production_date, INTERVAL mt.shelf_life_days DAY)) AS exp
                  FROM stock_units su JOIN materials mt ON mt.id = su.material_id WHERE su.status = 'ACTIVE' AND su.qty_remaining > 0) x
            JOIN units u ON u.id = x.unit_id
            WHERE x.exp IS NOT NULL AND x.exp <= DATE_ADD(?, INTERVAL ? DAY) GROUP BY x.material_id, x.code, x.name, u.code", [$today, $today, $warn]);
        foreach ($rows as $r) {
            if ((int)$r['has_expired']) {
                Notifier::create('KEDALUWARSA', 'CRITICAL', 'Ada wadah kedaluwarsa: ' . $r['code'],
                    $r['name'] . ': ' . (int)$r['wadah'] . ' wadah (' . Qty::fmt(Qty::milli($r['qty'])) . ' ' . $r['unit_code'] . ') kedaluwarsa atau akan kedaluwarsa dalam ' . $warn . ' hari. Tanggal terdekat ' . fmt_date((string)$r['first_exp']) . '.',
                    'materials', (int)$r['material_id'], 'EXPIRED:' . $r['material_id'] . ':' . $today);
                $n['expired']++;
            } else {
                Notifier::create('KEDALUWARSA', 'WARNING', 'Hampir kedaluwarsa: ' . $r['code'],
                    $r['name'] . ': ' . (int)$r['wadah'] . ' wadah (' . Qty::fmt(Qty::milli($r['qty'])) . ' ' . $r['unit_code'] . ') akan kedaluwarsa dalam ' . $warn . ' hari. Tanggal terdekat ' . fmt_date((string)$r['first_exp']) . '.',
                    'materials', (int)$r['material_id'], 'EXPSOON:' . $r['material_id'] . ':' . $today);
                $n['soon']++;
            }
        }
        return $n;
    }

    /** Dipakai dashboard: jalankan paling sering sekali per 30 menit per sesi. */
    public static function runThrottled(): void
    {
        $last = (int)($_SESSION['stock_alerts_at'] ?? 0);
        if (time() - $last < 1800) {
            return;
        }
        $_SESSION['stock_alerts_at'] = time();
        try { self::run(); } catch (Throwable $e) { log_error($e); }
    }

    /** Angka KPI dashboard. */
    public static function kpi(): array
    {
        $today = date('Y-m-d');
        $warn = max(0, (int)Settings::get('expiry_warning_days', 30));
        $low = (int)Database::fetchValue("SELECT COUNT(*) FROM materials mt LEFT JOIN (SELECT material_id, SUM(qty) AS tot FROM stock_balances WHERE quality_status = 'LAYAK' GROUP BY material_id) b ON b.material_id = mt.id
            WHERE mt.is_active = 1 AND mt.min_stock IS NOT NULL AND COALESCE(b.tot, 0) < mt.min_stock");
        $over = (int)Database::fetchValue("SELECT COUNT(*) FROM materials mt LEFT JOIN (SELECT material_id, SUM(qty) AS tot FROM stock_balances WHERE quality_status = 'LAYAK' GROUP BY material_id) b ON b.material_id = mt.id
            WHERE mt.is_active = 1 AND mt.max_stock IS NOT NULL AND COALESCE(b.tot, 0) > mt.max_stock");
        $exp = Database::fetchOne("SELECT COALESCE(SUM(CASE WHEN x.exp < ? THEN 1 ELSE 0 END), 0) AS expired, COALESCE(SUM(CASE WHEN x.exp >= ? THEN 1 ELSE 0 END), 0) AS soon FROM (
                SELECT COALESCE(su.expiry_date, DATE_ADD(su.production_date, INTERVAL mt.shelf_life_days DAY)) AS exp FROM stock_units su JOIN materials mt ON mt.id = su.material_id
                WHERE su.status = 'ACTIVE' AND su.qty_remaining > 0) x WHERE x.exp IS NOT NULL AND x.exp <= DATE_ADD(?, INTERVAL ? DAY)", [$today, $today, $today, $warn]);
        $issues = (int)Database::fetchValue("SELECT COUNT(*) FROM issues WHERE effective_date = ? AND status = 'POSTED'", [$today]);
        $alarms = (int)Database::fetchValue('SELECT COUNT(*) FROM temp_alarms WHERE acknowledged_at IS NULL');
        return ['low' => $low, 'over' => $over, 'expired' => (int)($exp['expired'] ?? 0), 'soon' => (int)($exp['soon'] ?? 0), 'warn' => $warn, 'issues' => $issues, 'alarms' => $alarms];
    }
}
