<?php
declare(strict_types=1);

final class Auth
{
    /** Hash bcrypt acak untuk menyamakan waktu respons saat email tidak ditemukan. */
    private const DUMMY_HASH = '$2y$12$l05C0bblZw3ehSIRg3jS2eMBCL9PO9w08SSDRqZKVn6/r2yJGN2cS';
    private const INITIAL_PASSWORD = 'SGSPANDAAN';

    private static bool $loaded = false;
    private static ?array $user = null;

    public static function user(): ?array
    {
        if (self::$loaded) {
            return self::$user;
        }
        self::$loaded = true;
        $id = (int)($_SESSION['admin_id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $row = Database::fetchOne('SELECT id, email, full_name, must_change_password, is_active FROM admins WHERE id = ?', [$id]);
        if (!$row || !(int)$row['is_active']) {
            Session::destroy();
            return null;
        }
        self::$user = $row;
        return $row;
    }

    private static function settingInt(string $key, string $cfgKey): int
    {
        return max(1, (int)Settings::get($key, config($cfgKey)));
    }

    private static function recordAttempt(string $email, bool $ok): void
    {
        Database::execute('INSERT INTO login_attempts (email, ip_address, success) VALUES (?,?,?)', [mb_substr($email, 0, 190), client_ip(), $ok ? 1 : 0]);
        if (random_int(1, 100) === 1) {
            Database::execute('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 30 DAY)');
        }
    }

    /** @return array{ok:bool,error:?string} */
    public static function attempt(string $email, string $password): array
    {
        $generic = 'Email atau password salah.';
        $email = mb_strtolower(trim($email));
        $max   = self::settingInt('login_max_attempts', 'security.login_max_attempts');
        $lock  = self::settingInt('login_lock_minutes', 'security.login_lock_minutes');

        if ($email === '' || $password === '' || mb_strlen($email) > 190 || strlen($password) > 1024
            || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => $generic];
        }

        // Batas per IP (lebih longgar dari batas per akun).
        $ipFails = (int)Database::fetchValue(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND success = 0 AND attempted_at > (NOW() - INTERVAL ' . (int)$lock . ' MINUTE)',
            [client_ip()]
        );
        if ($ipFails >= $max * 3) {
            return ['ok' => false, 'error' => 'Terlalu banyak percobaan login dari perangkat ini. Coba lagi dalam ' . $lock . ' menit.'];
        }

        $admin = Database::fetchOne('SELECT id, email, password_hash, is_active, failed_attempts, locked_until,
                                            (locked_until IS NOT NULL AND locked_until > NOW()) AS is_locked,
                                            GREATEST(1, CEIL(TIMESTAMPDIFF(SECOND, NOW(), locked_until) / 60)) AS lock_left
                                     FROM admins WHERE email = ?', [$email]);

        if ($admin && (int)$admin['is_locked'] === 1) {
            self::recordAttempt($email, false);
            return ['ok' => false, 'error' => 'Akun dikunci sementara karena terlalu banyak percobaan. Coba lagi dalam ' . (int)$admin['lock_left'] . ' menit.'];
        }

        $hash = $admin['password_hash'] ?? self::DUMMY_HASH;
        $pwOk = password_verify($password, $hash);

        if (!$admin || !$pwOk || !(int)$admin['is_active']) {
            self::recordAttempt($email, false);
            if ($admin) {
                Database::execute('UPDATE admins SET failed_attempts = failed_attempts + 1 WHERE id = ?', [$admin['id']]);
                $fails = (int)Database::fetchValue('SELECT failed_attempts FROM admins WHERE id = ?', [$admin['id']]);
                if ($fails >= $max) {
                    Database::execute('UPDATE admins SET failed_attempts = 0, locked_until = (NOW() + INTERVAL ' . (int)$lock . ' MINUTE) WHERE id = ?', [$admin['id']]);
                    Audit::log('LOGIN_LOCKED', 'admins', (int)$admin['id'], 'Akun dikunci ' . $lock . ' menit setelah ' . $max . ' kegagalan login',
                        null, null, ['type' => 'SYSTEM', 'id' => null, 'label' => $email]);
                    return ['ok' => false, 'error' => 'Terlalu banyak percobaan. Akun dikunci selama ' . $lock . ' menit.'];
                }
            }
            return ['ok' => false, 'error' => $generic];
        }

        // ---- Sukses ----
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            Database::execute('UPDATE admins SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $admin['id']]);
        }
        Database::execute('UPDATE admins SET failed_attempts = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?', [$admin['id']]);
        self::recordAttempt($email, true);

        Session::regenerate();      // cegah session fixation
        Csrf::rotate();
        $_SESSION['admin_id']    = (int)$admin['id'];
        $_SESSION['admin_email'] = $admin['email'];
        $_SESSION['_login_at']   = time();
        $_SESSION['_last']       = time();
        self::$loaded = false;
        Audit::log('LOGIN', 'admins', (int)$admin['id'], 'Login berhasil');
        return ['ok' => true, 'error' => null];
    }

    public static function logout(): void
    {
        if (!empty($_SESSION['admin_id'])) {
            try {
                Audit::log('LOGOUT', 'admins', (int)$_SESSION['admin_id'], 'Logout');
            } catch (Throwable $e) {
                log_error($e);
            }
        }
        self::$user = null;
        self::$loaded = false;
        Session::destroy();
    }

    /** Aturan password baru yang sama untuk admin dan petugas. @return string[] */
    public static function passwordErrors(string $new, string $confirm): array
    {
        $errors = [];
        $min = max(8, (int)config('security.min_password_length'));
        if (strlen($new) < $min) {
            $errors[] = 'Password minimal ' . $min . ' karakter.';
        }
        if (strlen($new) > 72) {
            $errors[] = 'Password maksimal 72 karakter.';
        }
        if (!preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) {
            $errors[] = 'Password harus mengandung huruf dan angka.';
        }
        if (!hash_equals($new, $confirm)) {
            $errors[] = 'Konfirmasi password tidak sama.';
        }
        return $errors;
    }

    /** @return string[] daftar pesan error (kosong = berhasil) */
    public static function changePassword(int $adminId, string $current, string $new, string $confirm): array
    {
        $errors = [];
        $min = max(8, (int)config('security.min_password_length'));
        $row = Database::fetchOne('SELECT password_hash FROM admins WHERE id = ? AND is_active = 1', [$adminId]);
        if (!$row || !password_verify($current, $row['password_hash'])) {
            $errors[] = 'Password saat ini salah.';
        }
        if (strlen($new) < $min) {
            $errors[] = 'Password baru minimal ' . $min . ' karakter.';
        }
        if (strlen($new) > 72) {
            $errors[] = 'Password baru maksimal 72 karakter.';
        }
        if (!preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) {
            $errors[] = 'Password baru harus mengandung huruf dan angka.';
        }
        if (strcasecmp($new, self::INITIAL_PASSWORD) === 0 || ($current !== '' && hash_equals($current, $new))) {
            $errors[] = 'Password baru tidak boleh sama dengan password lama atau password awal.';
        }
        if (!hash_equals($new, $confirm)) {
            $errors[] = 'Konfirmasi password tidak sama.';
        }
        if ($errors) {
            return $errors;
        }
        Database::execute('UPDATE admins SET password_hash = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?',
            [password_hash($new, PASSWORD_DEFAULT), $adminId]);
        Session::regenerate();
        Csrf::rotate();
        self::$loaded = false;
        Audit::log('PASSWORD_CHANGED', 'admins', $adminId, 'Password admin diganti');   // tanpa nilai password
        return [];
    }
}
