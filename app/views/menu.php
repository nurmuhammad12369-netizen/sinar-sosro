<?php
/**
 * Registri menu sidebar. Hanya item dengan 'ready' => true yang ditampilkan.
 * Aturan proyek: menu tidak boleh berupa halaman kosong. Ubah ke true HANYA ketika halamannya benar-benar berfungsi.
 * 'href' relatif terhadap public/.
 */
return [
    ['group' => 'Utama', 'items' => [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => 'admin/dashboard.php', 'icon' => 'home', 'ready' => true],
    ]],
    ['group' => 'Warehouse / Inventory', 'items' => [
        ['key' => 'master-stok',   'label' => 'Master Stok',            'href' => 'admin/inventory/master-stok.php',   'ready' => true],
        ['key' => 'saldo-awal',    'label' => 'Saldo Awal',             'href' => 'admin/inventory/saldo-awal.php',    'ready' => true],
        ['key' => 'penerimaan',    'label' => 'Penerimaan Bahan',       'href' => 'admin/inventory/penerimaan.php',    'ready' => true],
        ['key' => 'pengeluaran',   'label' => 'Bahan Keluar ke Produksi','href' => 'admin/inventory/pengeluaran.php',  'ready' => true],
        ['key' => 'transfer',      'label' => 'Transfer / Sisa Produksi','href' => 'admin/inventory/transfer.php',     'ready' => true],
        ['key' => 'repacking',     'label' => 'Repacking',              'href' => 'admin/inventory/repacking.php',     'ready' => true],
        ['key' => 'opname',        'label' => 'Stock Opname',           'href' => 'admin/inventory/opname.php',        'ready' => true],
        ['key' => 'riwayat',       'label' => 'Riwayat Transaksi',      'href' => 'admin/inventory/riwayat.php',       'ready' => true],
        ['key' => 'riwayat-bulan', 'label' => 'Riwayat Stok Bulanan',   'href' => 'admin/inventory/riwayat-bulanan.php','ready' => true],
        ['key' => 'cari-qr',       'label' => 'Cari / Scan QR',         'href' => 'admin/inventory/cari-qr.php',       'ready' => true],
    ]],
    ['group' => 'Master Data', 'items' => [
        ['key' => 'm-bahan',    'label' => 'Master Bahan',           'href' => 'admin/master-data/bahan.php',    'ready' => true],
        ['key' => 'm-gudang',   'label' => 'Master Gudang',          'href' => 'admin/master-data/gudang.php',   'ready' => true],
        ['key' => 'm-supplier', 'label' => 'Master Supplier/PT',     'href' => 'admin/master-data/supplier.php', 'ready' => true],
        ['key' => 'm-wadah',    'label' => 'Master Jenis Wadah',     'href' => 'admin/master-data/jenis-wadah.php','ready' => true],
        ['key' => 'm-satuan',   'label' => 'Master Satuan',          'href' => 'admin/master-data/satuan.php',   'ready' => true],
        ['key' => 'm-shift',    'label' => 'Master Shift',           'href' => 'admin/master-data/shift.php',    'ready' => true],
        ['key' => 'm-lokasi',   'label' => 'Master Lokasi/Rak',      'href' => 'admin/master-data/lokasi.php',   'ready' => true],
        ['key' => 'm-alat',     'label' => 'Master Alat Suhu',       'href' => 'admin/master-data/alat-suhu.php','ready' => true],
        ['key' => 'm-standar',  'label' => 'Standar Suhu & Kelembapan','href' => 'admin/master-data/standar-suhu.php','ready' => true],
        ['key' => 'm-jadwal',   'label' => 'Jadwal Monitoring Suhu', 'href' => 'admin/master-data/jadwal-suhu.php','ready' => true],
    ]],
    ['group' => 'Monitoring Suhu', 'items' => [
        ['key' => 't-dashboard','label' => 'Dashboard Suhu',        'href' => 'admin/temperature/dashboard.php','ready' => true],
        ['key' => 't-harian',   'label' => 'Data Suhu Harian',      'href' => 'admin/temperature/harian.php',   'ready' => true],
        ['key' => 't-laporan-harian', 'label' => 'Laporan Suhu Harian', 'href' => 'admin/temperature/laporan-harian.php', 'ready' => true],
        ['key' => 't-bulanan',  'label' => 'Riwayat Suhu Bulanan',  'href' => 'admin/temperature/riwayat-bulanan.php', 'ready' => true],
        ['key' => 't-alarm',    'label' => 'Alarm Suhu',            'href' => 'admin/temperature/alarm.php',    'ready' => true],
        ['key' => 't-koreksi',  'label' => 'OCR & Koreksi Manual',  'href' => 'admin/temperature/koreksi.php',  'ready' => true],
    ]],
    ['group' => 'Laporan', 'items' => [
        ['key' => 'laporan',    'label' => 'Laporan',               'href' => 'admin/reports/index.php',        'ready' => true],
    ]],
    ['group' => 'Sistem', 'items' => [
        ['key' => 'notifikasi', 'label' => 'Notifikasi',            'href' => 'admin/settings/notifikasi.php',  'ready' => true],
        ['key' => 'audit-log',  'label' => 'Audit Log',             'href' => 'admin/audit-log.php',            'icon' => 'shield', 'ready' => true],
        ['key' => 'riwayat-login','label' => 'Riwayat Login',        'href' => 'admin/settings/riwayat-login.php','ready' => true],
        ['key' => 'petugas',    'label' => 'Petugas (Akun Aplikasi)','href' => 'admin/settings/petugas.php',  'ready' => true],
        ['key' => 'pengaturan-api','label' => 'Pengaturan API',       'href' => 'admin/settings/api.php',       'ready' => true],
        ['key' => 'pengaturan', 'label' => 'Pengaturan Aplikasi',   'href' => 'admin/settings/aplikasi.php',    'ready' => true],
        ['key' => 'impor',      'label' => 'Impor Data (CSV)',      'href' => 'admin/settings/impor.php',       'ready' => true],
        ['key' => 'backup',     'label' => 'Backup Database',       'href' => 'admin/settings/backup.php',      'ready' => true],
        ['key' => 'profil',     'label' => 'Profil dan Password',   'href' => 'change-password.php',            'icon' => 'key',    'ready' => true],
    ]],
];
