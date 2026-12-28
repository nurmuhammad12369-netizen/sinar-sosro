<?php
declare(strict_types=1);
/**
 * Uji transaksi runtime yang terisolasi: hanya membuat TEMPORARY TABLE di sesi ini.
 * Tabel otomatis hilang saat koneksi ditutup; tidak menyentuh tabel aplikasi.
 * Jalankan setelah mysql_runtime_check.php dan mysql_transaction_preflight.php lulus.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
if (!extension_loaded('pdo_mysql')) { fwrite(STDERR, "[GAGAL] Ekstensi pdo_mysql tidak aktif\n"); exit(1); }
require_once dirname(__DIR__) . '/app/core/bootstrap.php';
$pdo = Database::pdo();
$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if (!$ok) $failed++;
    echo ($ok ? '[ OK ] ' : '[GAGAL] ') . $label . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
};
$table = 'tmp_sosro_tx_' . bin2hex(random_bytes(4));
try {
    $pdo->exec("CREATE TEMPORARY TABLE `$table` (id INT NOT NULL PRIMARY KEY, qty DECIMAL(12,3) NOT NULL) ENGINE=InnoDB");
    $check('Temporary table InnoDB dibuat', true, 'hanya berlaku pada koneksi ini');

    $pdo->beginTransaction();
    $stmt = $pdo->prepare("INSERT INTO `$table` (id, qty) VALUES (?, ?)");
    $stmt->execute([1, '12.500']);
    $inside = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    $pdo->rollBack();
    $afterRollback = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    $check('Rollback membatalkan perubahan', $inside === 1 && $afterRollback === 0, "sebelum rollback=$inside, sesudah=$afterRollback");

    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO `$table` (id, qty) VALUES (2, 1.250)");
    $pdo->exec('SAVEPOINT sosro_runtime_sp');
    $pdo->exec("INSERT INTO `$table` (id, qty) VALUES (3, 2.500)");
    $pdo->exec('ROLLBACK TO SAVEPOINT sosro_runtime_sp');
    $pdo->commit();
    $rows = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    $check('Savepoint memulihkan titik transaksi', $rows === 1, "baris setelah commit=$rows (harapan 1)");

    $qty = (string)$pdo->query("SELECT qty FROM `$table` WHERE id=2")->fetchColumn();
    $check('Presisi DECIMAL dipertahankan', abs((float)$qty - 1.250) < 0.000001, $qty);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $check('Uji transaksi runtime', false, $e->getMessage());
} finally {
    try { $pdo->exec("DROP TEMPORARY TABLE IF EXISTS `$table`"); } catch (Throwable $ignored) {}
}
echo PHP_EOL . ($failed === 0 ? 'UJI TRANSAKSI RUNTIME LULUS' : "$failed pemeriksaan gagal; simpan keluaran untuk diagnosis.") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
