<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

(new MasterCrud([
    'table' => 'locations', 'title' => 'Master Lokasi/Rak', 'menu' => 'm-lokasi', 'label' => 'Lokasi',
    'from' => 'locations t JOIN warehouses w ON w.id = t.warehouse_id',
    'select' => 't.*, w.code AS warehouse_code, w.name AS warehouse_name',
    'search' => ['t.code', 't.name', 'w.code', 'w.name'], 'order' => 'w.code ASC, t.code ASC',
    'fields' => [
        ['name' => 'warehouse_id', 'label' => 'Gudang', 'type' => 'select', 'required' => true,
         'options' => opts_from_sql("SELECT id, CONCAT(code, ' — ', name, IF(is_active = 1, '', ' (nonaktif)')) AS label FROM warehouses ORDER BY code")],
        ['name' => 'code', 'label' => 'Kode lokasi/rak', 'required' => true, 'max' => 30, 'upper' => true,
         'pattern' => '/^[A-Z0-9][A-Z0-9_\-\.]*$/', 'pattern_msg' => 'hanya huruf besar, angka, "-", "_" dan ".".', 'hint' => 'Unik di dalam satu gudang, contoh RAK-A1'],
        ['name' => 'name', 'label' => 'Nama / keterangan', 'max' => 100],
        ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'bool', 'default' => 1],
    ],
    'columns' => [
        ['key' => 'warehouse_name', 'label' => 'Gudang', 'sort' => 'w.code', 'html' => fn($r) => e($r['warehouse_code'] . ' — ' . $r['warehouse_name'])],
        ['key' => 'code', 'label' => 'Kode', 'sort' => 't.code'],
        ['key' => 'name', 'label' => 'Keterangan'],
    ],
    'hooks' => [
        'validate' => function (array $d, ?int $id, array &$errors): void {
            $dup = (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE warehouse_id = ? AND code = ?' . ($id ? ' AND id <> ?' : ''),
                $id ? [$d['warehouse_id'], $d['code'], $id] : [$d['warehouse_id'], $d['code']]);
            if ($dup > 0) {
                $errors[] = 'Kode lokasi "' . $d['code'] . '" sudah ada di gudang tersebut.';
            }
            if ($id !== null) {
                $oldWh = (int)Database::fetchValue('SELECT warehouse_id FROM locations WHERE id = ?', [$id]);
                if ($oldWh !== (int)$d['warehouse_id']
                    && (int)Database::fetchValue('SELECT COUNT(*) FROM stock_balances WHERE location_id = ?', [$id]) > 0) {
                    $errors[] = 'Gudang lokasi tidak dapat diubah karena lokasi ini sudah memiliki catatan stok. Buat lokasi baru lalu transfer stok.';
                }
            }
        },
        'can_deactivate' => function (int $id): ?string {
            if ((int)Database::fetchValue('SELECT COUNT(*) FROM stock_balances WHERE location_id = ? AND qty > 0', [$id]) > 0) {
                return 'Lokasi tidak dapat dinonaktifkan karena masih memiliki stok.';
            }
            return null;
        },
    ],
]))->handle();
