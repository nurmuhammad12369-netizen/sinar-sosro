<?php
declare(strict_types=1);

/**
 * Penyimpanan sesi PHP di database bersama (MySQL/TiDB).
 * Diperlukan di Vercel: container/file system tidak persisten dan tiap request bisa masuk ke instance berbeda,
 * sehingga sesi berbasis file (/tmp) hilang saat berpindah halaman dan memaksa login ulang.
 */
final class DbSessionHandler implements SessionHandlerInterface
{
    private static bool $ensured = false;

    private static function ensureTable(): void
    {
        if (self::$ensured) {
            return;
        }
        Database::execute('CREATE TABLE IF NOT EXISTS app_sessions (
            id VARCHAR(128) NOT NULL PRIMARY KEY,
            data MEDIUMTEXT NOT NULL,
            last_activity INT UNSIGNED NOT NULL,
            KEY idx_app_sessions_last_activity (last_activity)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        self::$ensured = true;
    }

    private static function missingTable(Throwable $e): bool
    {
        return $e instanceof PDOException && $e->getCode() === '42S02';
    }

    public function open(string $path, string $name): bool
    {
        // Jangan jalankan DDL di setiap request (Vercel = 1 proses baru per request dingin) agar tidak tambah round-trip.
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        try {
            $v = Database::fetchValue('SELECT data FROM app_sessions WHERE id = ?', [$id]);
            return $v === null ? '' : (string)$v;
        } catch (Throwable $e) {
            if (self::missingTable($e)) {
                try {
                    self::ensureTable();
                    $v = Database::fetchValue('SELECT data FROM app_sessions WHERE id = ?', [$id]);
                    return $v === null ? '' : (string)$v;
                } catch (Throwable $e2) {
                    log_error($e2, 'session');
                    return '';
                }
            }
            log_error($e, 'session');
            return '';
        }
    }

    public function write(string $id, string $data): bool
    {
        try {
            Database::execute(
                'INSERT INTO app_sessions (id, data, last_activity) VALUES (?,?,?)
                 ON DUPLICATE KEY UPDATE data = VALUES(data), last_activity = VALUES(last_activity)',
                [$id, $data, time()]
            );
            return true;
        } catch (Throwable $e) {
            if (self::missingTable($e)) {
                try {
                    self::ensureTable();
                    Database::execute(
                        'INSERT INTO app_sessions (id, data, last_activity) VALUES (?,?,?)
                         ON DUPLICATE KEY UPDATE data = VALUES(data), last_activity = VALUES(last_activity)',
                        [$id, $data, time()]
                    );
                    return true;
                } catch (Throwable $e2) {
                    log_error($e2, 'session');
                    return false;
                }
            }
            log_error($e, 'session');
            return false;
        }
    }

    public function destroy(string $id): bool
    {
        try {
            Database::execute('DELETE FROM app_sessions WHERE id = ?', [$id]);
            return true;
        } catch (Throwable $e) {
            if (self::missingTable($e)) {
                return true;
            }
            log_error($e, 'session');
            return false;
        }
    }

    public function gc(int $max_lifetime): int|false
    {
        try {
            return Database::execute('DELETE FROM app_sessions WHERE last_activity < ?', [time() - $max_lifetime]);
        } catch (Throwable $e) {
            if (self::missingTable($e)) {
                return 0;
            }
            log_error($e, 'session');
            return 0;
        }
    }
}
