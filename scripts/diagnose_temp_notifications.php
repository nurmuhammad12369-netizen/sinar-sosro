<?php
declare(strict_types=1);
/** Read-only diagnostic for the temperature dashboard and notifications pages. CLI only. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
foreach (['pdo_mysql','mbstring','json'] as $ext) {
    if (!extension_loaded($ext)) { fwrite(STDERR, "[GAGAL] Ekstensi PHP wajib tidak aktif: {$ext}\n"); exit(1); }
}
require_once dirname(__DIR__) . '/app/core/bootstrap.php';
$failed = 0;
$run = static function (string $label, callable $fn) use (&$failed): void {
    try { $detail = $fn(); echo '[ OK ] ' . $label . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL; }
    catch (Throwable $e) { $failed++; echo '[GAGAL] ' . $label . ' — ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL; }
};
$run('Koneksi database', static fn() => (string)Database::fetchValue('SELECT DATABASE()'));
$run('Query daftar notifikasi', static function () { Database::fetchAll('SELECT id, type, severity, title, message, is_read, created_at FROM notifications ORDER BY id DESC LIMIT 1'); return 'SELECT sesuai halaman notifikasi'; });
$run('Query hitung notifikasi belum dibaca', static function () { Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE is_read = 0'); return 'kolom is_read tersedia'; });
$run('Query alat suhu aktif', static function () { Database::fetchValue('SELECT COUNT(*) FROM temp_devices WHERE is_active = 1'); return 'temp_devices'; });
$run('Query pembacaan suhu hari ini', static function () { Database::fetchAll('SELECT COUNT(*) AS n FROM temp_readings WHERE measured_at >= ? AND measured_at < ?', [date('Y-m-d'), date('Y-m-d', strtotime('+1 day'))]); return 'temp_readings'; });
$run('Query status jadwal hari ini', static function () { Database::fetchAll('SELECT st.status, COUNT(*) AS n FROM temp_schedule_status st WHERE st.check_date = ? GROUP BY st.status', [date('Y-m-d')]); return 'temp_schedule_status'; });
$run('Query alarm belum diakui', static function () { Database::fetchValue('SELECT COUNT(*) FROM temp_alarms WHERE acknowledged_at IS NULL'); return 'temp_alarms'; });
$run('Query data grafik suhu/RH', static function () { Database::fetchAll('SELECT r.device_id, r.device_code, r.measured_at, r.final_temperature AS t, r.final_humidity AS h, s.id AS sid, s.name AS sname, s.temp_warn, s.temp_max, s.hum_warn, s.hum_max FROM temp_readings r JOIN temp_devices d ON d.id=r.device_id JOIN temp_standards s ON s.id=d.standard_id WHERE r.measured_at >= ? AND r.measured_at < DATE_ADD(?, INTERVAL 1 DAY) ORDER BY r.measured_at LIMIT 10', [date('Y-m-d', strtotime('-6 days')) . ' 00:00:00', date('Y-m-d')]); return 'JOIN device/standard'; });
$run('Query daftar alarm + nama alat + admin pengaku', static function () { Database::fetchAll('SELECT a.id, a.kind, a.level, a.value, a.threshold, a.occurred_at, a.acknowledged_at, d.code AS dcode, d.name AS dname, ad.full_name AS ackby FROM temp_alarms a JOIN temp_devices d ON d.id = a.device_id LEFT JOIN admins ad ON ad.id = a.acknowledged_by_admin_id ORDER BY a.occurred_at DESC, a.id DESC LIMIT 1'); return 'query halaman alarm'; });
$run('Query rekap alarm harian', static function () { Database::fetchAll("SELECT SUBSTR(CAST(a.occurred_at AS CHAR), 1, 10) AS d, SUM(CASE WHEN a.level = 'WASPADA' THEN 1 ELSE 0 END) AS waspada, SUM(CASE WHEN a.level = 'BAHAYA' THEN 1 ELSE 0 END) AS bahaya FROM temp_alarms a WHERE a.occurred_at >= ? AND a.occurred_at < DATE_ADD(?, INTERVAL 1 DAY) GROUP BY SUBSTR(CAST(a.occurred_at AS CHAR), 1, 10) ORDER BY 1 DESC LIMIT 31", [date('Y-m-01'), date('Y-m-d')]); return 'rekap alarm harian'; });
$run('Query data OCR yang perlu koreksi', static function () { Database::fetchAll("SELECT id, device_code, measured_at, ocr_temperature, ocr_humidity, final_temperature, final_humidity, temp_status, humidity_status, correction_note FROM temp_readings WHERE temp_status = 'PERLU_KOREKSI' OR humidity_status = 'PERLU_KOREKSI' ORDER BY measured_at DESC LIMIT 1"); return 'daftar koreksi'; });
$run('Query riwayat koreksi OCR', static function () { Database::fetchAll('SELECT c.created_at, c.old_temperature, c.old_humidity, c.new_temperature, c.new_humidity, c.reason, r.device_code, r.measured_at, r.ocr_temperature, r.ocr_humidity, COALESCE(a.full_name, au.full_name) AS who FROM temp_reading_corrections c JOIN temp_readings r ON r.id = c.reading_id LEFT JOIN admins a ON a.id = c.admin_id LEFT JOIN api_users au ON au.id = c.api_user_id ORDER BY c.id DESC LIMIT 1'); return 'riwayat koreksi'; });
if ($failed) { echo "\n{$failed} query gagal. Kirim keluaran ini untuk menentukan perbaikan skema/query.\n"; exit(1); }
echo "\nSemua query diagnostik lulus. Ini belum menguji alur UI browser atau OCR eksternal.\n";
