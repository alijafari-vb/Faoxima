<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
PanelAccess::endSession();
header('Location: login.php', true, 303);
