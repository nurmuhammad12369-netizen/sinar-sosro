<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

$dl = (string)($_GET['download'] ?? '');
if ($dl !== '') {
    $path = BackupService::dir() . DIRECTORY_SEPARATOR . $dl;
    if (!BackupService::validName($dl) || !is_file($path)) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    Audit::log('DB_BACKUP_DOWNLOAD', 'backup', null, 'Unduh backup: ' . $dl);
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $dl . '"');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}
if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'run') {
            $r = BackupService::run('manual oleh ' . ($ADMIN['full_name'] ?? 'admin'));
            Flash::add('success', 'Backup berhasil: ' . $r['file'] . ' (' . number_format($r['size'] / 1024, 0, ',', '.') . ' KB).');
        } elseif ($act === 'delete') {
            $n = (string)($_POST['name'] ?? '');
            $p = BackupService::dir() . DIRECTORY_SEPARATOR . $n;
            if (BackupService::validName($n) && is_file($p) && @unlink($p)) { Audit::log('DB_BACKUP_DELETE', 'backup', null, 'Hapus backup: ' . $n); Flash::add('success', 'Backup dihapus.'); }
            else { Flash::add('error', 'Backup tidak dapat dihapus.'); }
        }
    } catch (Throwable $e) { log_error($e); Flash::add('error', $e->getMessage()); }
    redirect(self_path());
}
try { $dir = BackupService::dir(); $files = BackupService::list(); $err = ''; } catch (Throwable $e) { $dir = ''; $files = []; $err = $e->getMessage(); }

render_page('Backup Database', 'backup', function () use ($dir, $files, $err) { ?>
    <?php if ($err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endif; ?>
    <section class="card"><h2 class="card-title">Backup sekarang</h2>
        <p>Folder tujuan: <code><?= e($dir ?: '-') ?></code> (ubah di <a href="<?= e(url('admin/settings/aplikasi.php')) ?>">Pengaturan Aplikasi</a>).</p>
        <form method="post"><?= Csrf::field() ?><button class="btn btn-primary" name="action" value="run" type="submit">Buat backup sekarang</button></form>
        <p class="hint">Backup otomatis harian: buka <strong>Task Scheduler</strong> Windows → Create Basic Task → jalankan <code>scripts\backup_db.bat</code> setiap hari (mis. 23:30).
            Restore: di phpMyAdmin pilih database <code>sinar_sosro_gudang</code> → Impor → pilih berkas .sql. Berkas backup berisi seluruh data perusahaan, simpan di tempat aman.</p></section>
    <section class="card"><h2 class="card-title">Daftar backup (<?= count($files) ?>)</h2>
    <?php if (!$files): ?><div class="empty">Belum ada backup.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Berkas</th><th>Waktu</th><th class="num">Ukuran</th><th></th></tr></thead><tbody>
        <?php foreach ($files as $f): ?><tr><td><code><?= e($f['name']) ?></code></td><td class="nowrap"><?= e(fmt_datetime(date('Y-m-d H:i:s', $f['time']))) ?></td><td class="num"><?= e(number_format($f['size'] / 1024, 0, ',', '.')) ?> KB</td>
            <td class="nowrap"><a class="btn btn-ghost btn-sm" href="?download=<?= e(rawurlencode($f['name'])) ?>">Unduh</a>
            <form method="post" class="inline" onsubmit="return confirm('Hapus backup ini?')"><?= Csrf::field() ?><input type="hidden" name="name" value="<?= e($f['name']) ?>"><button class="btn btn-ghost btn-sm" name="action" value="delete" type="submit">Hapus</button></form></td></tr><?php endforeach; ?></tbody></table></div>
    <?php endif; ?></section>
<?php });
