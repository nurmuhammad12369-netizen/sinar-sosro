<?php
// Konfigurasi terpusat. JANGAN edit file ini untuk kredensial:
// salin nilai yang ingin diubah ke app/config/config.local.php (lihat config.sample.php).
// config.local.php tidak boleh masuk repository publik.
$env = static function (string $key, string $default): string {
    $v = getenv($key);
    return ($v !== false) ? $v : $default;
};
$envBool = static function (string $key, bool $default): bool {
    $v = getenv($key);
    if ($v === false) {
        return $default;
    }
    $parsed = filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $parsed ?? $default;
};

$baseUrl = $env('APP_BASE_URL', '/sinar_sosro_gudang/public');
$apiBaseUrl = $env('APP_API_BASE_URL', rtrim($baseUrl, '/') . '/api/v1');

$defaults = [
    'app' => [
        'name'         => 'SINAR SOSRO — WAREHOUSE & TEMPERATURE MONITORING SYSTEM',
        'short'        => 'Sinar Sosro WMS',
        'company'      => 'PT. SINAR SOSRO GUNUNG SLAMAT',
        'debug'        => $envBool('APP_DEBUG', false),
        'timezone'     => $env('APP_TIMEZONE', 'Asia/Jakarta'),
        // Awalan URL ke folder public/. Bila memakai virtual host/Vercel yang menunjuk ke public/, isi ''.
        'base_url'     => $baseUrl,
        'api_base_url' => $apiBaseUrl,
    ],
    'db' => [
        'host'       => $env('DB_HOST', '127.0.0.1'),
        'port'       => (int)$env('DB_PORT', '3306'),
        'name'       => $env('DB_NAME', 'sinar_sosro_gudang'),
        'user'       => $env('DB_USER', 'root'),   // bawaan XAMPP; disarankan membuat user khusus di produksi
        'pass'       => $env('DB_PASS', ''),
        'charset'    => $env('DB_CHARSET', 'utf8mb4'),
        'ssl_ca'     => $env('DB_SSL_CA', ''),
        'ssl_verify' => $envBool('DB_SSL_VERIFY', true),
    ],
    'session' => [
        // Sesi disimpan di tabel app_sessions (DB bersama) dan tidak memiliki batas waktu login.
        'name'             => $env('SESSION_NAME', 'SSGSESS'),
        'cookie_lifetime'  => 86400 * 30,   // 30 hari; tetap aktif selama dipakai, tanpa batasan jam
    ],
    'security' => [
        'login_max_attempts'  => (int)$env('LOGIN_MAX_ATTEMPTS', '5'),    // dipakai bila belum ada di app_settings
        'login_lock_minutes'  => (int)$env('LOGIN_LOCK_MINUTES', '15'),
        'min_password_length' => (int)$env('MIN_PASSWORD_LENGTH', '8'),
        // Aktifkan hanya bila berjalan di belakang reverse proxy tepercaya (mis. Vercel).
        'trust_proxy'         => $envBool('TRUST_PROXY', false),
    ],
    'log' => [
        'dir'    => BASE_PATH . '/storage/logs',
        'stderr' => $envBool('APP_LOG_STDERR', false),
    ],
];

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $defaults = array_replace_recursive($defaults, require $local);
}
return $defaults;
