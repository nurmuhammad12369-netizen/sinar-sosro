<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

$errors = [];
$old = ['username' => '', 'full_name' => ''];

if (is_post()) {
    Csrf::require();
    $act = (string)($_POST['action'] ?? '');

    if ($act === 'create') {
        $username = mb_strtolower(input_str('username', 60));
        $full     = input_str('full_name', 120);
        $pw       = (string)($_POST['password'] ?? '');
        $pw2      = (string)($_POST['confirm_password'] ?? '');
        $old = ['username' => $username, 'full_name' => $full];
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,59}$/', $username)) {
            $errors[] = 'Username 3–60 karakter: huruf kecil, angka, titik, "-" atau "_".';
        }
        if ($full === '') {
            $errors[] = 'Nama lengkap wajib diisi.';
        }
        $errors = array_merge($errors, Auth::passwordErrors($pw, $pw2));
        if (!$errors && (int)Database::fetchValue('SELECT COUNT(*) FROM api_users WHERE username = ?', [$username]) > 0) {
            $errors[] = 'Username sudah digunakan.';
        }
        if (!$errors) {
            try {
                Database::transaction(function () use ($username, $full, $pw) {
                    $id = Database::insert('INSERT INTO api_users (username, full_name, password_hash) VALUES (?,?,?)',
                        [$username, $full, password_hash($pw, PASSWORD_DEFAULT)]);
                    Audit::log('API_USER_CREATE', 'api_users', $id, 'Akun petugas dibuat: ' . $username, null, ['username' => $username, 'full_name' => $full]);
                });
                Flash::add('success', 'Akun petugas "' . $username . '" dibuat.');
                redirect(self_path());
            } catch (PDOException $e) {
                log_error($e, 'db');
                $errors[] = 'Gagal menyimpan akun. Hubungi administrator.';
            }
        }
        $_GET['action'] = 'new';
    } elseif ($act === 'reset') {
        $id  = (int)($_POST['id'] ?? 0);
        $pw  = (string)($_POST['password'] ?? '');
        $pw2 = (string)($_POST['confirm_password'] ?? '');
        $u   = Database::fetchOne('SELECT id, username FROM api_users WHERE id = ?', [$id]);
        if (!$u) {
            Flash::add('error', 'Petugas tidak ditemukan.');
            redirect(self_path());
        }
        $errors = Auth::passwordErrors($pw, $pw2);
        if (!$errors) {
            Database::transaction(function () use ($u, $pw) {
                Database::execute('UPDATE api_users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
                Database::execute('UPDATE api_tokens SET revoked_at = NOW() WHERE api_user_id = ? AND revoked_at IS NULL', [$u['id']]);
                Audit::log('API_USER_PASSWORD_RESET', 'api_users', (int)$u['id'], 'Password petugas direset dan sesi dicabut: ' . $u['username']);
            });
            Flash::add('success', 'Password "' . $u['username'] . '" direset. Semua sesi aplikasi petugas tersebut dicabut.');
            redirect(self_path());
        }
        $_GET['reset'] = (string)$id;
    } elseif ($act === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $u  = Database::fetchOne('SELECT id, username, is_active FROM api_users WHERE id = ?', [$id]);
        if (!$u) {
            Flash::add('error', 'Petugas tidak ditemukan.');
            redirect(self_path());
        }
        $new = ((int)$u['is_active'] === 1) ? 0 : 1;
        Database::transaction(function () use ($u, $new) {
            Database::execute('UPDATE api_users SET is_active = ? WHERE id = ?', [$new, $u['id']]);
            if ($new === 0) {
                Database::execute('UPDATE api_tokens SET revoked_at = NOW() WHERE api_user_id = ? AND revoked_at IS NULL', [$u['id']]);
            }
            Audit::log($new ? 'API_USER_ACTIVATE' : 'API_USER_DEACTIVATE', 'api_users', (int)$u['id'],
                'Akun petugas ' . ($new ? 'diaktifkan' : 'dinonaktifkan dan sesi dicabut') . ': ' . $u['username'],
                ['is_active' => (int)$u['is_active']], ['is_active' => $new]);
        });
        Flash::add('success', 'Akun "' . $u['username'] . '" ' . ($new ? 'diaktifkan.' : 'dinonaktifkan; sesi aplikasinya dicabut.'));
        redirect(self_path());
    }
}

$resetId = isset($_GET['reset']) ? (int)$_GET['reset'] : 0;
$resetUser = $resetId ? Database::fetchOne('SELECT id, username, full_name FROM api_users WHERE id = ?', [$resetId]) : null;
$showNew = (($_GET['action'] ?? '') === 'new');
$users = Database::fetchAll('SELECT u.id, u.username, u.full_name, u.is_active, u.last_login_at, u.created_at,
        (SELECT COUNT(*) FROM api_tokens t WHERE t.api_user_id = u.id AND t.revoked_at IS NULL AND t.expires_at > NOW()) AS live_tokens
    FROM api_users u ORDER BY u.username');

render_page('Petugas (Akun Aplikasi)', 'petugas', function () use ($users, $errors, $old, $showNew, $resetUser) {
    ?>
   <?php if ($errors): ?>
        <div class="alert alert-error" role="alert"><ul class="plain-list"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <?php if ($showNew): ?>
    <section class="card form-card">
        <h2 class="card-title">Tambah Petugas</h2>
        <form method="post" autocomplete="off">
            <?= Csrf::field() ?><input type="hidden" name="action" value="create">
            <label class="field"><span>Username <em class="req">*</em></span><input type="text" name="username" value="<?= e($old['username']) ?>" maxlength="60" required>
                <small class="hint">Huruf kecil, angka, titik, "-" atau "_". Contoh: budi.gudang</small></label>
            <label class="field"><span>Nama lengkap <em class="req">*</em></span><input type="text" name="full_name" value="<?= e($old['full_name']) ?>" maxlength="120" required></label>
            <label class="field"><span>Password <em class="req">*</em></span><input type="password" name="password" maxlength="72" required autocomplete="new-password">
                <small class="hint">Minimal 8 karakter, huruf dan angka.</small></label>
            <label class="field"><span>Ulangi password <em class="req">*</em></span><input type="password" name="confirm_password" maxlength="72" required autocomplete="new-password"></label>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Simpan</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Batal</a></div>
        </form>
    </section>
    <?php elseif ($resetUser): ?>
    <section class="card form-card">
        <h2 class="card-title">Reset Password — <?= e($resetUser['username']) ?> (<?= e($resetUser['full_name']) ?>)</h2>
        <form method="post" autocomplete="off" data-confirm="Reset password petugas ini? Semua sesi aplikasinya akan dicabut.">
            <?= Csrf::field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int)$resetUser['id'] ?>">
            <label class="field"><span>Password baru</span><input type="password" name="password" maxlength="72" required autocomplete="new-password"></label>
            <label class="field"><span>Ulangi password baru</span><input type="password" name="confirm_password" maxlength="72" required autocomplete="new-password"></label>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Reset Password</button><a class="btn btn-ghost" href="<?= e(self_path()) ?>">Batal</a></div>
        </form>
    </section>
    <?php endif; ?>

    <section class="card">
        <div class="toolbar"><a class="btn btn-primary" href="?action=new">+ Tambah Petugas</a></div>
        <?php if (!$users): ?>
            <div class="empty">Belum ada akun petugas. Tambahkan akun agar aplikasi Flutter dapat login.</div>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Username</th><th>Nama</th><th>Status</th><th>Sesi aktif</th><th>Login terakhir</th><th>Aksi</th></tr></thead><tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td><code><?= e($u['username']) ?></code></td><td><?= e($u['full_name']) ?></td>
                    <td><?= (int)$u['is_active'] === 1 ? '<span class="badge badge-aman">Aktif</span>' : '<span class="badge badge-gray">Nonaktif</span>' ?></td>
                    <td><?= e(fmt_number($u['live_tokens'])) ?></td>
                    <td class="nowrap"><?= e(fmt_datetime($u['last_login_at'])) ?></td>
                    <td class="nowrap actions">
                        <a class="btn btn-ghost btn-sm" href="?reset=<?= (int)$u['id'] ?>">Reset Password</a>
                        <form method="post" class="inline" data-confirm="<?= e(((int)$u['is_active'] === 1 ? 'Nonaktifkan' : 'Aktifkan') . ' akun petugas ini?') ?>">
                            <?= Csrf::field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                            <button class="btn btn-ghost btn-sm" type="submit"><?= (int)$u['is_active'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    </section>
    <?php
});
