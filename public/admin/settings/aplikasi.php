<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

$errors = [];
$keys = ['backup_keep', 'backup_dir'];
for ($i = 1; $i <= 3; $i++) { array_push($keys, "sign_role_$i", "sign_title_$i", "sign_name_$i"); }

if (is_post()) {
    Csrf::require();
    $v = [];
    $v['backup_keep'] = input_str('backup_keep', 3);
    if (!ctype_digit($v['backup_keep']) || (int)$v['backup_keep'] < 1 || (int)$v['backup_keep'] > 365) { $errors[] = 'Jumlah backup yang disimpan harus 1–365.'; }
    $v['backup_dir'] = rtrim(input_str('backup_dir', 300), "/\\");
    if ($v['backup_dir'] !== '') {
        if (!preg_match('~^([A-Za-z]:[\\\\/]|/)~', $v['backup_dir'])) { $errors[] = 'Folder backup harus path lengkap, mis. D:\\backup_sosro.'; }
        elseif (!is_dir($v['backup_dir']) && !@mkdir($v['backup_dir'], 0775, true)) { $errors[] = 'Folder backup tidak ada dan tidak dapat dibuat: ' . $v['backup_dir']; }
        elseif (!is_writable($v['backup_dir'])) { $errors[] = 'Folder backup tidak dapat ditulis: ' . $v['backup_dir']; }
    }
    for ($i = 1; $i <= 3; $i++) {
        $v["sign_role_$i"] = input_str("sign_role_$i", 60); $v["sign_title_$i"] = input_str("sign_title_$i", 60); $v["sign_name_$i"] = input_str("sign_name_$i", 80);
        if ($v["sign_role_$i"] === '') { $errors[] = "Judul tanda tangan $i wajib diisi."; }
    }
    if (!$errors) {
        foreach ($keys as $k) { if ((string)Settings::get($k, '') !== $v[$k]) { Settings::set($k, $v[$k]); } }
        Flash::add('success', 'Pengaturan disimpan.');
        redirect(self_path());
    }
}
$cur = [];
foreach ($keys as $k) { $cur[$k] = is_post() && $errors ? (string)($_POST[$k] ?? '') : (string)Settings::get($k, ''); }

render_page('Pengaturan Aplikasi', 'pengaturan', function () use ($cur, $errors) { ?>
    <?php if ($errors): ?><div class="alert alert-error"><ul><?php foreach ($errors as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <form method="post"><?= Csrf::field() ?>
    <section class="card"><h2 class="card-title">Tanda tangan laporan cetak / PDF</h2>
        <div class="table-wrap"><table class="table"><thead><tr><th>Kolom</th><th>Judul</th><th>Jabatan</th><th>Nama (kosongkan bila ingin garis titik-titik)</th></tr></thead><tbody>
        <?php for ($i = 1; $i <= 3; $i++): ?><tr><td>Tanda tangan <?= $i ?></td>
            <td><input type="text" name="sign_role_<?= $i ?>" maxlength="60" value="<?= e($cur["sign_role_$i"]) ?>" required></td>
            <td><input type="text" name="sign_title_<?= $i ?>" maxlength="60" value="<?= e($cur["sign_title_$i"]) ?>"></td>
            <td><input type="text" name="sign_name_<?= $i ?>" maxlength="80" value="<?= e($cur["sign_name_$i"]) ?>"></td></tr><?php endfor; ?></tbody></table></div>
        <p class="hint">Laporan yang hanya memakai 2 kolom (mis. Riwayat Login) memakai dua kolom pertama.</p></section>
    <section class="card"><h2 class="card-title">Backup database</h2>
        <div class="filters filters-wide">
            <label class="field"><span>Folder backup (kosong = storage\backups di folder aplikasi)</span><input type="text" name="backup_dir" maxlength="300" value="<?= e($cur['backup_dir']) ?>" placeholder="D:\backup_sosro"></label>
            <label class="field"><span>Jumlah backup terbaru yang disimpan</span><input type="number" name="backup_keep" min="1" max="365" value="<?= e($cur['backup_keep']) ?>" required></label></div>
        <p class="hint">Disarankan folder di disk/flashdisk lain agar backup tetap aman bila disk komputer server rusak.</p></section>
    <div class="form-actions"><button class="btn btn-primary" type="submit">Simpan pengaturan</button></div>
    </form>
<?php });
