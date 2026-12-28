<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/core/bootstrap.php';

/** Hanya izinkan redirect ke path internal aplikasi (cegah open redirect). */
function safe_next(string $n): string
{
    $base = rtrim((string)config('app.base_url'), '/');
    if ($n === '' || $n[0] !== '/' || str_starts_with($n, '//') || str_contains($n, '\\') || preg_match('/[\x00-\x1f]/', $n)) {
        return '';
    }
    if ($base !== '' && !str_starts_with($n, $base . '/')) {
        return '';
    }
    return $n;
}

$next = safe_next((string)($_GET['next'] ?? $_POST['next'] ?? ''));

if (Auth::user() !== null) {
    redirect($next !== '' ? $next : 'admin/dashboard.php');
}

$error = null;
$email = '';
if (is_post()) {
    Csrf::require();
    $email = input_str('email', 190);
    $res = Auth::attempt($email, (string)($_POST['password'] ?? ''));
    if ($res['ok']) {
        $u = Auth::user();
        if ($u && (int)$u['must_change_password'] === 1) {
            Flash::add('warning', 'Demi keamanan, ganti password awal Anda sekarang.');
            redirect('change-password.php');
        }
        redirect($next !== '' ? $next : 'admin/dashboard.php');
    }
    $error = $res['error'];
}
$flashes = Flash::pull();
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Login — <?= e(config('app.short')) ?></title>
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="login-page">
<div class="loading-overlay" id="loadingOverlay" hidden><div class="spinner"></div><span>Memproses…</span></div>
<div class="login-wrap">
    <section class="login-hero">
        <div class="login-logos">
            <img class="login-round-logo" src="<?= e(asset('img/sosro-logo-bulat.png')) ?>" alt="Logo Sosro">
           
        </div>
        <h1>SINAR SOSRO</h1>
        <h2>Warehouse &amp; Temperature Monitoring System</h2>
        <p>Platform operasional gudang PT. Sinar Sosro Gunung Slamat untuk mengelola master bahan, saldo awal, penerimaan, pengeluaran produksi, transfer, sisa produksi, repacking, dan pemantauan suhu serta kelembapan gudang secara terintegrasi.</p>
        <ul class="login-points">
            <li><span class="pt-ico" aria-hidden="true">▦</span><span><b>QR unik per pallet / nicktanner</b>Setiap wadah dapat dilacak dari penerimaan sampai pengeluaran.</span></li>
            <li><span class="pt-ico" aria-hidden="true">≋</span><span><b>Stok akurat dan terekam</b>Buku mutasi, audit log, dan master stok harian yang konsisten.</span></li>
            <li><span class="pt-ico" aria-hidden="true">°</span><span><b>Monitoring suhu gudang</b>Jadwal pemeriksaan, status alarm, dan notifikasi otomatis.</span></li>
        </ul>
        <p class="login-company-name">SINAR SOSRO GUNUNG SLAMAT</p><p class="login-company-tagline">a REKSO Company</p>
    </section>
    <section class="login-panel">
        <form method="post" class="login-card" autocomplete="on" novalidate>
            <h3>Masuk Admin</h3>
            <p class="login-sub">Gunakan akun administrator untuk mengelola gudang dan monitoring suhu.</p>

            <?php foreach ($flashes as $f): ?>
                <div class="alert alert-<?= e($f['type']) ?>" role="alert"><?= e($f['message']) ?></div>
            <?php endforeach; ?>
            <?php if ($error): ?>
                <div class="alert alert-error" role="alert"><?= e($error) ?></div>
            <?php endif; ?>

            <?= Csrf::field() ?>
            <input type="hidden" name="next" value="<?= e($next) ?>">

            <label class="field">
                <span>Email</span>
                <input type="email" name="email" value="<?= e($email) ?>" required maxlength="190" autocomplete="username" autofocus>
            </label>
            <label class="field">
                <span>Password</span>
                <div class="input-group">
                    <input type="password" name="password" id="pw" required maxlength="1024" autocomplete="current-password">
                    <button type="button" class="btn btn-ghost btn-sm" data-toggle-password="pw" aria-label="Tampilkan password">Lihat</button>
                </div>
            </label>
            <button type="submit" class="btn btn-primary btn-block" id="loginBtn">Masuk</button>
        </form>
        <p class="login-foot">SINAR SOSRO GUNUNG SLAMAT · a REKSO Company</p>
    </section>
</div>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<script src="<?= e(asset('js/page-tools.js')) ?>"></script>
</body>
</html>
