<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PATH', BASE_PATH . '/app');

require_once APP_PATH . '/core/helpers.php';
foreach (['Database', 'Session', 'Csrf', 'Flash', 'Settings', 'Audit', 'Auth', 'Paginator'] as $cls) {
    require_once APP_PATH . '/core/' . $cls . '.php';
}

foreach (['MasterCrud'] as $cls) {
    require_once APP_PATH . '/core/' . $cls . '.php';
}
// Kelas layanan (StockService, Qty, Idempotency, ShiftService, ...) dimuat otomatis dari app/services/<NamaKelas>.php
spl_autoload_register(function (string $cls): void {
    if (preg_match('/^[A-Za-z]+$/', $cls) && is_file(APP_PATH . '/services/' . $cls . '.php')) {
        require_once APP_PATH . '/services/' . $cls . '.php';
    }
});

date_default_timezone_set((string)config('app.timezone'));
mb_internal_encoding('UTF-8');

error_reporting(E_ALL);
ini_set('display_errors', config('app.debug') ? '1' : '0');
ini_set('log_errors', '1');

set_error_handler(function (int $severity, string $message, string $file, int $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    if ($severity & (E_DEPRECATED | E_USER_DEPRECATED)) {
        log_error('DEPRECATED: ' . $message . ' @ ' . basename($file) . ':' . $line);   // dicatat, tidak menghentikan halaman
        return true;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(function (Throwable $e) {
    log_error($e);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    if (defined('API_MODE')) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode(['success' => false, 'message' => 'Terjadi kesalahan pada server.', 'errors' => ['messages' => ['Hubungi administrator.']]], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    $msg = ($e instanceof RuntimeException) ? $e->getMessage() : 'Terjadi kesalahan pada server. Hubungi administrator.';
    if (config('app.debug')) {
        echo '<pre>' . e((string)$e) . '</pre>';
        exit;
    }
    abort_page(500, $msg);
});

if (PHP_SAPI !== 'cli' && !defined('API_MODE')) {   // API memakai token Bearer, bukan sesi/cookie
    send_security_headers();
    Session::start();
}
