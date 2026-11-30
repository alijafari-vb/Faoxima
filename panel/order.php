<?php
require_once dirname(__DIR__) . '/src/bootstrap.php';
ob_start();







register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log('[order.php] fatal: ' . $err['message'] . ' @ ' . basename($err['file']) . ':' . $err['line']);
        if (!headers_sent()) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'server_error', 'message' => \Faoxima\Admin\Web\Support\OrderEndpoint::fx_order_messages()['server_error']], JSON_UNESCAPED_UNICODE);
        }
    }
});

try {
    \Faoxima\Admin\Web\Support\Csrf::fx_session_start();
    require_once __DIR__ . '/../config.php';
    if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
    require_once __DIR__ . '/lib/csrf.php';
    require_once __DIR__ . '/lib/ordering.php';

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('database connection unavailable');
    }

    $username = $_SESSION['user'] ?? null;
    $admin = is_string($username) && $username !== '' ? \Faoxima\Admin\Security\WebAccess::findByUsername($pdo, $username) : false;
    if (!$admin) {
        \Faoxima\Admin\Web\Support\OrderEndpoint::fx_order_respond(401, ['ok' => false, 'error' => 'unauthorized']);
    }
    if (!\Faoxima\Admin\Security\WebAccess::allowsRole($admin, ['administrator'], $adminnumber ?? null)
        || !\Faoxima\Admin\Web\Support\Csrf::fx_admin_ip_allowed($admin['iplogin'] ?? null)) {
        \Faoxima\Admin\Web\Support\OrderEndpoint::fx_order_respond(403, ['ok' => false, 'error' => 'forbidden']);
    }

    \Faoxima\Admin\Web\OrderController::dispatch($pdo, $_SERVER['REQUEST_METHOD'], $_GET, $_POST, $_SERVER, [\Faoxima\Admin\Web\Support\Csrf::class, 'fx_csrf_token'], [\Faoxima\Admin\Web\Support\OrderEndpoint::class, 'fx_order_respond']);
} catch (\Throwable $e) {
    \Faoxima\Admin\Web\Support\OrderEndpoint::fx_order_fail('request', $e);
}
