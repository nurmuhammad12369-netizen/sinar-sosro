<?php
declare(strict_types=1);
/**
 * Periksa stok minimum/maksimum dan kedaluwarsa, lalu buat notifikasi.
 * Jalankan manual:  C:\xampp\php\php.exe C:\xampp\htdocs\sinar_sosro_gudang\scripts\check_stock_alerts.php
 * Atau jadwalkan di Windows Task Scheduler (mis. setiap hari 07:00).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require dirname(__DIR__) . '/app/core/bootstrap.php';
$r = StockAlerts::run();
echo 'Selesai. Minimum: ' . $r['min'] . ', maksimum: ' . $r['max'] . ', kedaluwarsa: ' . $r['expired'] . ', segera kedaluwarsa: ' . $r['soon'] . PHP_EOL;
