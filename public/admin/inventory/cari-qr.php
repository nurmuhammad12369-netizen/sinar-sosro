<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

$q = trim(input_str('q', 100, 'get'));
$msg = '';
if ($q !== '') {
    // Urutan: QR wadah -> label wadah -> QR/kode bahan -> QR/kode alat suhu.
    if ($id = Database::fetchValue('SELECT id FROM stock_units WHERE qr_code = ? OR label = ? LIMIT 1', [$q, $q])) { redirect('admin/inventory/unit-detail.php?unit_id=' . (int)$id); }
    if ($id = Database::fetchValue('SELECT id FROM materials WHERE qr_code = ? OR UPPER(code) = UPPER(?) LIMIT 1', [$q, $q])) { redirect('admin/inventory/stok-detail.php?material_id=' . (int)$id); }
    if ($id = Database::fetchValue('SELECT id FROM temp_devices WHERE qr_code = ? OR UPPER(code) = UPPER(?) LIMIT 1', [$q, $q])) { redirect('admin/temperature/harian.php?device_id=' . (int)$id); }
    $msg = 'Kode "' . $q . '" tidak ditemukan sebagai QR wadah, bahan, atau alat suhu.';
}
render_page('Cari / Scan QR', 'cari-qr', function () use ($q, $msg) { ?>
    <section class="card"><h2 class="card-title">Cari berdasarkan QR / kode</h2>
        <form method="get" class="filters filters-wide" autocomplete="off">
            <label class="field"><span>Scan QR dengan scanner barcode (USB) atau ketik kode, lalu Enter</span><input type="text" name="q" value="<?= e($q) ?>" autofocus maxlength="100" placeholder="mis. NKT-0000000004"></label>
            <div class="filters-actions"><button class="btn btn-primary" type="submit">Cari</button></div></form>
        <?php if ($msg): ?><div class="alert alert-error"><?= e($msg) ?></div><?php endif; ?>
        <p class="hint">Mengenali: QR/label wadah (Pallet/Nicktanner), QR atau kode bahan, QR atau kode alat suhu. Scanner barcode USB bekerja seperti keyboard: arahkan kursor ke kolom di atas lalu scan.
            Pemindaian lewat kamera tersedia di aplikasi Flutter petugas.</p></section>
<?php });
