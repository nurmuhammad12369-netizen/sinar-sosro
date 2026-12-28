<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/core/bootstrap.php';

if (!is_post()) {
    redirect('index.php');
}
Csrf::require();
Auth::logout();
Flash::add('success', 'Anda telah keluar.');
redirect('login.php');
