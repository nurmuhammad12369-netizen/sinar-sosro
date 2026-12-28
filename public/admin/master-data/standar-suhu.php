<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

$num = fn(string $n, string $l, float $min, float $max, string $hint = '') =>
    ['name' => $n, 'label' => $l, 'type' => 'number', 'required' => true, 'decimals' => 2, 'min' => $min, 'max' => $max, 'hint' => $hint];

(new MasterCrud([
    'table' => 'temp_standards', 'title' => 'Standar Suhu dan Kelembapan', 'menu' => 'm-standar', 'label' => 'Standar',
    'search' => ['t.code', 't.name'], 'order' => 't.code ASC',
    'intro' => '<div class="alert alert-info"><strong>Aturan status:</strong> AMAN bila nilai ≤ batas waspada; WASPADA bila di atas batas waspada sampai batas maksimum; BAHAYA bila di atas batas maksimum.
        Perubahan hanya berlaku untuk pengukuran berikutnya. Setiap pengukuran menyimpan ambang yang dipakai saat itu, sehingga hasil lama tidak berubah.</div>',
    'fields' => [
        ['name' => 'code', 'label' => 'Kode', 'required' => true, 'max' => 30, 'upper' => true, 'unique' => true,
         'pattern' => '/^[A-Z0-9][A-Z0-9_\-]*$/', 'pattern_msg' => 'hanya huruf besar, angka, "-" dan "_".'],
        ['name' => 'name', 'label' => 'Kategori / lokasi', 'required' => true, 'max' => 100],
        $num('temp_warn', 'Suhu — batas waspada (°C)', -20, 80, 'Di atas nilai ini berstatus WASPADA'),
        $num('temp_max', 'Suhu — batas maksimum (°C)', -20, 80, 'Di atas nilai ini berstatus BAHAYA'),
        $num('hum_warn', 'Kelembapan — batas waspada (% RH)', 0, 100),
        $num('hum_max', 'Kelembapan — batas maksimum (% RH)', 0, 100),
        ['name' => 'notes', 'label' => 'Catatan', 'max' => 255],
        ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'bool', 'default' => 1],
    ],
    'columns' => [
        ['key' => 'code', 'label' => 'Kode', 'sort' => 't.code'],
        ['key' => 'name', 'label' => 'Kategori / lokasi', 'sort' => 't.name'],
        ['key' => 'temp_max', 'label' => 'Suhu (waspada / maks)', 'html' => fn($r) => e(fmt_qty($r['temp_warn']) . ' / ' . fmt_qty($r['temp_max']) . ' °C')],
        ['key' => 'hum_max', 'label' => 'Kelembapan (waspada / maks)', 'html' => fn($r) => e(fmt_qty($r['hum_warn']) . ' / ' . fmt_qty($r['hum_max']) . ' % RH')],
    ],
    'hooks' => [
        'validate' => function (array $d, ?int $id, array &$errors): void {
            if ((float)$d['temp_warn'] > (float)$d['temp_max']) {
                $errors[] = 'Batas waspada suhu tidak boleh lebih besar dari batas maksimum.';
            }
            if ((float)$d['hum_warn'] > (float)$d['hum_max']) {
                $errors[] = 'Batas waspada kelembapan tidak boleh lebih besar dari batas maksimum.';
            }
        },
        'can_deactivate' => function (int $id): ?string {
            if ((int)Database::fetchValue('SELECT COUNT(*) FROM temp_devices WHERE standard_id = ? AND is_active = 1', [$id]) > 0) {
                return 'Standar tidak dapat dinonaktifkan karena masih dipakai alat suhu aktif.';
            }
            return null;
        },
    ],
]))->handle();
