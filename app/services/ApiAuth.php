<?php
declare(strict_types=1);

/**
 * Autentikasi petugas aplikasi: token Bearer acak (hanya hash SHA-256 yang disimpan), masa berlaku terbatas,
 * dapat dicabut. Alamat IP LAN TIDAK dianggap identitas. Percobaan login dibatasi per username dan per IP.
 */
final class ApiAuth
{
    private const DUMMY_HASH = '$2y$12$l05C0bblZw3ehSIRg3jS2eMBCL9PO9w08SSDRqZKVn6/r2yJGN2cS';   // menyamakan waktu respons

    public static function login(string $username, string $password, ?string $device): array
    {
        $u = mb_strtolower(trim($username));
        $max  = max(1, (int)Settings::get('login_max_attempts', config('security.login_max_attempts')));
        $lock = max(1, (int)Settings::get('login_lock_minutes', config('security.login_lock_minutes')));
        $ident = 'api:' . mb_substr($u, 0, 60);

        $fu = (int)Database::fetchValue('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND success = 0 AND attempted_at > (NOW() - INTERVAL ' . $lock . ' MINUTE)', [$ident]);
        $fi = (int)Database::fetchValue('SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND success = 0 AND attempted_at > (NOW() - INTERVAL ' . $lock . ' MINUTE)', [client_ip()]);
        if ($fu >= $max || $fi >= $max * 3) {
            throw new ApiException('Terlalu banyak percobaan login. Coba lagi dalam ' . $lock . ' menit.', 429, [], ['Retry-After' => (string)($lock * 60)]);
        }
        $row = preg_match('/^[a-z0-9][a-z0-9._-]{2,59}$/', $u)
            ? Database::fetchOne('SELECT id, username, full_name, password_hash, is_active FROM api_users WHERE username = ?', [$u]) : null;
        $ok = password_verify($password, $row['password_hash'] ?? self::DUMMY_HASH) && $row && (int)$row['is_active'] === 1;
        Database::execute('INSERT INTO login_attempts (email, ip_address, success) VALUES (?,?,?)', [$ident, client_ip(), $ok ? 1 : 0]);
        if (!$ok) {
            if ($fu + 1 >= $max) {
                Audit::log('API_LOGIN_LOCKED', 'api_users', $row ? (int)$row['id'] : null, 'Login petugas dikunci sementara: ' . $u, null, null, ['type' => 'SYSTEM', 'id' => null, 'label' => $ident]);
            }
            throw new ApiException('Username atau password salah.', 401);
        }

        $token = bin2hex(random_bytes(32));
        $ttl = max(1, (int)Settings::get('api_token_ttl_hours', 12));
        $tid = Database::insert('INSERT INTO api_tokens (api_user_id, token_hash, device_label, ip_address, expires_at) VALUES (?,?,?,?, (NOW() + INTERVAL ' . $ttl . ' HOUR))',
            [$row['id'], hash('sha256', $token), $device !== null ? mb_substr($device, 0, 100) : null, client_ip()]);
        Database::execute('UPDATE api_users SET last_login_at = NOW() WHERE id = ?', [$row['id']]);
        if (random_int(1, 50) === 1) {
            Database::execute('DELETE FROM api_tokens WHERE expires_at < (NOW() - INTERVAL 7 DAY)');
        }
        Audit::log('API_LOGIN', 'api_users', (int)$row['id'], 'Login petugas: ' . $row['username'], null, ['perangkat' => $device !== null ? mb_substr($device, 0, 100) : null], ['type' => 'API', 'id' => (int)$row['id'], 'label' => $row['username']]);   // perangkat dicatat agar riwayat login tetap lengkap setelah token dibersihkan
        $exp = (string)Database::fetchValue('SELECT expires_at FROM api_tokens WHERE id = ?', [$tid]);
        return ['token' => $token, 'token_type' => 'Bearer', 'expires_at' => date('c', (int)strtotime($exp)),
                'user' => ['id' => (int)$row['id'], 'username' => $row['username'], 'full_name' => $row['full_name']]];
    }

    private static function bearer(): ?string
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if ($h === null && function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $k => $v) {
                if (strcasecmp((string)$k, 'Authorization') === 0) {
                    $h = $v;
                }
            }
        }
        if (is_string($h) && preg_match('/^Bearer\s+([A-Fa-f0-9]{64})$/', trim($h), $m)) {
            return strtolower($m[1]);
        }
        return null;
    }

    /** @return array{user:array,token_id:int,expires_at:string} atau melempar ApiException 401 */
    public static function authenticate(): array
    {
        $t = self::bearer();
        $fail = new ApiException('Token tidak ada, tidak valid, atau kedaluwarsa. Silakan login ulang.', 401, [], ['WWW-Authenticate' => 'Bearer']);
        if ($t === null) {
            throw $fail;
        }
        $r = Database::fetchOne('SELECT t.id AS token_id, t.expires_at, u.id, u.username, u.full_name, u.is_active
            FROM api_tokens t JOIN api_users u ON u.id = t.api_user_id WHERE t.token_hash = ? AND t.revoked_at IS NULL AND t.expires_at > NOW()', [hash('sha256', $t)]);
        if (!$r || (int)$r['is_active'] !== 1) {
            throw $fail;
        }
        Database::execute('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ? AND (last_used_at IS NULL OR last_used_at < (NOW() - INTERVAL 60 SECOND))', [$r['token_id']]);
        return ['user' => ['id' => (int)$r['id'], 'username' => $r['username'], 'full_name' => $r['full_name']], 'token_id' => (int)$r['token_id'],
                'expires_at' => date('c', (int)strtotime((string)$r['expires_at']))];
    }

    public static function revoke(int $tokenId, int $userId): void
    {
        Database::execute('UPDATE api_tokens SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL', [$tokenId]);
        Audit::log('API_LOGOUT', 'api_users', $userId, 'Logout petugas', null, null, ['type' => 'API', 'id' => $userId, 'label' => null]);
    }
}
