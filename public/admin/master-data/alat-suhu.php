<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

(new MasterCrud([
    'table' => 'temp_devices', 'title' => 'Master Alat Suhu', 'menu' => 'm-alat', 'label' => 'Alat suhu',
    'from' => 'temp_devices t JOIN warehouses w ON w.id = t.warehouse_id JOIN temp_standards s ON s.id = t.standard_id LEFT JOIN locations l ON l.id = t.location_id',
    'select' => 't.*, w.code AS warehouse_code, w.name AS warehouse_name, s.name AS standard_name, l.code AS location_code',
    'search' => ['t.code', 't.name', 't.qr_code', 'w.code', 'w.name', 's.name'], 'order' => 't.code ASC',
    'scripts' => ['vendor/qrcode/qrcode.js', 'js/qr-label.js'],
    'intro' => '<div class="alert alert-info">Setiap alat memiliki QR Code sendiri berawalan <code>ALT-</code>, terpisah dari QR Code bahan.
        Petugas memindai QR ini lewat aplikasi, memotret alat ukur, lalu hasil OCR dikirim ke server.</div>',
    'qr' => ['column' => 'qr_code', 'prefix' => 'ALT-', 'source' => 'code'],
    'fields' => [
        ['name' => 'code', 'label' => 'Kode alat', 'required' => true, 'max' => 30, 'upper' => true, 'unique' => true, 'readonly_on_edit' => true,
         'pattern' => '/^[A-Z0-9][A-Z0-9_\-]*$/', 'pattern_msg' => 'hanya huruf besar, angka, "-" dan "_".',
         'hint' => 'Tidak dapat diubah setelah dibuat karena menjadi identitas QR Code.'],
        ['name' => 'name', 'label' => 'Nama alat', 'required' => true, 'max' => 100],
        ['name' => 'warehouse_id', 'label' => 'Gudang', 'type' => 'select', 'required' => true,
         'options' => opts_from_sql("SELECT id, CONCAT(code, ' — ', name, IF(is_active = 1, '', ' (nonaktif)')) AS label FROM warehouses ORDER BY code")],
        ['name' => 'location_id', 'label' => 'Lokasi/rak (opsional)', 'type' => 'select',
         'options' => opts_from_sql("SELECT l.id, CONCAT(w.code, ' · ', l.code, IFNULL(CONCAT(' — ', l.name), '')) AS label FROM locations l JOIN warehouses w ON w.id = l.warehouse_id ORDER BY w.code, l.code")],
        ['name' => 'standard_id', 'label' => 'Standar suhu & kelembapan', 'type' => 'select', 'required' => true,
         'options' => opts_from_sql("SELECT id, CONCAT(code, ' — ', name, IF(is_active = 1, '', ' (nonaktif)')) AS label FROM temp_standards ORDER BY code")],
        ['name' => 'notes', 'label' => 'Catatan', 'max' => 255],
        ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'bool', 'default' => 1],
    ],
    'columns' => [
        ['key' => 'code', 'label' => 'Kode', 'sort' => 't.code'],
        ['key' => 'name', 'label' => 'Nama', 'sort' => 't.name'],
        ['key' => 'warehouse_code', 'label' => 'Gudang', 'sort' => 'w.code', 'html' => fn($r) => e($r['warehouse_code'] . ($r['location_code'] ? ' · ' . $r['location_code'] : ''))],
        ['key' => 'standard_name', 'label' => 'Standar', 'sort' => 's.name'],
        ['key' => 'qr_code', 'label' => 'QR', 'type' => 'mono'],
    ],
    'hooks' => [
        'validate' => function (array $d, ?int $id, array &$errors): void {
            if ($d['location_id'] !== null
                && (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE id = ? AND warehouse_id = ?', [$d['location_id'], $d['warehouse_id']]) === 0) {
                $errors[] = 'Lokasi/rak yang dipilih bukan milik gudang tersebut.';
            }
        },
        'row_actions' => fn($r) => '<a class="btn btn-ghost btn-sm" href="' . e(url('admin/qr-label.php?type=device&ids=' . (int)$r['id'])) . '">QR / Label</a>',
    ],
    'toolbar' => '<div class="toolbar"><a class="btn btn-ghost btn-sm" href="' . e(url('admin/qr-label.php?type=device&all=1')) . '">Cetak label semua alat aktif</a></div>',
]))->handle();
