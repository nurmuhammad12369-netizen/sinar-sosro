<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/app/middleware/admin_guard.php';

(new MasterCrud([
    'table' => 'materials', 'title' => 'Master Bahan', 'menu' => 'm-bahan', 'label' => 'Bahan',
    'from' => 'materials t JOIN material_categories mc ON mc.id = t.category_id JOIN units u ON u.id = t.unit_id
               LEFT JOIN warehouses w ON w.id = t.primary_warehouse_id LEFT JOIN container_types ct ON ct.id = t.container_type_id',
    // QR legacy bahan tetap dibuat otomatis di belakang layar agar kolom NOT NULL dan API lama tetap kompatibel.
    'qr' => ['column' => 'qr_code', 'prefix' => 'MAT-', 'source' => 'code'],
    'select' => 't.*, mc.name AS category_name, u.code AS unit_code, w.code AS warehouse_code, ct.code AS container_code',
    'search' => ['t.code', 't.name', 'mc.name'], 'order' => 't.code ASC',
    

    'fields' => [
        ['name' => 'code', 'label' => 'Kode bahan', 'required' => true, 'max' => 40, 'upper' => true, 'unique' => true, 'readonly_on_edit' => true,
         'pattern' => '/^[A-Z0-9][A-Z0-9_\-]*$/', 'pattern_msg' => 'hanya huruf besar, angka, "-" dan "_" (tanpa spasi).',
         'hint' => 'Kode unik bahan. Contoh: KARTON-600'],
        ['name' => 'name', 'label' => 'Nama bahan', 'required' => true, 'max' => 150],
        ['name' => 'category_id', 'label' => 'Kategori', 'type' => 'select', 'required' => true,
         'options' => opts_from_sql('SELECT id, name AS label FROM material_categories ORDER BY id')],
        ['name' => 'primary_warehouse_id', 'label' => 'Gudang utama (opsional)', 'type' => 'select',
         'options' => opts_from_sql("SELECT id, CONCAT(code, ' — ', name, IF(is_active = 1, '', ' (nonaktif)')) AS label FROM warehouses ORDER BY code"),
         'hint' => 'Hanya petunjuk. Bahan tetap dapat disimpan di gudang mana pun.'],
        ['name' => 'unit_id', 'label' => 'Satuan stok', 'type' => 'select', 'required' => true,
         'options' => opts_from_sql("SELECT id, CONCAT(code, ' (', name, ')', IF(is_active = 1, '', ' - nonaktif')) AS label FROM units ORDER BY code")],
        ['name' => 'container_type_id', 'label' => 'Jenis wadah (opsional)', 'type' => 'select',
         'options' => opts_from_sql('SELECT id, name AS label FROM container_types ORDER BY id')],
        ['name' => 'container_capacity', 'label' => 'Kapasitas standar per wadah (opsional)', 'type' => 'number', 'decimals' => 3, 'min' => 0,
         'hint' => 'Dalam satuan stok. Kapasitas aktual tiap wadah boleh berbeda. Gunakan koma untuk desimal, titik untuk ribuan (contoh 300.000).'],
        ['name' => 'min_stock', 'label' => 'Batas minimum stok (opsional)', 'type' => 'number', 'decimals' => 3, 'min' => 0,
         'hint' => 'Notifikasi stok menipis muncul bila total stok bahan di bawah angka ini.'],
        ['name' => 'max_stock', 'label' => 'Batas maksimum stok (opsional)', 'type' => 'number', 'decimals' => 3, 'min' => 0,
         'hint' => 'Peringatan stok berlebih muncul bila stok melewati angka ini.'],
        ['name' => 'is_active', 'label' => 'Aktif', 'type' => 'bool', 'default' => 1],
    ],
    'columns' => [
        ['key' => 'code', 'label' => 'Kode', 'sort' => 't.code', 'type' => 'mono'],
        ['key' => 'name', 'label' => 'Nama bahan', 'sort' => 't.name'],
        ['key' => 'category_name', 'label' => 'Kategori', 'sort' => 'mc.name'],
        ['key' => 'unit_code', 'label' => 'Satuan', 'sort' => 'u.code'],
        ['key' => 'container_code', 'label' => 'Wadah', 'html' => fn($r) => $r['container_code']
            ? e($r['container_code'] . ($r['container_capacity'] !== null ? ' @ ' . fmt_qty($r['container_capacity']) : '')) : '<span class="muted">-</span>'],
        ['key' => 'warehouse_code', 'label' => 'Gudang utama', 'sort' => 'w.code'],
        ['key' => 'min_stock', 'label' => 'Min. stok', 'type' => 'qty'],
        ['key' => 'max_stock', 'label' => 'Maks. stok', 'type' => 'qty'],
    ],
    'hooks' => [
        'validate' => function (array $d, ?int $id, array &$errors): void {
            $unit = Database::fetchOne('SELECT code, decimals FROM units WHERE id = ?', [$d['unit_id']]);
            $dec = (int)($unit['decimals'] ?? 0);
            foreach (['container_capacity' => 'Kapasitas per wadah', 'min_stock' => 'Batas minimum stok', 'max_stock' => 'Batas maksimum stok'] as $k => $lbl) {
                if ($d[$k] !== null && decimals_of((string)$d[$k]) > $dec) {
                    $errors[] = $lbl . ': satuan ' . ($unit['code'] ?? '') . ' hanya mengizinkan ' . $dec . ' angka di belakang koma.';
                }
            }
            if ($d['min_stock'] !== null && $d['max_stock'] !== null && (float)$d['max_stock'] < (float)$d['min_stock']) { $errors[] = 'Batas maksimum stok tidak boleh lebih kecil dari batas minimum.'; }
            if ($d['container_capacity'] !== null) {
                if ((float)$d['container_capacity'] <= 0) {
                    $errors[] = 'Kapasitas per wadah harus lebih besar dari 0.';
                }
                if ($d['container_type_id'] === null) {
                    $errors[] = 'Pilih jenis wadah bila kapasitas standar diisi.';
                }
            }
            if ($id !== null) {
                $oldUnit = (int)Database::fetchValue('SELECT unit_id FROM materials WHERE id = ?', [$id]);
                if ($oldUnit !== (int)$d['unit_id']
                    && (int)Database::fetchValue('SELECT COUNT(*) FROM stock_movements WHERE material_id = ?', [$id]) > 0) {
                    $errors[] = 'Satuan tidak dapat diubah karena bahan ini sudah memiliki transaksi stok.';
                }
            }
        },
        'can_deactivate' => function (int $id): ?string {
            if ((int)Database::fetchValue('SELECT COUNT(*) FROM stock_balances WHERE material_id = ? AND qty > 0', [$id]) > 0) {
                return 'Bahan tidak dapat dinonaktifkan karena masih memiliki stok. Habiskan, pindahkan, atau sesuaikan stok lebih dulu.';
            }
            return null;
        },
        
    ],
    
]))->handle();
