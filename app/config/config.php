<?php
// Konfigurasi terpusat. JANGAN edit file ini untuk kredensial:
// salin nilai yang ingin diubah ke app/config/config.local.php (lihat config.sample.php).
// config.local.php tidak boleh masuk repository publik.
$defaults = [
    'app' => [
        'name'     => 'SINAR SOSRO — WAREHOUSE & TEMPERATURE MONITORING SYSTEM',
        'short'    => 'Sinar Sosro WMS',
        'company'  => 'PT. SINAR SOSRO GUNUNG SLAMAT',
        'debug'    => false,
        'timezone' => 'Asia/Jakarta',
        // Awalan URL ke folder public/. Bila memakai virtual host yang menunjuk ke public/, isi ''.
        'base_url'     => '/sinar_sosro_gudang/public',
        'api_base_url' => '/sinar_sosro_gudang/public/api/v1',
    ],
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'sinar_sosro_gudang',
        'user'    => 'root',   // bawaan XAMPP; disarankan membuat user khusus (lihat INSTALLATION.md)
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],
    'session' => [
        'name'             => 'SSGSESS',
        'idle_timeout'     => 1800,   // detik tanpa aktivitas
        'absolute_timeout' => 28800,  // 8 jam sejak login
    ],
    'security' => [
        'login_max_attempts' => 5,    // dipakai bila belum ada di app_settings
        'login_lock_minutes' => 15,
        'min_password_length' => 8,
    ],
    'log' => [
        'dir' => BASE_PATH . '/storage/logs',
    ],
];

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $defaults = array_replace_recursive($defaults, require $local);
}
return $defaults;
