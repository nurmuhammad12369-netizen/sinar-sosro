<?php
declare(strict_types=1);
$allowWhileMustChange = true;
require_once dirname(__DIR__) . '/app/middleware/admin_guard.php';

$forced = (int)$ADMIN['must_change_password'] === 1;
$errors = [];

if (is_post()) {
    Csrf::require();
    $errors = Auth::changePassword(
        (int)$ADMIN['id'],
        (string)($_POST['current_password'] ?? ''),
        (string)($_POST['new_password'] ?? ''),
        (string)($_POST['confirm_password'] ?? '')
    );
    if (!$errors) {
        Flash::add('success', 'Password berhasil diganti.');
        redirect('admin/dashboard.php');
    }
}

$pageTitle  = 'Profil dan Password';
$activeMenu = 'profil';
$minimal    = $forced;
require APP_PATH . '/views/header.php';
?>
<div class="grid-2">
    <section class="card">
        <h2 class="card-title">Profil</h2>
        <dl class="kv">
            <dt>Nama</dt><dd><?= e($ADMIN['full_name']) ?></dd>
            <dt>Email</dt><dd><?= e($ADMIN['email']) ?></dd>
            <dt>Hak akses</dt><dd>Administrator</dd>
        </dl>
    </section>

    <section class="card">
        <h2 class="card-title">Ganti Password</h2>
        <?php if ($forced): ?>
            <div class="alert alert-warning">Anda masih memakai password awal. Ganti password sebelum melanjutkan.</div>
        <?php endif; ?>
        <?php if ($errors): ?>
            <div class="alert alert-error" role="alert"><ul class="plain-list">
                <?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?>
            </ul></div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <?= Csrf::field() ?>
            <label class="field"><span>Password saat ini</span>
                <input type="password" name="current_password" required autocomplete="current-password" maxlength="1024"></label>
            <label class="field"><span>Password baru</span>
                <input type="password" name="new_password" required minlength="8" maxlength="72" autocomplete="new-password">
                <small class="hint">Minimal 8 karakter, mengandung huruf dan angka, tidak sama dengan password awal.</small></label>
            <label class="field"><span>Ulangi password baru</span>
                <input type="password" name="confirm_password" required minlength="8" maxlength="72" autocomplete="new-password"></label>
            <button type="submit" class="btn btn-primary">Simpan Password</button>
        </form>
    </section>
</div>
<?php require APP_PATH . '/views/footer.php'; ?>
