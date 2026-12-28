<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'ttl') {
        $h = (int)($_POST['ttl'] ?? 0);
        if ($h < 1 || $h > 168) {
            Flash::add('error', 'Masa berlaku token harus 1–168 jam.');
        } else {
            Settings::set('api_token_ttl_hours', (string)$h);
            Flash::add('success', 'Masa berlaku token baru diset ' . $h . ' jam (berlaku untuk login berikutnya).');
        }
    } elseif ($act === 'revoke') {
        $id = (int)($_POST['id'] ?? 0);
        $n = Database::execute('UPDATE api_tokens SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL', [$id]);
        if ($n > 0) {
            Audit::log('API_TOKEN_REVOKE', 'api_tokens', $id, 'Sesi aplikasi petugas dicabut oleh admin');
            Flash::add('success', 'Sesi dicabut. Aplikasi petugas tersebut harus login ulang.');
        }
    } elseif ($act === 'revoke_all') {
        $n = Database::execute('UPDATE api_tokens SET revoked_at = NOW() WHERE revoked_at IS NULL AND expires_at > NOW()');
        Audit::log('API_TOKEN_REVOKE_ALL', 'api_tokens', null, $n . ' sesi aplikasi petugas dicabut oleh admin');
        Flash::add('success', $n . ' sesi dicabut.');
    }
    redirect(self_path());
}

$ttl = (int)Settings::get('api_token_ttl_hours', 12);
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$apiUrl = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim((string)config('app.api_base_url'), '/');
$tokens = Database::fetchAll('SELECT t.id, t.device_label, t.ip_address, t.created_at, t.last_used_at, t.expires_at, u.username, u.full_name
    FROM api_tokens t JOIN api_users u ON u.id = t.api_user_id WHERE t.revoked_at IS NULL AND t.expires_at > NOW() ORDER BY t.last_used_at DESC, t.id DESC LIMIT 200');

render_page('Pengaturan API', 'pengaturan-api', function () use ($ttl, $apiUrl, $tokens) {
    ?>
    <div class="grid-2">
        <section class="card"><h2 class="card-title">Alamat API untuk aplikasi petugas</h2>
            <dl class="kv"><dt>Base URL</dt><dd><code><?= e($apiUrl) ?></code></dd><dt>Autentikasi</dt><dd>Token Bearer per petugas</dd><dt>Format</dt><dd>JSON (UTF-8)</dd><dt>Dokumentasi</dt><dd><code>docs/API.md</code></dd></dl>
            <p class="hint">Akun petugas dibuat di <a href="<?= e(url('admin/settings/petugas.php')) ?>">Petugas (Akun Aplikasi)</a>.</p></section>
        <section class="card"><h2 class="card-title">Masa berlaku token</h2>
            <form method="post" class="inline-form"><?= Csrf::field() ?><input type="hidden" name="action" value="ttl">
                <input type="number" name="ttl" value="<?= (int)$ttl ?>" min="1" max="168" style="max-width:110px"> jam <button class="btn btn-primary" type="submit">Simpan</button></form>
            <p class="hint">Setelah masa ini habis, aplikasi petugas diminta login ulang. Perubahan berlaku untuk login berikutnya.</p></section>
    </div>
    <section class="card"><h2 class="card-title">Sesi aplikasi yang sedang aktif</h2>
        <?php if (!$tokens): ?><div class="empty">Tidak ada sesi aplikasi aktif.</div><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>Petugas</th><th>Perangkat</th><th>IP</th><th>Login</th><th>Terakhir dipakai</th><th>Berakhir</th><th>Aksi</th></tr></thead><tbody>
        <?php foreach ($tokens as $t): ?>
            <tr><td><strong><?= e($t['username']) ?></strong><br><small class="muted"><?= e($t['full_name']) ?></small></td><td><?= e($t['device_label'] ?: '-') ?></td><td><?= e($t['ip_address'] ?: '-') ?></td>
                <td class="nowrap"><?= e(fmt_datetime($t['created_at'])) ?></td><td class="nowrap"><?= e($t['last_used_at'] ? fmt_datetime($t['last_used_at']) : '-') ?></td><td class="nowrap"><?= e(fmt_datetime($t['expires_at'])) ?></td>
                <td><form method="post" class="inline" data-confirm="Cabut sesi ini? Aplikasi petugas harus login ulang."><?= Csrf::field() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                    <button class="btn btn-ghost btn-sm" type="submit">Cabut</button></form></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <form method="post" class="cancel-box" data-confirm="Cabut SEMUA sesi aplikasi petugas?"><?= Csrf::field() ?><input type="hidden" name="action" value="revoke_all"><button class="btn btn-ghost" type="submit">Cabut semua sesi</button></form>
        <?php endif; ?></section>
    <?php
});
