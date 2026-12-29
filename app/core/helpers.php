<?php
declare(strict_types=1);

function config(string $key, $default = null)
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require APP_PATH . '/config/config.php';
    }
    $v = $cfg;
    foreach (explode('.', $key) as $part) {
        if (!is_array($v) || !array_key_exists($part, $v)) {
            return $default;
        }
        $v = $v[$part];
    }
    return $v;
}

/** Escape output HTML (anti-XSS). */
function e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    return rtrim((string)config('app.base_url'), '/') . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    return url('assets/' . ltrim($path, '/'));
}

function redirect(string $path): void
{
    $target = (preg_match('#^(https?:)?//#i', $path) || ($path !== '' && $path[0] === '/')) ? $path : url($path);
    header('Location: ' . $target);
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function client_ip(): string
{
    if (config('security.trust_proxy', false)) {
        $fwd = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($fwd !== '') {
            $first = trim(explode(',', $fwd)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                return substr($first, 0, 45);
            }
        }
    }
    // Bawaan LAN pabrik tanpa proxy: abaikan X-Forwarded-For kecuali TRUST_PROXY=1.
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

function input_str(string $key, int $max = 255, string $source = 'post'): string
{
    $src = $source === 'get' ? $_GET : $_POST;
    $v = $src[$key] ?? '';
    if (!is_string($v)) {
        return '';
    }
    $v = trim($v);
    return mb_substr($v, 0, $max, 'UTF-8');
}

/** Validasi tanggal Y-m-d; kembalikan string valid atau ''. */
function valid_date(string $s): string
{
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : '';
}

// ---------- Format Indonesia ----------
function fmt_number($n, int $decimals = 0): string
{
    if ($n === null || $n === '') {
        return '-';
    }
    return number_format((float)$n, $decimals, ',', '.');
}

/** Kuantitas: tampilkan desimal hanya bila ada pecahan (maks 3). */
function fmt_qty($n): string
{
    if ($n === null || $n === '') {
        return '-';
    }
    $f = (float)$n;
    $dec = (abs($f - round($f)) < 0.0005) ? 0 : 3;
    $out = number_format($f, $dec, ',', '.');
    if ($dec > 0) {   // buang nol di belakang koma saja; angka bulat (250, 1.000) tidak boleh dipotong
        $out = rtrim(rtrim($out, '0'), ',');
    }
    return $out !== '' ? $out : '0';
}

function month_name(int $m, bool $short = false): string
{
    $long = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $abbr = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    return $short ? ($abbr[$m] ?? '') : ($long[$m] ?? '');
}

function day_name(int $n): string
{
    // 1=Senin ... 7=Minggu (format 'N')
    $d = [1 => 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
    return $d[$n] ?? '';
}

function fmt_date(?string $s, bool $short = false): string
{
    if (!$s) {
        return '-';
    }
    $t = strtotime($s);
    if ($t === false) {
        return '-';
    }
    return (int)date('j', $t) . ' ' . month_name((int)date('n', $t), $short) . ' ' . date('Y', $t);
}

function fmt_datetime(?string $s): string
{
    if (!$s) {
        return '-';
    }
    $t = strtotime($s);
    if ($t === false) {
        return '-';
    }
    return (int)date('j', $t) . ' ' . month_name((int)date('n', $t), true) . ' ' . date('Y', $t) . ' ' . date('H.i', $t);
}

function today_long(): string
{
    $t = time();
    return day_name((int)date('N', $t)) . ', ' . (int)date('j', $t) . ' ' . month_name((int)date('n', $t)) . ' ' . date('Y', $t);
}

// ---------- Logging & error ----------
function log_error($e, string $channel = 'app'): void
{
    try {
        $msg = ($e instanceof Throwable)
            ? get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()
            : (string)$e;
        if (config('log.stderr', false)) {
            @error_log('[' . $channel . '] ' . $msg);
            return;
        }
        $dir = (string)config('log.dir');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/' . $channel . '-' . date('Y-m-d') . '.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL, FILE_APPEND | LOCK_EX);
    } catch (Throwable $ignored) {
        // jangan sampai logging menjatuhkan aplikasi
    }
}

function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'");
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
}

function abort_page(int $code, string $message): void
{
    http_response_code($code);
    $title = e($message);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>' . $code . '</title>'
       . '<link rel="stylesheet" href="' . e(asset('css/app.css')) . '">'
       . '<body class="plain-page"><div class="plain-box"><h1>' . $code . '</h1><p>' . $title . '</p>'
       . '<p><a class="btn btn-primary" href="' . e(url('index.php')) . '">Kembali</a></p></div></body></html>';
    exit;
}

// ---------- Ikon SVG kecil (inline, tanpa file eksternal) ----------
/** Ikon sidebar per kunci menu (bila item menu tidak menyebut 'icon' sendiri). */
function menu_icon_name(string $key): string
{
    static $map = [
        'dashboard' => 'home', 'master-stok' => 'stock', 'saldo-awal' => 'wallet', 'penerimaan' => 'inbox', 'pengeluaran' => 'outbox', 'transfer' => 'swap',
        'repacking' => 'repeat', 'opname' => 'clipboard', 'riwayat' => 'history', 'riwayat-bulan' => 'calendar', 'cari-qr' => 'qr',
        'm-bahan' => 'cube', 'm-gudang' => 'warehouse', 'm-supplier' => 'building', 'm-wadah' => 'layers', 'm-satuan' => 'scale', 'm-shift' => 'clock',
        'm-lokasi' => 'pin', 'm-alat' => 'thermo', 'm-standar' => 'gauge', 'm-jadwal' => 'calendar',
        't-dashboard' => 'chart', 't-harian' => 'list', 't-laporan-harian' => 'file', 't-bulanan' => 'calendar', 't-alarm' => 'bell', 't-koreksi' => 'edit',
        'laporan' => 'file', 'notifikasi' => 'bell', 'audit-log' => 'shield', 'riwayat-login' => 'key', 'petugas' => 'users', 'pengaturan-api' => 'code',
        'pengaturan' => 'gear', 'impor' => 'upload', 'backup' => 'database', 'profil' => 'user',
    ];
    return $map[$key] ?? 'dot';
}

function icon(string $name): string
{
    $paths = [
        'home'   => 'M3 11l9-8 9 8M5 10v10h5v-6h4v6h5V10',
        'shield' => 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z',
        'key'    => 'M14 10a4 4 0 1 0-3.9 4H12l1 1h2v2h2v2h3v-3l-6.1-6.1A4 4 0 0 0 14 10zM7 9h.01',
        'logout' => 'M15 7V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2v-2M10 12h11M18 9l3 3-3 3',
        'menu'   => 'M4 6h16M4 12h16M4 18h16',
        'stock' => 'M21 8l-9-5-9 5v8l9 5 9-5zM3 8l9 5 9-5M12 13v8',
        'wallet' => 'M3 7a2 2 0 0 1 2-2h13v4M3 7v10a2 2 0 0 0 2 2h14a1 1 0 0 0 1-1v-9a1 1 0 0 0-1-1H5a2 2 0 0 1-2-2zM16 14h.01',
        'inbox' => 'M4 13l2-8h12l2 8M4 13v6h16v-6M4 13h5l1 2h4l1-2h5',
        'outbox' => 'M12 3v10M8 7l4-4 4 4M4 13v6h16v-6',
        'swap' => 'M4 8h13M14 4l4 4-4 4M20 16H7M10 12l-4 4 4 4',
        'repeat' => 'M17 3l4 4-4 4M3 11V9a2 2 0 0 1 2-2h16M7 21l-4-4 4-4M21 13v2a2 2 0 0 1-2 2H3',
        'clipboard' => 'M9 4h6a1 1 0 0 1 1 1v1H8V5a1 1 0 0 1 1-1zM8 6H6a1 1 0 0 0-1 1v13a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V7a1 1 0 0 0-1-1h-2M9 14l2 2 4-4',
        'history' => 'M3 12a9 9 0 1 0 3-6.7L3 8M3 3v5h5M12 7v5l3 2',
        'calendar' => 'M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zM4 10h16M8 3v4M16 3v4',
        'qr' => 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h2v2h-2zM18 14h2v2M14 18h2v2M18 18h2v2',
        'cube' => 'M12 3l8 4.5v9L12 21l-8-4.5v-9zM4 7.5l8 4.5 8-4.5M12 12v9',
        'warehouse' => 'M3 10l9-6 9 6v10H3zM9 20v-6h6v6',
        'building' => 'M5 21V5a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v16M15 9h3a1 1 0 0 1 1 1v11M3 21h18M9 8h2M9 12h2M9 16h2',
        'layers' => 'M12 3l9 5-9 5-9-5zM3 13l9 5 9-5M3 17l9 5 9-5',
        'scale' => 'M12 4v16M5 8h14M5 8l-2 6a3 3 0 0 0 4 0zM19 8l-2 6a3 3 0 0 0 4 0zM8 20h8',
        'clock' => 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM12 7v5l3 2',
        'pin' => 'M12 21s7-6.2 7-11a7 7 0 0 0-14 0c0 4.8 7 11 7 11zM12 7.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5z',
        'thermo' => 'M14 14.8V5a2 2 0 0 0-4 0v9.8a4 4 0 1 0 4 0zM12 9v7',
        'gauge' => 'M4 16a8 8 0 1 1 16 0M12 16l4-5M7 20h10',
        'chart' => 'M4 20V4M4 20h16M8 16v-4M12 16V8M16 16v-6',
        'list' => 'M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01',
        'file' => 'M7 3h7l5 5v12a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1zM14 3v5h5M9 13h6M9 17h6',
        'bell' => 'M6 17v-6a6 6 0 0 1 12 0v6l2 2H4zM10 21a2 2 0 0 0 4 0',
        'edit' => 'M4 20h4l10-10-4-4L4 16zM13 7l4 4',
        'users' => 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM2.5 20a6.5 6.5 0 0 1 13 0M16 4.3a3.5 3.5 0 0 1 0 6.4M18 14a6 6 0 0 1 3.5 6',
        'code' => 'M8 8l-4 4 4 4M16 8l4 4-4 4M13.5 5l-3 14',
        'gear' => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM4 12h2M18 12h2M12 4v2M12 18v2M6.3 6.3l1.4 1.4M16.3 16.3l1.4 1.4M6.3 17.7l1.4-1.4M16.3 7.7l1.4-1.4',
        'upload' => 'M12 16V4M8 8l4-4 4 4M4 16v4h16v-4',
        'database' => 'M12 3c4.4 0 8 1.3 8 3s-3.6 3-8 3-8-1.3-8-3 3.6-3 8-3zM4 6v6c0 1.7 3.6 3 8 3s8-1.3 8-3V6M4 12v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6',
        'user' => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21a8 8 0 0 1 16 0',
        'search' => 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM21 21l-4.3-4.3',
        'plus'   => 'M12 5v14M5 12h14',
        'chevron' => 'M6 9l6 6 6-6',
        'crumb'  => 'M9 6l6 6-6 6',
        'dot'    => 'M12 12h.01',
    ];
    $d = $paths[$name] ?? $paths['dot'];
    return '<svg class="ico" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>';
}

// ---------- Angka input (format Indonesia) ----------
/** "1.500,5" -> "1500.5"; "300.000" -> "300000"; "1.5" -> "1.5". Kembalikan null bila tidak valid/kosong. */
function parse_decimal(string $s): ?string
{
    $s = trim(str_replace([' ', "\xC2\xA0"], '', $s));
    if ($s === '') {
        return null;
    }
    if (str_contains($s, ',')) {
        // Format Indonesia: ribuan "." opsional, desimal ",". Contoh sah: 1.500,5  1500,5  0,25
        if (!preg_match('/^-?(\d{1,3}(\.\d{3})+|\d+),\d+$/', $s)) {
            return null;
        }
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
        $s = str_replace('.', '', $s);
    }
    return preg_match('/^-?\d+(\.\d+)?$/', $s) ? $s : null;
}

/** Nilai DB (mis. "300000.000") -> teks untuk kolom input ("300000"; desimal memakai koma). */
function dec_input($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    $s = (string)$v;
    if (str_contains($s, '.')) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    return str_replace('.', ',', $s);
}

function decimals_of(string $normalized): int
{
    $p = strpos($normalized, '.');
    return $p === false ? 0 : strlen($normalized) - $p - 1;
}

/**
 * Render halaman admin standar: header + isi + footer.
 * @param callable $body  fungsi tanpa argumen yang meng-echo isi halaman
 * @param string[] $extraScripts path relatif terhadap assets/ (mis. 'js/qr-label.js')
 */
function render_page(string $title, string $menu, callable $body, array $extraScripts = [], bool $minimal = false): void
{
    $ADMIN      = $GLOBALS['ADMIN'];
    $pageTitle  = $title;
    $activeMenu = $menu;
    require APP_PATH . '/views/header.php';
    $body();
    require APP_PATH . '/views/footer.php';
}

function self_path(): string
{
    $p = (string)strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
    return ($p !== '' && $p[0] === '/') ? $p : url('index.php');
}

/** Buat callable opsi select dari query yang mengembalikan kolom id dan label. */
function opts_from_sql(string $sql): callable
{
    return function () use ($sql): array {
        return array_column(Database::fetchAll($sql), 'label', 'id');
    };
}

require_once __DIR__ . '/material_icons.php';
