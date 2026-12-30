<?php
declare(strict_types=1);

require_once __DIR__ . '/DbSessionHandler.php';

/**
 * Sesi login disimpan di database bersama agar tetap ada saat pindah halaman / berpindah instance Vercel.
 * Tidak ada idle timeout, absolute timeout, atau validasi User-Agent yang memaksa login ulang.
 */
final class Session
{
    private const COOKIE_LIFETIME = 86400 * 30;   // 30 hari; tidak ada batasan jam login

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (config('security.trust_proxy', false) && $forwardedProto === 'https');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string)self::COOKIE_LIFETIME);
        session_name((string)config('session.name'));
        session_set_cookie_params([
            'lifetime' => self::COOKIE_LIFETIME,
            'path'     => '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_set_save_handler(new DbSessionHandler(), true);
        session_start();
    }

    public static function regenerate(): void
    {
        session_regenerate_id(true);
    }

    /** Hapus sesi sepenuhnya lalu mulai sesi kosong baru (ID baru). */
    public static function destroy(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $p['path'],
                'domain'   => $p['domain'],
                'secure'   => $p['secure'],
                'httponly' => $p['httponly'],
                'samesite' => 'Lax',
            ]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        session_start();
        session_regenerate_id(true);
    }
}
