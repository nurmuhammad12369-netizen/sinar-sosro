<?php
declare(strict_types=1);
/**
 * Pemeriksaan runtime MySQL read-only. Tidak membuat transaksi, tidak mengubah data.
 * Jalankan dari CLI pada mesin XAMPP setelah konfigurasi DB siap:
 *   C:\\xampp\\php\\php.exe scripts\\mysql_runtime_check.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
$missingExtensions = [];
foreach (['pdo_mysql', 'mbstring', 'json', 'openssl'] as $ext) {
    if (!extension_loaded($ext)) $missingExtensions[] = $ext;
}
if ($missingExtensions) {
    fwrite(STDOUT, '[GAGAL] Ekstensi PHP wajib aktif — ' . implode(', ', $missingExtensions) . PHP_EOL);
    fwrite(STDOUT, "Pemeriksaan database dihentikan sebelum bootstrap; aktifkan ekstensi di php.ini XAMPP lalu ulangi.\n");
    exit(1);
}
require_once dirname(__DIR__) . '/app/core/bootstrap.php';

$failed = 0;
$warned = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if (!$ok) $failed++;
    echo ($ok ? '[ OK ] ' : '[GAGAL] ') . $label . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
};
$warn = static function (string $label, string $detail) use (&$warned): void {
    $warned++;
    echo '[PERINGATAN] ' . $label . ' — ' . $detail . PHP_EOL;
};

$check('PHP >= 8.0', version_compare(PHP_VERSION, '8.0.0', '>='), PHP_VERSION);
$check('Ekstensi pdo_mysql aktif', extension_loaded('pdo_mysql'));
if (!extension_loaded('pdo_mysql')) {
    echo "\nPemeriksaan DB dihentikan: aktifkan pdo_mysql pada PHP/XAMPP yang digunakan.\n";
    exit(1);
}

try {
    $pdo = Database::pdo();
    $check('Koneksi MySQL/MariaDB', true, (string)Database::fetchValue('SELECT VERSION()'));
    $dbName = (string)Database::fetchValue('SELECT DATABASE()');
    $check('Database yang dipilih', $dbName !== '', $dbName);

    $requiredMigrations = ['2026.10.18.001', '2026.10.19.001', '2026.10.26.001', '2026.10.26.002'];
    $missingMigrations = [];
    foreach ($requiredMigrations as $version) {
        $exists = (int)Database::fetchValue('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [$version]);
        if ($exists !== 1) $missingMigrations[] = $version;
    }
    $check('Versi migrasi wajib tercatat', !$missingMigrations, $missingMigrations ? 'belum tercatat: ' . implode(', ', $missingMigrations) : implode(', ', $requiredMigrations));

    $tables = (int)Database::fetchValue("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'");
    $check('Jumlah tabel dasar = 45', $tables === 45, (string)$tables);

    $required = [
        'stock_movements' => ['id','effective_date','material_id','warehouse_id','quality_status','qty_signed','movement_type','shift_id','reversal_of_id'],
        'stock_units' => ['id','qr_code','balance_id','qty_remaining','container_type_id'],
        'materials' => ['id','code','qr_code','max_stock'],
        'transfers' => ['id','document_no','status'],
        'repackings' => ['id','document_no','status'],
        'schema_migrations' => ['version','description'],
    ];
    foreach ($required as $table => $columns) {
        $actual = Database::fetchAll('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$table]);
        $names = array_column($actual, 'column_name');
        $missing = array_values(array_diff($columns, $names));
        $check('Kolom wajib ' . $table, !$missing, $missing ? 'hilang: ' . implode(', ', $missing) : 'lengkap');
    }

    $triggers = (int)Database::fetchValue("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ('trg_stock_movements_no_update','trg_stock_movements_no_delete','trg_audit_logs_no_update','trg_audit_logs_no_delete')");
    $check('4 trigger append-only', $triggers === 4, (string)$triggers);
    $views = (int)Database::fetchValue("SELECT COUNT(*) FROM information_schema.views WHERE table_schema = DATABASE() AND table_name = 'v_stock_reconciliation'");
    $check('View v_stock_reconciliation tersedia', $views === 1);

    $qr = Database::fetchOne("SELECT COUNT(*) AS total, SUM(qr_code IS NULL OR qr_code = '') AS empty_count, COUNT(DISTINCT qr_code) AS unique_count FROM stock_units");
    $qrTotal = (int)($qr['total'] ?? 0);
    $qrEmpty = (int)($qr['empty_count'] ?? 0);
    $qrUnique = (int)($qr['unique_count'] ?? 0);
    $check('QR unik pada seluruh unit wadah', $qrEmpty === 0 && $qrUnique === $qrTotal, "unit=$qrTotal, kosong=$qrEmpty, unik=$qrUnique");

    $diff = (int)Database::fetchValue('SELECT COUNT(*) FROM v_stock_reconciliation WHERE diff <> 0');
    $check('Rekonsiliasi saldo vs ledger', $diff === 0, "selisih=$diff");

    // Eksekusi query laporan asli, read-only. Gunakan rentang kosong agar tidak membocorkan data dan tidak memodifikasi apa pun.
    foreach (['stock_daily_agg' => ['2026-01-01','2026-01-02'], 'stock_monthly_agg' => ['2026-01-01','2026-01-31'], 'stock_opening' => ['2026-01-01'], 'stock_first_date' => ['2026-01-31']] as $name => $params) {
        $path = APP_PATH . '/services/sql/' . $name . '.sql';
        if (!is_file($path)) {
            $check('SQL laporan ' . $name, false, 'file tidak ditemukan');
            continue;
        }
        $sql = str_replace('{FILTERS}', '', (string)file_get_contents($path));
        try {
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $st->fetchAll();
            $check('Eksekusi SQL laporan ' . $name, true);
        } catch (Throwable $e) {
            $check('Eksekusi SQL laporan ' . $name, false, $e->getMessage());
        }
    }

    $maxIssues = (int)Database::fetchValue('SELECT COUNT(*) FROM materials WHERE max_stock IS NOT NULL AND (max_stock < 0 OR (min_stock IS NOT NULL AND max_stock < min_stock))');
    $check('Batas stok maksimum bahan konsisten', $maxIssues === 0, "baris bermasalah=$maxIssues");
} catch (Throwable $e) {
    $check('Koneksi atau query runtime', false, $e->getMessage());
}

echo PHP_EOL;
if ($failed === 0) {
    echo 'PEMERIKSAAN RUNTIME READ-ONLY LULUS';
    if ($warned > 0) echo " ($warned peringatan)";
    echo PHP_EOL;
    exit(0);
}
echo $failed . " pemeriksaan GAGAL; perbaiki sebelum uji transaksi manual.\n";
exit(1);
