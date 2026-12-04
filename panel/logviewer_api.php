<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Actions\LogViewerActions;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\LogviewerApiPage;

require_once __DIR__ . '/../src/bootstrap.php';
if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}
ini_set('display_errors', '0');
Csrf::fx_session_start();

$action = '';
$bufferLevel = ob_get_level();
try {
    ob_start();
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/lib/ad_boot.php';
    require_once __DIR__ . '/lib/logviewer.php';
    ob_end_clean();

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $parameters = $method === 'POST' ? $_POST : $_GET;
    $action = is_string($parameters['action'] ?? null) ? $parameters['action'] : '';
    $expected = match ($action) {
        'delete_file', 'delete_bulk' => 'POST',
        'list', 'stats', 'read', 'download', 'delete_preview' => 'GET',
        default => null,
    };
    if ($expected === null) {
        LogviewerApiPage::lv_fail('invalid', 400);
    }
    if ($method !== $expected) {
        header('Allow: ' . $expected);
        LogviewerApiPage::lv_fail('method', 405);
    }

    session_write_close();
    LogViewerActions::handle($action, $parameters);
} catch (Throwable $error) {
    while (ob_get_level() > $bufferLevel) {
        ob_end_clean();
    }
    error_log(sprintf('[logviewer] %s in %s:%d', $error::class, basename($error->getFile()), $error->getLine()));
    LogviewerApiPage::lv_fail('server', 500);
}
