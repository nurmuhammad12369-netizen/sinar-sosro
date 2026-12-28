<?php
declare(strict_types=1);
/**
 * Backup database otomatis. Jadwalkan di Windows Task Scheduler (mis. setiap hari 23:30):
 *   C:\xampp\php\php.exe C:\xampp\htdocs\sinar_sosro_gudang\scripts\backup_db.php
 * Folder tujuan & jumlah berkas yang disimpan diatur di menu Pengaturan Aplikasi.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require dirname(__DIR__) . '/app/core/bootstrap.php';
try {
    $r = BackupService::run('terjadwal');
    echo 'Backup berhasil: ' . $r['file'] . ' (' . number_format($r['size'] / 1024, 0, ',', '.') . ' KB)' . PHP_EOL;
} catch (Throwable $e) {
    Notifier::create('BACKUP', 'CRITICAL', 'Backup database gagal', $e->getMessage(), null, null, 'BACKUPFAIL:' . date('YmdH'));
    fwrite(STDERR, 'Backup gagal: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
