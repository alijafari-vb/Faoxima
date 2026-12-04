<?php

require_once dirname(__DIR__) . '/src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    $configured = getenv('FAOXIMA_CRON_HTTP_SECRET');
    $legacy = ($configured === false || $configured === '') && getenv('FAOXIMA_ALLOW_LEGACY_HTTP_CRON') === '1';
    if (!$legacy && !\Faoxima\Admin\Security\OperationalSecret::matches('FAOXIMA_CRON_HTTP_SECRET', $_SERVER['HTTP_X_CRON_TOKEN'] ?? null)) {
        http_response_code(401);
        return;
    }
}

return \Faoxima\Cron\Dispatcher::run();
