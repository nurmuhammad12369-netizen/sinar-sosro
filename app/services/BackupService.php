<?php
declare(strict_types=1);

/** Backup database ke file .sql memakai mysqldump (tersedia di XAMPP). Tanpa shell: argumen dikirim sebagai array. */
final class BackupService
{
    public static function dir(): string
    {
        $d = trim((string)Settings::get('backup_dir', ''));
        $d = $d !== '' ? $d : BASE_PATH . '/storage/backups';
        if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) {
            throw new RuntimeException('Folder backup tidak dapat dibuat: ' . $d);
        }
        if (!is_writable($d)) {
            throw new RuntimeException('Folder backup tidak dapat ditulis: ' . $d);
        }
        return rtrim($d, "/\\");
    }

    /** Cari mysqldump: config('backup.mysqldump') -> lokasi XAMPP umum -> PATH. */
    public static function dumpBinary(): string
    {
        $cfg = (string)config('backup.mysqldump', '');
        $cands = array_filter([$cfg, 'C:\\xampp\\mysql\\bin\\mysqldump.exe', 'D:\\xampp\\mysql\\bin\\mysqldump.exe', '/usr/bin/mysqldump', '/usr/bin/mariadb-dump', '/usr/local/bin/mysqldump']);
        foreach ($cands as $c) {
            if (is_file($c)) {
                return $c;
            }
        }
        return 'mysqldump';   // andalkan PATH
    }

    /** @return array{file:string,size:int} */
    public static function run(string $note = 'manual'): array
    {
        $dir = self::dir();
        $db = (string)config('db.name');
        $file = $dir . DIRECTORY_SEPARATOR . 'backup_' . $db . '_' . date('Ymd_His') . '.sql';
        $cmd = [self::dumpBinary(), '--host=' . config('db.host'), '--port=' . (int)config('db.port', 3306), '--user=' . config('db.user'),
                '--default-character-set=utf8mb4', '--single-transaction', '--routines', '--triggers', '--result-file=' . $file, $db];
        $env = array_merge(getenv() ?: [], ['MYSQL_PWD' => (string)config('db.pass', '')]);
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('mysqldump tidak dapat dijalankan. Atur lokasinya di app/config/config.local.php (backup.mysqldump).');
        }
        stream_get_contents($pipes[1]);
        $err = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || !is_file($file) || filesize($file) < 200) {
            if (is_file($file)) { @unlink($file); }
            throw new RuntimeException('Backup gagal' . ($err !== '' ? ': ' . mb_substr($err, 0, 300) : '.'));
        }
        self::prune($dir);
        Audit::log('DB_BACKUP', 'backup', null, 'Backup database (' . $note . '): ' . basename($file));
        return ['file' => basename($file), 'size' => (int)filesize($file)];
    }

    /** Hapus backup terlama; simpan sebanyak pengaturan backup_keep (minimal 1). */
    private static function prune(string $dir): void
    {
        $keep = max(1, (int)Settings::get('backup_keep', 14));
        $files = self::list();
        foreach (array_slice($files, $keep) as $f) {
            @unlink($dir . DIRECTORY_SEPARATOR . $f['name']);
        }
    }

    /** @return array<int,array{name:string,size:int,time:int}> terbaru dulu */
    public static function list(): array
    {
        $dir = self::dir();
        $out = [];
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . 'backup_*.sql') as $p) {
            $out[] = ['name' => basename($p), 'size' => (int)filesize($p), 'time' => (int)filemtime($p)];
        }
        usort($out, fn($a, $b) => $b['time'] <=> $a['time'] ?: strcmp($b['name'], $a['name']));
        return $out;
    }

    /** Nama berkas valid (cegah path traversal). */
    public static function validName(string $n): bool
    {
        return (bool)preg_match('/^backup_[A-Za-z0-9_]+_\d{8}_\d{6}\.sql$/', $n);
    }
}
