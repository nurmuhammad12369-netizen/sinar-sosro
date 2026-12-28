<?php
declare(strict_types=1);
/**
 * Pemeriksa instalasi (CLI saja). Jalankan:  C:\xampp\php\php.exe scripts\install_check.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once dirname(__DIR__) . '/app/core/bootstrap.php';

$fail = 0;
$check = function (string $label, bool $ok, string $detail = '') use (&$fail) {
    if (!$ok) { $fail++; }
    echo ($ok ? '[ OK ] ' : '[GAGAL] ') . $label . ($detail !== '' ? '  -> ' . $detail : '') . PHP_EOL;
};

$check('PHP >= 8.0', version_compare(PHP_VERSION, '8.0.0', '>='), PHP_VERSION);
foreach (['pdo_mysql', 'mbstring', 'json', 'openssl'] as $ext) {
    $check('Ekstensi ' . $ext, extension_loaded($ext));
}
$check('Zona waktu Asia/Jakarta', date_default_timezone_get() === 'Asia/Jakarta', date_default_timezone_get());
$check('storage/logs dapat ditulis', is_writable(BASE_PATH . '/storage/logs'));
$check('Konfigurasi lokal (config.local.php)', is_file(APP_PATH . '/config/config.local.php'), 'opsional bila memakai bawaan XAMPP (root tanpa password)');

try {
    $ver = (string)Database::fetchValue('SELECT VERSION()');
    $check('Koneksi database', true, $ver);
    $tables = (int)Database::fetchValue("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'");
    $check('Jumlah tabel = 45', $tables === 45, (string)$tables);
    $requiredMigrations = ['2026.10.18.001', '2026.10.19.001', '2026.10.26.001', '2026.10.26.002'];
    $missingMigrations = [];
    foreach ($requiredMigrations as $version) {
        $exists = (int)Database::fetchValue('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [$version]);
        if ($exists !== 1) $missingMigrations[] = $version;
    }
    $check('Versi migrasi wajib tercatat', !$missingMigrations, $missingMigrations ? 'belum tercatat: ' . implode(', ', $missingMigrations) : implode(', ', $requiredMigrations));
    $views = (int)Database::fetchValue("SELECT COUNT(*) FROM information_schema.views WHERE table_schema = DATABASE()");
    $check('View rekonsiliasi', $views >= 1, (string)$views);
    $trg = (int)Database::fetchValue("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()");
    $check('Trigger append-only = 4 (triggers.sql)', $trg === 4, (string)$trg);
    $admin = Database::fetchOne('SELECT email, must_change_password, LEFT(password_hash, 4) AS pfx FROM admins WHERE email = ?', ['admin@sinarsosro.com']);
    $check('Akun admin awal ada', $admin !== null);
    $check('Password admin tersimpan sebagai hash bcrypt', $admin !== null && $admin['pfx'] === '$2y$');
    $check('password_verify(SGSPANDAAN) cocok dengan hash di DB',
        $admin !== null && password_verify('SGSPANDAAN', (string)Database::fetchValue('SELECT password_hash FROM admins WHERE email = ?', ['admin@sinarsosro.com']))
        || ($admin !== null && (int)$admin['must_change_password'] === 0), 'dilewati bila password sudah diganti');
    $check('Gudang 1-6 ada', (int)Database::fetchValue('SELECT COUNT(*) FROM warehouses') >= 6);
    $check('Jenis wadah hanya PALLET & NICKTANNER',
        Database::fetchAll('SELECT code FROM container_types ORDER BY code') === [['code' => 'NICKTANNER'], ['code' => 'PALLET']]);
    $check('3 shift terkonfigurasi', (int)Database::fetchValue('SELECT COUNT(*) FROM shifts') >= 3);
    $check('3 jadwal suhu awal', (int)Database::fetchValue('SELECT COUNT(*) FROM temp_schedules') >= 3);
    // Uji tulis audit log lalu pastikan append-only dijaga trigger
    Audit::log('INSTALL_CHECK', null, null, 'Pemeriksaan instalasi', null, null, ['type' => 'SYSTEM', 'id' => null, 'label' => 'install_check']);
    $blocked = false;
    try { Database::execute("UPDATE audit_logs SET description = 'x' WHERE action = 'INSTALL_CHECK' LIMIT 1"); }
    catch (Throwable $e) { $blocked = true; }
    $check('audit_logs tidak dapat di-UPDATE (trigger)', $blocked);
} catch (Throwable $e) {
    $check('Koneksi/query database', false, $e->getMessage());
}
echo PHP_EOL . ($fail === 0 ? 'SEMUA PEMERIKSAAN LULUS' : $fail . ' pemeriksaan GAGAL') . PHP_EOL;
exit($fail === 0 ? 0 : 1);
