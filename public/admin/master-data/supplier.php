<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

(new MasterCrud([
    'table' => 'suppliers', 'title' => 'Master Supplier/PT', 'menu' => 'm-supplier', 'label' => 'Supplier',
    'search' => ['t.code', 't.name', 't.phone'], 'order' => 't.name ASC',
    
    'fields' => [
        ['name' => 'code', 'label' => 'Kode', 'required' => true, 'max' => 30, 'upper' => true, 'unique' => true,
         'pattern' => '/^[A-Z0-9][A-Z0-9_\-]*$/', 'pattern_msg' => 'hanya huruf besar, angka, "-" dan "_".'],
        ['name' => 'name', 'label' => 'Nama supplier / PT', 'required' => true, 'max' => 150],
        ['name' => 'address', 'label' => 'Alamat', 'max' => 255],
        ['name' => 'phone', 'label' => 'Telepon (opsional)', 'max' => 40],
        ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'bool', 'default' => 1],
    ],
    'columns' => [
        ['key' => 'code', 'label' => 'Kode', 'sort' => 't.code'],
        ['key' => 'name', 'label' => 'Nama', 'sort' => 't.name'],
        ['key' => 'phone', 'label' => 'Telepon'],
        ['key' => 'address', 'label' => 'Alamat'],
    ],
]))->handle();
