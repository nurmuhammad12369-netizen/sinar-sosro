<?php
declare(strict_types=1);
// Front controller REST API v1. Tanpa sesi/cookie; autentikasi memakai token Bearer.
define('API_MODE', true);
require_once dirname(__DIR__, 3) . '/app/core/bootstrap.php';
require_once APP_PATH . '/api/routes.php';
api_dispatch();
