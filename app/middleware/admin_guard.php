<?php
declare(strict_types=1);
/**
 * Wajib di-require di SETIAP halaman admin (kecuali login).
 * Variabel opsional sebelum require: $allowWhileMustChange = true (khusus halaman ganti password).
 */
require_once dirname(__DIR__) . '/core/bootstrap.php';
// Helper tampilan dipakai lintas halaman (html_select, opts_*); muat sekali di sini agar tidak ada halaman yang lupa.
require_once dirname(__DIR__) . '/core/stock_ui.php';
require_once dirname(__DIR__) . '/core/temp_ui.php';
require_once dirname(__DIR__) . '/core/print_ui.php';

$__admin = Auth::user();
if ($__admin === null) {
    $uri  = (string)($_SERVER['REQUEST_URI'] ?? '');
    $next = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') ? '?next=' . rawurlencode($uri) : '';
    redirect('login.php' . $next);
}
if ((int)$__admin['must_change_password'] === 1 && empty($allowWhileMustChange)) {
    redirect('change-password.php');
}
$ADMIN = $__admin;
