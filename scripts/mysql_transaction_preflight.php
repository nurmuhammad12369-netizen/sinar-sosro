<?php
declare(strict_types=1);
/**
 * Pemeriksaan kesiapan transaksi MySQL, read-only.
 * Tidak membuat/mengubah tabel atau data; uji transaksi hanya BEGIN/ROLLBACK dengan SELECT.
 * Jalankan: C:\\xampp\\php\\php.exe scripts\\mysql_transaction_preflight.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
$missing = [];
foreach (['pdo_mysql','mbstring','json','openssl'] as $ext) if (!extension_loaded($ext)) $missing[] = $ext;
if ($missing) { fwrite(STDERR, '[GAGAL] Ekstensi PHP wajib aktif: '.implode(', ', $missing).PHP_EOL); exit(1); }
require_once dirname(__DIR__).'/app/core/bootstrap.php';
$pdo = Database::pdo();
$failed = 0;
$check = static function(string $label, bool $ok, string $detail='') use (&$failed): void {
    if (!$ok) $failed++;
    echo ($ok ? '[ OK ] ' : '[GAGAL] ').$label.($detail !== '' ? ' — '.$detail : '').PHP_EOL;
};
$tables = ['stock_balances','stock_units','stock_movements','stock_movement_units','opening_balances','opening_balance_items','receipts','receipt_items','issues','issue_items','transfers','transfer_items','repackings','repacking_links','stock_adjustments','idempotency_keys','audit_logs'];
$st = $pdo->prepare("SELECT table_name, engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type='BASE TABLE' AND table_name = ?");
$badEngines = [];
foreach ($tables as $table) {
    $st->execute([$table]); $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) $badEngines[] = "$table: hilang";
    elseif (strcasecmp((string)$row['engine'], 'InnoDB') !== 0) $badEngines[] = "$table: ".($row['engine'] ?? 'engine tidak diketahui');
}
$check('Tabel transaksi memakai InnoDB', !$badEngines, $badEngines ? implode('; ', $badEngines) : count($tables).' tabel diperiksa');
$uniqueReqTables = ['opening_balances','receipts','issues','transfers','repackings','stock_adjustments'];
$missingUnique = [];
$idx = $pdo->prepare("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND column_name='request_id' AND non_unique=0");
foreach ($uniqueReqTables as $table) { $idx->execute([$table]); if ((int)$idx->fetchColumn() < 1) $missingUnique[] = $table.'.request_id'; }
$check('Kunci idempotensi transaksi unik', !$missingUnique, $missingUnique ? 'unik tidak ditemukan: '.implode(', ', $missingUnique) : implode(', ', $uniqueReqTables));
$uniqueQr = $pdo->prepare("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='stock_units' AND column_name='qr_code' AND non_unique=0");
$uniqueQr->execute();
$check('Indeks unik QR unit wadah', (int)$uniqueQr->fetchColumn() > 0);
$fkChecks = (int)$pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn();
$check('Pemeriksaan foreign key aktif', $fkChecks === 1, (string)$fkChecks);
$sqlMode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$check('SQL mode ketat aktif', str_contains($sqlMode, 'STRICT_TRANS_TABLES') || str_contains($sqlMode, 'STRICT_ALL_TABLES'), $sqlMode);
$defaultEngine = (string)$pdo->query('SELECT @@default_storage_engine')->fetchColumn();
$check('Default storage engine InnoDB', strcasecmp($defaultEngine, 'InnoDB') === 0, $defaultEngine);
try {
    $pdo->beginTransaction();
    $one = (int)$pdo->query('SELECT 1')->fetchColumn();
    $pdo->rollBack();
    $check('BEGIN/SELECT/ROLLBACK tersedia', $one === 1 && !$pdo->inTransaction());
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $check('BEGIN/SELECT/ROLLBACK tersedia', false, $e->getMessage());
}
echo PHP_EOL.($failed === 0 ? 'PREFLIGHT TRANSAKSI LULUS' : "$failed pemeriksaan GAGAL; jangan mulai uji transaksi sampai diperbaiki.").PHP_EOL;
exit($failed === 0 ? 0 : 1);
