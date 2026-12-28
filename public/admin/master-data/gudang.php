<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

(new MasterCrud([
    'table' => 'warehouses', 'title' => 'Master Gudang', 'menu' => 'm-gudang', 'label' => 'Gudang',
    'search' => ['t.code', 't.name'], 'order' => 't.code ASC',
    'fields' => [
        ['name' => 'code', 'label' => 'Kode', 'required' => true, 'max' => 20, 'upper' => true, 'unique' => true,
         'pattern' => '/^[A-Z0-9][A-Z0-9_\-]*$/', 'pattern_msg' => 'hanya huruf besar, angka, "-" dan "_".'],
        ['name' => 'name', 'label' => 'Nama gudang', 'required' => true, 'max' => 100],
        ['name' => 'notes', 'label' => 'Catatan', 'max' => 255],
        ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'bool', 'default' => 1],
    ],
    'columns' => [
        ['key' => 'code', 'label' => 'Kode', 'sort' => 't.code'],
        ['key' => 'name', 'label' => 'Nama', 'sort' => 't.name'],
        ['key' => 'notes', 'label' => 'Catatan'],
    ],
    'hooks' => [
        'can_deactivate' => function (int $id): ?string {
            if ((int)Database::fetchValue('SELECT COUNT(*) FROM stock_balances WHERE warehouse_id = ? AND qty > 0', [$id]) > 0) {
                return 'Gudang tidak dapat dinonaktifkan karena masih memiliki stok. Pindahkan stok (transfer) atau sesuaikan lebih dulu.';
            }
            if ((int)Database::fetchValue('SELECT COUNT(*) FROM temp_devices WHERE warehouse_id = ? AND is_active = 1', [$id]) > 0) {
                return 'Gudang tidak dapat dinonaktifkan karena masih memiliki alat suhu aktif.';
            }
            return null;
        },
    ],
]))->handle();
