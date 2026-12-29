<?php
declare(strict_types=1);

final class Session
{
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
        session_name((string)config('session.name'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        self::validate();
    }

    private static function validate(): void
    {
        $fp = hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if (isset($_SESSION['_fp']) && !hash_equals((string)$_SESSION['_fp'], $fp)) {
            self::destroy();
            return;
        }
        $_SESSION['_fp'] = $fp;

        if (!empty($_SESSION['admin_id'])) {
            $now  = time();
            $idle = (int)config('session.idle_timeout');
            $abs  = (int)config('session.absolute_timeout');
            $last = (int)($_SESSION['_last'] ?? $now);
            $born = (int)($_SESSION['_login_at'] ?? $now);
            if (($now - $last) > $idle || ($now - $born) > $abs) {
                self::destroy();
                Flash::add('warning', 'Sesi berakhir. Silakan login kembali.');
                return;
            }
            $_SESSION['_last'] = $now;
        }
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
        $_SESSION['_fp'] = hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }
}
