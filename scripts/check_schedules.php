<?php
declare(strict_types=1);
/**
 * Pemeriksa jadwal suhu (CLI). Menyiapkan slot hari ini dan memperbarui status TERLAMBAT/TERLEWAT + notifikasi,
 * tanpa internet dan tanpa admin membuka website. Jalankan tiap 5 menit lewat Windows Task Scheduler:
 *   schtasks /Create /SC MINUTE /MO 5 /TN "SinarSosro Cek Jadwal Suhu" /TR "C:\\xampp\\php\\php.exe C:\\xampp\\htdocs\\sinar_sosro_gudang\\scripts\\check_schedules.php" /RU SYSTEM
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once dirname(__DIR__) . '/app/core/bootstrap.php';
$r = TempService::refreshStatuses();
echo '[' . date('Y-m-d H:i:s') . '] jadwal diperiksa: ' . $r['late'] . ' terlambat, ' . $r['missed'] . ' terlewat' . PHP_EOL;
