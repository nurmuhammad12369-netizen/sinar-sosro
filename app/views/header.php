<?php
/** @var string $pageTitle @var string $activeMenu @var bool|null $minimal @var array $ADMIN */
$minimal    = $minimal ?? false;
$activeMenu = $activeMenu ?? '';
$pageTitle  = $pageTitle ?? 'Halaman';
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(Csrf::token()) ?>">
<title><?= e($pageTitle) ?> — <?= e(config('app.short')) ?></title>
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/theme.css')) ?>">
</head>
<body class="app<?= $minimal ? ' app-minimal' : '' ?>">
<div class="loading-overlay" id="loadingOverlay" hidden><div class="spinner"></div><span>Memproses…</span></div>

<?php if (!$minimal): ?>
<?php $menu = require __DIR__ . '/menu.php'; ?>
<aside class="sidebar" id="sidebar">
    <div class="brand">
        <img class="brand-logo" src="<?= e(asset('img/sosro-logo-bulat.png')) ?>" alt="Logo Sosro">
        <span class="brand-text"><strong>SINAR SOSRO</strong><small>GUNUNG SLAMAT</small><small class="brand-company">a REKSO Company</small></span>
    </div>
    <nav class="nav" aria-label="Menu utama">
        <?php foreach ($menu as $g):
            $items = array_filter($g['items'], fn($i) => !empty($i['ready']));
            if (!$items) { continue; } ?>
            <div class="nav-group"><?= e($g['group']) ?></div>
            <?php foreach ($items as $it): ?>
                <a class="nav-item<?= $activeMenu === $it['key'] ? ' active' : '' ?>" href="<?= e(url($it['href'])) ?>">
                    <?= icon($it['icon'] ?? menu_icon_name((string)$it['key'])) ?><span><?= e($it['label']) ?></span>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>
    <form method="post" action="<?= e(url('logout.php')) ?>" class="nav-logout">
        <?= Csrf::field() ?>
        <button type="submit" class="nav-item nav-btn"><?= icon('logout') ?><span>Logout</span></button>
    </form>
</aside>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<?php endif; ?>

<div class="main">
    <header class="topbar">
        <?php
        // Breadcrumb: Beranda › grup menu › halaman. Ikon halaman = ikon menu aktif.
        $__group = '';
        if (!$minimal) {
            foreach ($menu as $__g) { foreach ($__g['items'] as $__i) { if (($__i['key'] ?? '') === $activeMenu) { $__group = (string)$__g['group']; } } }
            // Satu query untuk badge + daftar notifikasi (mengurangi round-trip DB per halaman).
            $__notifs = Database::fetchAll("SELECT id, title, severity, is_read, created_at,
                    (SELECT COUNT(*) FROM notifications n2 WHERE n2.is_read = 0) AS unread_total
                FROM notifications ORDER BY is_read ASC, id DESC LIMIT 5");
            $__unread = $__notifs ? (int)($__notifs[0]['unread_total'] ?? 0) : (int)Database::fetchValue('SELECT COUNT(*) FROM notifications WHERE is_read = 0');
            $__quick = [['Penerimaan Bahan', 'admin/inventory/penerimaan.php', 'inbox'], ['Bahan Keluar ke Produksi', 'admin/inventory/pengeluaran.php', 'outbox'], ['Transfer / Sisa Produksi', 'admin/inventory/transfer.php', 'swap'],
                        ['Repacking', 'admin/inventory/repacking.php', 'repeat'], ['Stock Opname', 'admin/inventory/opname.php', 'clipboard'], ['Cari / Scan QR', 'admin/inventory/cari-qr.php', 'qr']];
        }
        ?>
        <?php if (!$minimal): ?>
            <button type="button" class="icon-btn menu-toggle" id="menuToggle" aria-label="Buka menu"><?= icon('menu') ?></button>
        <?php else: ?>
            <span class="brand-mark sm">SS</span>
        <?php endif; ?>
        <div class="tb-title">
            <?php if (!$minimal): ?><span class="tb-ico"><?= icon(menu_icon_name($activeMenu)) ?></span><?php endif; ?>
            <div class="tb-text">
                <h1 class="page-title"><?= e($pageTitle) ?></h1>
                <?php if (!$minimal): ?><nav class="crumb" aria-label="Jejak halaman"><a href="<?= e(url('admin/dashboard.php')) ?>">Beranda</a><?php if ($__group !== '' && $activeMenu !== 'dashboard'): ?><?= icon('crumb') ?><span><?= e(ucwords(strtolower($__group))) ?></span><?php endif; ?><?php if ($activeMenu !== 'dashboard'): ?><?= icon('crumb') ?><span class="cur"><?= e($pageTitle) ?></span><?php endif; ?></nav><?php endif; ?>
            </div>
        </div>
        <?php if (!$minimal): ?>
        <form class="tb-search" action="<?= e(url('admin/inventory/cari-qr.php')) ?>" method="get" role="search">
            <?= icon('search') ?><input type="search" name="q" placeholder="Cari QR, kode bahan, alat…" autocomplete="off" maxlength="100" aria-label="Cari QR atau kode"><kbd title="Tekan / untuk mencari">/</kbd>
        </form>
        <?php endif; ?>
        <div class="topbar-right">
            <?php if (!$minimal): ?>
                <a class="tb-btn tb-search-link" href="<?= e(url('admin/inventory/cari-qr.php')) ?>" aria-label="Cari QR"><?= icon('search') ?></a>
                <div class="dd">
                    <button type="button" class="tb-quick" data-dd aria-haspopup="true" aria-expanded="false"><?= icon('plus') ?><span>Aksi Cepat</span></button>
                    <div class="dd-menu" hidden>
                        <div class="dd-head">Buat transaksi</div>
                        <?php foreach ($__quick as [$ql, $qh, $qi]): ?><a class="dd-item" href="<?= e(url($qh)) ?>"><span class="dd-ico"><?= icon($qi) ?></span><?= e($ql) ?></a><?php endforeach; ?>
                    </div>
                </div>
                <div class="dd">
                    <button type="button" class="tb-btn tb-bell" data-dd aria-haspopup="true" aria-expanded="false" aria-label="Notifikasi"><?= icon('bell') ?><?= $__unread > 0 ? '<span class="dot">' . ($__unread > 99 ? '99+' : $__unread) . '</span>' : '' ?></button>
                    <div class="dd-menu dd-notif" hidden>
                        <div class="dd-head">Notifikasi <?= $__unread > 0 ? '<b>' . $__unread . ' baru</b>' : '' ?></div>
                        <?php if (!$__notifs): ?><div class="dd-empty">Belum ada notifikasi.</div><?php endif; ?>
                        <?php foreach ($__notifs as $__n): ?>
                            <a class="dd-item nf <?= (int)$__n['is_read'] ? '' : 'unread' ?>" href="<?= e(url('admin/settings/notifikasi.php')) ?>"><i class="sev sev-<?= e(strtolower((string)$__n['severity'])) ?>"></i><span><strong><?= e($__n['title']) ?></strong><small><?= e(fmt_datetime($__n['created_at'])) ?></small></span></a>
                        <?php endforeach; ?>
                        <a class="dd-foot" href="<?= e(url('admin/settings/notifikasi.php')) ?>">Lihat semua notifikasi</a>
                    </div>
                </div>
            <?php endif; ?>
            <div class="topbar-date" title="Waktu server (WIB)">
                <span><?= e(today_long()) ?></span>
                <strong data-clock data-server-ts="<?= time() ?>"><?= e(date('H.i.s')) ?></strong>
            </div>
            <?php if (!$minimal): ?>
                <div class="dd">
                    <button type="button" class="profile" data-dd aria-haspopup="true" aria-expanded="false">
                        <span class="avatar"><?= e(mb_strtoupper(mb_substr((string)$ADMIN['full_name'], 0, 1))) ?></span>
                        <span class="profile-text"><strong><?= e($ADMIN['full_name']) ?></strong><small><?= e($ADMIN['email']) ?></small></span><span class="profile-chev"><?= icon('chevron') ?></span>
                    </button>
                    <div class="dd-menu dd-right" hidden>
                        <div class="dd-user"><span class="avatar lg"><?= e(mb_strtoupper(mb_substr((string)$ADMIN['full_name'], 0, 1))) ?></span><span><strong><?= e($ADMIN['full_name']) ?></strong><small><?= e($ADMIN['email']) ?></small></span></div>
                        <a class="dd-item" href="<?= e(url('change-password.php')) ?>"><span class="dd-ico"><?= icon('key') ?></span>Profil dan Password</a>
                        <a class="dd-item" href="<?= e(url('admin/settings/aplikasi.php')) ?>"><span class="dd-ico"><?= icon('gear') ?></span>Pengaturan Aplikasi</a>
                        <a class="dd-item" href="<?= e(url('admin/settings/riwayat-login.php')) ?>"><span class="dd-ico"><?= icon('history') ?></span>Riwayat Login Petugas</a>
                        <form method="post" action="<?= e(url('logout.php')) ?>"><?= Csrf::field() ?><button type="submit" class="dd-item dd-danger"><span class="dd-ico"><?= icon('logout') ?></span>Keluar (Logout)</button></form>
                    </div>
                </div>
            <?php else: ?>
                <div class="profile">
                    <span class="avatar"><?= e(mb_strtoupper(mb_substr((string)$ADMIN['full_name'], 0, 1))) ?></span>
                    <span class="profile-text"><strong><?= e($ADMIN['full_name']) ?></strong><small><?= e($ADMIN['email']) ?></small></span>
                </div>
                <form method="post" action="<?= e(url('logout.php')) ?>" class="inline">
                    <?= Csrf::field() ?>
                    <button type="submit" class="btn btn-ghost btn-sm">Logout</button>
                </form>
            <?php endif; ?>
        </div>
    </header>
    <main class="content">
        <?php foreach (Flash::pull() as $f): ?>
            <div class="alert alert-<?= e($f['type']) ?>" role="alert"><?= e($f['message']) ?></div>
        <?php endforeach; ?>
