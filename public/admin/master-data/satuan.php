<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

(new MasterCrud([
    'table' => 'units', 'title' => 'Master Satuan', 'menu' => 'm-satuan', 'label' => 'Satuan',
    'search' => ['t.code', 't.name'], 'order' => 't.code ASC',
   
    'fields' => [
        ['name' => 'code', 'label' => 'Kode', 'required' => true, 'max' => 20, 'upper' => true, 'unique' => true,
         'pattern' => '/^[A-Z0-9][A-Z0-9_\-]*$/', 'pattern_msg' => 'hanya huruf besar, angka, "-" dan "_".'],
        ['name' => 'name', 'label' => 'Nama tampilan', 'required' => true, 'max' => 60, 'hint' => 'Contoh: pcs, liter, roll'],
        ['name' => 'decimals', 'label' => 'Angka di belakang koma', 'type' => 'select', 'required' => true,
         'options' => [0 => '0 — bilangan bulat (pcs, roll)', 1 => '1', 2 => '2', 3 => '3 (liter, kg)']],
        ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'bool', 'default' => 1],
    ],
    'columns' => [
        ['key' => 'code', 'label' => 'Kode', 'sort' => 't.code'],
        ['key' => 'name', 'label' => 'Nama', 'sort' => 't.name'],
        ['key' => 'decimals', 'label' => 'Desimal', 'sort' => 't.decimals'],
    ],
    'hooks' => [
        'validate' => function (array $d, ?int $id, array &$errors): void {
            if ($id === null) {
                return;
            }
            $old = (int)Database::fetchValue('SELECT decimals FROM units WHERE id = ?', [$id]);
            if ((int)$d['decimals'] < $old && (int)Database::fetchValue('SELECT COUNT(*) FROM materials WHERE unit_id = ?', [$id]) > 0) {
                $errors[] = 'Jumlah desimal tidak boleh dikurangi karena satuan ini sudah dipakai oleh bahan.';
            }
        },
        'can_deactivate' => function (int $id): ?string {
            if ((int)Database::fetchValue('SELECT COUNT(*) FROM materials WHERE unit_id = ? AND is_active = 1', [$id]) > 0) {
                return 'Satuan tidak dapat dinonaktifkan karena masih dipakai bahan aktif.';
            }
            return null;
        },
    ],
]))->handle();
