<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/core/bootstrap.php';
redirect(Auth::user() ? 'admin/dashboard.php' : 'login.php');
