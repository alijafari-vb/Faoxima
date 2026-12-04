<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

header('Location: settings.php?section=reporting', true, 303);
exit;
