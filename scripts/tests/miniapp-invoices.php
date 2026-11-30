<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\MiniApp;
use Faoxima\Services\Renewal\ReservationStore;

// Start the Rebecca fixture with: php -S 127.0.0.1:43497 scripts/tests/service-search.php
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MariaDB/MySQL database.');

if (!isset($argv[1])) {
    $php = getenv('FAOXIMA_TEST_PHP') ?: PHP_BINARY;
    $scenarios = [
        'home' => ['recent-a' => true, 'recent-b' => false, 'recent-c' => false],
        'list' => ['recent-a' => true, 'recent-b' => false, 'recent-c' => false, 'old' => true],
        'filtered' => ['recent-c' => false],
        'without-queue' => ['recent-a' => false, 'recent-b' => false, 'recent-c' => false, 'old' => false],
    ];
    foreach ($scenarios as $scenario => $expected) {
        $process = proc_open([$php, __FILE__, $scenario], [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException("Could not run $scenario");
        }
        $raw = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $payload = json_decode($raw, true);
        $items = $payload['obj']['items'] ?? [];
        $actual = array_column($items, 'has_queued_renewal', 'id_invoice');
        if ($exit !== 0 || ($payload['status'] ?? false) !== true
            || ($payload['obj']['total'] ?? null) !== ($scenario === 'filtered' ? 1 : 4) || $actual !== $expected) {
            throw new RuntimeException("Mini App invoices failed for $scenario. Response: $raw");
        }
        foreach ($items as $item) {
            if (array_key_exists('user_info', $item) || array_key_exists('id_user', $item)) {
                throw new RuntimeException('List response contained internal subscription data.');
            }
        }
        $byId = array_column($items, null, 'id_invoice');
        if ($scenario === 'filtered' && ($byId['recent-c']['status'] !== 'end_of_time' || $byId['recent-c']['days_remaining'] !== 0)) {
            throw new RuntimeException('Cached status and usage disagree.');
        }
        if ($scenario !== 'filtered' && ($byId['recent-a']['status'] !== 'active' || $byId['recent-a']['Status'] !== 'active'
            || $byId['recent-a']['expires_at'] !== 2000000000 || $byId['recent-a']['days_remaining'] < 1
            || $byId['recent-b']['status'] !== 'send_on_hold' || $byId['recent-b']['days_remaining'] !== null)) {
            throw new RuntimeException("Mini App failed to display the activation and expiry consistently for $scenario.");
        }
        echo "Mini App invoices: $scenario passed.\n";
    }
    exit;
}

restore_exception_handler();
$scenario = $argv[1];
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$pdo->exec("CREATE TEMPORARY TABLE setting (redis_enabled VARCHAR(10), panel_curl_timeout INT)");
$pdo->exec("INSERT INTO setting VALUES ('off', 5)");
$pdo->exec("CREATE TEMPORARY TABLE admin (id_admin VARCHAR(40), rule VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE channels (link VARCHAR(100))");
$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40), token VARCHAR(40), User_Status VARCHAR(30), joinchannel VARCHAR(20))");
$pdo->exec("INSERT INTO user VALUES ('10', 'test-customer-token', 'Active', 'active')");
$pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', \Faoxima\Api\Runtime\Auth::sessionTableDefinition()));
$pdo->exec("CREATE TEMPORARY TABLE marzban_panel (name_panel VARCHAR(100), type VARCHAR(30), url_panel VARCHAR(250), api_key VARCHAR(50))");
$pdo->exec("INSERT INTO marzban_panel VALUES ('east', 'rebecca', 'http://127.0.0.1:43497/east', 'fixture-api-key'), ('west', 'Manualsale', '', '')");
$pdo->exec("CREATE TEMPORARY TABLE invoice (
    id_invoice VARCHAR(40) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100), Service_location VARCHAR(100),
    Status VARCHAR(40), time_sell BIGINT, Service_time INT, name_product VARCHAR(100), user_info TEXT
) DEFAULT COLLATE=utf8mb4_unicode_ci");

$order = $pdo->prepare("INSERT INTO invoice VALUES (?, ?, ?, ?, ?, ?, 30, 'test-plan', '{}')");
$now = time();
$order->execute(['recent-a', '10', 'same-name', 'east', 'send_on_hold', $now - 10]);
$order->execute(['recent-b', '10', 'same-name', 'west', 'send_on_hold', $now - 20]);
$pdo->exec("UPDATE invoice SET user_info = '{\"status\":\"on_hold\",\"expire\":null,\"data_limit\":500,\"used_traffic\":250}' WHERE id_invoice = 'recent-b'");
$order->execute(['recent-c', '10', 'third', 'east', 'active', $now - 30]);
$order->execute(['old', '10', 'fourth', 'east', 'active', $now - 40]);
$order->execute(['other-owner', '20', 'same-name', 'east', 'active', $now - 5]);
$order->execute(['unpaid', '10', 'pending-payment', 'east', 'unpaid', $now - 1]);

if ($scenario !== 'without-queue') {
    $pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', ReservationStore::queuedTableDdl()));
    $reservation = $pdo->prepare("INSERT INTO queued_renewal
        (id_invoice, id_user, username, name_panel, code_panel, code_product, new_limit_gb, time_day, price, status, created_at)
        VALUES (?, ?, ?, ?, 'test-panel', 'test-plan', '20', '30', '1000', ?, 'test')");
    $reservation->execute(['recent-a', '10', 'same-name', 'east', 'pending']);
    $reservation->execute(['recent-c', '10', 'third', 'east', 'done']);
    $reservation->execute(['old', '10', 'fourth', 'east', 'retry']);
    $reservation->execute(['other-owner', '20', 'same-name', 'east', 'pending']);
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . \Faoxima\Api\Runtime\Auth::issueToken(10);
$payload = $scenario === 'home'
    ? ['actions' => 'invoices', 'page' => '1', 'limit' => '3']
    : ['actions' => 'invoices', 'page' => '1', 'limit' => '10', 'sort' => 'recent', 'direction' => 'desc'];
if ($scenario === 'filtered') {
    $expired = $pdo->prepare("UPDATE invoice SET user_info = ? WHERE id_invoice = 'recent-c'");
    $expired->execute([json_encode(['expire' => $now - 1, 'data_limit' => 1000, 'used_traffic' => 100])]);
    $payload['status_filter'] = 'expired';
    $payload['page'] = '42';
}
MiniApp::dispatch($payload, [MiniApp::class, 'rx_miniapp_user']);
