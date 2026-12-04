<?php

ini_set('error_log', 'error_log');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';

use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionAccess;

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
$scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
$token = trim(substr($requestPath, strlen($scriptDir)), '/');
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

try {
    $invoice = SubscriptionAccess::lookup($pdo, $token, ServiceSearch::VISIBLE_STATUS);
    if ($invoice === null) {
        http_response_code(404);
        return;
    }

    $provider = new ManagePanel();
    $data = $provider->DataUser($invoice['Service_location'], $invoice['username'], 'links', (string) $invoice['id_invoice']);
    if (($data['status'] ?? 'Unsuccessful') === 'Unsuccessful') {
        http_response_code(502);
        return;
    }
    echo implode("\r\r", $data['links'] ?? []);
} catch (Throwable $error) {
    error_log('Subscription delivery failed: ' . get_class($error));
    http_response_code(503);
}
