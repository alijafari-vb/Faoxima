<?php

require_once __DIR__ . '/../src/bootstrap.php';
\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/lib/ad_boot.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$query = array_filter(array_intersect_key($_GET, array_flip(['q', 'group', 'p'])), 'is_string');
header('Location: textbot.php?' . http_build_query(['view' => 'base'] + $query) . '#base-text', true, 303);
