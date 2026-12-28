<?php
declare(strict_types=1);
/**
 * Pemeriksaan baca-saja untuk saldo awal, ledger, saldo agregat, dan unit wadah.
 * Jalankan: C:\\xampp\\php\\php.exe scripts\\reconcile_opening.php
 * Tidak membuat, mengubah, atau menghapus data.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require_once dirname(__DIR__) . '/app/core/bootstrap.php';

$failures = 0;
function report_check(string $label, int $count, string $detail = ''): void
{
    global $failures;
    $ok = $count === 0;
    if (!$ok) { $failures++; }
    echo ($ok ? '[ OK ] ' : '[PERLU DITINJAU] ') . $label . ': ' . $count;
    if ($detail !== '') { echo ' — ' . $detail; }
    echo PHP_EOL;
}

try {
    $ledgerDiff = Database::fetchAll('SELECT balance_id, material_id, warehouse_id, supplier_id, quality_status, balance_qty, ledger_qty, diff FROM v_stock_reconciliation WHERE ABS(diff) > 0.0005 ORDER BY balance_id LIMIT 100');
    report_check('Saldo agregat berbeda dari ledger', count($ledgerDiff), 'maks. 100 baris ditampilkan');
    foreach ($ledgerDiff as $r) {
        echo '  balance #' . $r['balance_id'] . ': saldo=' . $r['balance_qty'] . ', ledger=' . $r['ledger_qty'] . ', selisih=' . $r['diff'] . PHP_EOL;
    }

    $badOpeningRefs = (int)Database::fetchValue("SELECT COUNT(*) FROM stock_movements m LEFT JOIN opening_balances o ON o.id = m.ref_id WHERE m.movement_type = 'OPENING' AND (m.ref_type <> 'OPENING' OR o.id IS NULL)");
    report_check('Gerakan OPENING tanpa dokumen saldo awal valid', $badOpeningRefs);

    $postedWithoutMovement = (int)Database::fetchValue("SELECT COUNT(*) FROM opening_balance_items i JOIN opening_balances o ON o.id = i.opening_id WHERE i.is_posted = 1 AND o.status = 'POSTED' AND NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.movement_type = 'OPENING' AND m.ref_type = 'OPENING' AND m.ref_id = o.id AND m.balance_id = (SELECT b.id FROM stock_balances b WHERE b.material_id = i.material_id AND b.supplier_key = COALESCE(i.supplier_id,0) AND b.warehouse_id = i.warehouse_id AND b.location_key = COALESCE(i.location_id,0) AND b.quality_status = i.quality_status LIMIT 1))");
    report_check('Baris saldo awal posted tanpa gerakan ledger yang cocok', $postedWithoutMovement);

    $unitDiff = Database::fetchAll("SELECT b.id AS balance_id, b.qty AS balance_qty, COALESCE(u.unit_qty,0) AS unit_qty, b.qty-COALESCE(u.unit_qty,0) AS diff FROM stock_balances b JOIN materials m ON m.id=b.material_id LEFT JOIN (SELECT balance_id, SUM(CASE WHEN status <> 'VOID' THEN qty_remaining ELSE 0 END) AS unit_qty FROM stock_units GROUP BY balance_id) u ON u.balance_id=b.id WHERE m.container_type_id IS NOT NULL AND ABS(b.qty-COALESCE(u.unit_qty,0)) > 0.0005 ORDER BY b.id LIMIT 100");
    report_check('Saldo bahan berwadah berbeda dari jumlah isi unit', count($unitDiff), 'perlu tinjau unit lama yang belum dimigrasikan atau transaksi yang tidak melacak unit');
    foreach ($unitDiff as $r) {
        echo '  balance #' . $r['balance_id'] . ': saldo=' . $r['balance_qty'] . ', isi unit=' . $r['unit_qty'] . ', selisih=' . $r['diff'] . PHP_EOL;
    }

    $voidWithQty = (int)Database::fetchValue("SELECT COUNT(*) FROM stock_units WHERE status='VOID' AND qty_remaining > 0");
    report_check('Unit VOID masih memiliki isi aktual', $voidWithQty);
} catch (Throwable $e) {
    fwrite(STDERR, '[GAGAL] Pemeriksaan database: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

echo PHP_EOL . ($failures === 0 ? 'REKONSILIASI LULUS' : $failures . ' kategori perlu ditinjau; tidak ada data yang diubah.') . PHP_EOL;
exit($failures === 0 ? 0 : 1);
