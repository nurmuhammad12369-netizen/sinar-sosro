<?php
// Salin menjadi config.local.php lalu sesuaikan. Hanya isi nilai yang berbeda dari bawaan.
return [
    'app' => [
        'debug'    => false,
        'base_url' => '/sinar_sosro_gudang/public',   // '' bila memakai virtual host
    ],
    'db' => [
        'host' => '127.0.0.1',
        'name' => 'sinar_sosro_gudang',
        'user' => 'ssg_app',
        'pass' => 'GANTI_DENGAN_PASSWORD_KUAT',
    ],
];
