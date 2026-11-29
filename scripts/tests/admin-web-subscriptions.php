<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\BulkDelete;
use Faoxima\Services\Renewal\ReservationStore;

// FAOXIMA_TEST_PANEL_STATE="$(mktemp -d)/panel.json" php -S 127.0.0.1:43498 scripts/tests/admin-web-subscriptions.php
// Use a disposable MariaDB/MySQL database with CREATE/ALTER privileges.
if (PHP_SAPI === 'cli-server') {
    header('Content-Type: application/json');
    $stateFile = getenv('FAOXIMA_TEST_PANEL_STATE') ?: throw new RuntimeException('Set a temporary fixture state path.');
    $live = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : [
        'id' => 46, 'username' => 'depleted', 'data_limit' => 10 * 1024 ** 3, 'used_traffic' => 10 * 1024 ** 3,
        'expire' => 2100000000, 'status' => 'limited', 'online_at' => '2026-11-20T14:00:00Z',
        'subscription_url' => 'https://subscriptions.test:443/sub/test-only-secret', 'links' => [],
    ];
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path === '/api/users') {
        echo json_encode(['total' => 1, 'users' => [$live]]);
    } elseif ($path === '/api/users/onlines') {
        echo '["depleted"]';
    } elseif ($path === '/api/user/depleted') {
        echo json_encode($live);
    } elseif ($path === '/api/user/offline') {
        http_response_code(503);
        echo '{"detail":"unavailable"}';
    } elseif ($path === '/api/v2/users/depleted' && $_SERVER['REQUEST_METHOD'] === 'PUT') {
        $live = array_replace($live, json_decode(file_get_contents('php://input'), true));
        file_put_contents($stateFile, json_encode($live));
        echo json_encode($live);
    } else {
        http_response_code(404);
        echo '{"detail":"User not found"}';
    }
    return;
}
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__, 2) . '/panels.php';
restore_exception_handler();

$pdo = new PDO(
    getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Set FAOXIMA_TEST_DSN to a disposable database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);
$pdo->exec("CREATE TEMPORARY TABLE setting (panel_curl_timeout INT, redis_enabled VARCHAR(10))");
$pdo->exec("INSERT INTO setting VALUES (5, 'off')");
$pdo->exec("CREATE TEMPORARY TABLE textbot (id_text VARCHAR(100), text TEXT)");
$pdo->exec("CREATE TEMPORARY TABLE marzban_panel (
    id INT, name_panel VARCHAR(100), code_panel VARCHAR(20), type VARCHAR(30), url_panel VARCHAR(250), api_key VARCHAR(50), subvip VARCHAR(10))");
$pdo->exec("INSERT INTO marzban_panel VALUES (1, 'main', 'main-p', 'rebecca', 'http://127.0.0.1:43498', 'fixture-key', 'off'),
    (2, 'elsewhere', 'other-p', 'Manualsale', '', '', 'off')");
$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, username VARCHAR(32), Balance INT)");
$pdo->exec("INSERT INTO user VALUES ('100', 'real_owner', 9000), ('46', 'other_owner', 0)");
$pdo->exec("CREATE TEMPORARY TABLE invoice (
    id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100), Status VARCHAR(40),
    time_sell VARCHAR(30), Service_location VARCHAR(100), name_product VARCHAR(100), price_product VARCHAR(20),
    notifctions TEXT, uuid TEXT, user_info TEXT, invalidated_at INT UNSIGNED NULL) DEFAULT COLLATE=utf8mb4_unicode_ci");
$insert = $pdo->prepare("INSERT INTO invoice VALUES (?, ?, ?, ?, '1980000000', ?, 'sample-plan', '20000', NULL, ?, ?, NULL)");
$insert->execute(['Exact-Order', '100', 'depleted', 'end_of_volume', 'main', '11111111-2222-4333-8444-555555555555', '{"panel_user_id":46}']);
$insert->execute(['other-46', '46', 'in-name-46', 'active', 'elsewhere', null, '{}']);
$insert->execute(['missing-order', '100', 'missing', 'active', 'main', null, '{}']);
$insert->execute(['offline-order', '100', 'offline', 'active', 'main', null, '{}']);
$insert->execute(['unpaid-order', '100', 'unpaid', 'unpaid', 'main', null, '{}']);
$insert->execute(['newer-depleted', '100', 'depleted', 'removebyuser', 'main', null, '{}']);
$insert->execute(['exhausted-alias', '100', 'legacy-limited', 'limited', 'main', null, '{}']);
$pdo->exec("UPDATE invoice SET time_sell = '1990000000' WHERE id_invoice = 'newer-depleted'");
$pdo->exec("CREATE TEMPORARY TABLE service_other (
    id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100), value VARCHAR(1000),
    type VARCHAR(50), time VARCHAR(40), price INT, output TEXT, status VARCHAR(30))");

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function ids(string $query, string $owner = '', string $status = '', string $location = ''): array
{
    $result = SubscriptionsPage::listing($GLOBALS['pdo'], $owner, $query, $status, $location, 1);
    return array_column($result['rows'], 'id_invoice');
}

check(ids('۴۶') === ['Exact-Order'], 'Exact numeric subscription ID wins over Telegram and username substring');
check(ids('tg:۴۶') === ['other-46'] && ids('@real_owner', status: 'end_of_volume') === ['exhausted-alias', 'Exact-Order'], 'Telegram search respects its intended scope and equivalent statuses');
check(ids('https://t.me/real_owner', location: 'elsewhere') === [], 'Telegram link search respects location filter');
check(ids('order:Exact-Order') === ['Exact-Order'] && ids('order:exact-order') === [], 'Order lookup is exact and case-sensitive');
check(ids('11111111-2222-4333-8444-555555555555') === ['Exact-Order'] && ids('https://subscriptions.test/sub/test-only-secret') === ['Exact-Order'], 'UUID and subscription link lookup work for depleted subscriptions');
check(ids('46', '46') === ['other-46'] && ids('order:unpaid-order') === [] && ids('order:newer-depleted') === [], 'Owner scope and unpaid/archive exclusion');

$provider = new ManagePanel();
$invoice = SubscriptionsPage::find($pdo, 'Exact-Order');
$panel = SubscriptionsPage::panel($invoice);
$snapshot = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
check($snapshot['state'] === 'live' && $snapshot['status'] === 'limited' && $snapshot['panel_user_id'] === '46'
    && $snapshot['link'] === 'https://subscriptions.test/sub/test-only-secret', 'Live data distinguishes exhausted subscriptions and normalizes the link');
check(SubscriptionsPage::snapshot($pdo, $provider, SubscriptionsPage::find($pdo, 'missing-order'), $panel)['state'] === 'missing'
    && SubscriptionsPage::snapshot($pdo, $provider, SubscriptionsPage::find($pdo, 'offline-order'), $panel)['state'] === 'unavailable', '404 and panel failure have separate states');
check(SubscriptionsPage::snapshot($pdo, $provider, $invoice, [])['state'] === 'unavailable'
    && SubscriptionsPage::snapshot($pdo, $provider, $invoice, ['type' => 'Manualsale'])['state'] === 'unsupported', 'Missing configuration and unsupported providers differ');

$insert->execute(['duplicate', '46', 'depleted', 'active', 'main', null, null]);
check(SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel)['state'] === 'ambiguous', 'Duplicate panel identity prevents read and administrative mutation');
$pdo->exec("DELETE FROM invoice WHERE id_invoice = 'duplicate'");

$preview = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $snapshot, '1', 'vol', '۲٫۵', 'آزمایش جبران');
check(isset($preview['plan']) && $preview['plan']['data_limit'] === (int) (12.5 * 1024 ** 3)
    && $preview['plan']['expire'] === $snapshot['expire'], 'Gift preview keeps time and accepts Persian decimals');
check(isset(SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $snapshot, '1', 'vol', '1', 'https://private.test/sub/hidden')['error']), 'Private links are rejected in audit reasons');
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '2', $preview)['error'])
    && isset(SubscriptionActions::confirm($pdo, $provider, 'other-46', '1', $preview)['error']), 'Preview is bound to the administrator and order');
$pdo->exec("UPDATE invoice SET Status = 'disabled' WHERE id_invoice = 'Exact-Order'");
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $preview)['error']), 'Stale preview is refused');
$pdo->exec("UPDATE invoice SET Status = 'end_of_volume' WHERE id_invoice = 'Exact-Order'");

$result = SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $preview);
check(isset($result['success']), 'Real renewal driver verifies the volume gift: ' . json_encode($result));
$invoice = SubscriptionsPage::find($pdo, 'Exact-Order');
$after = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
check($after['data_limit'] === (int) (12.5 * 1024 ** 3) && $after['used_traffic'] === $snapshot['used_traffic']
    && $after['expire'] === $snapshot['expire'] && (int) $invoice['price_product'] === 20000
    && (int) $pdo->query("SELECT Balance FROM user WHERE id = '100'")->fetchColumn() === 9000, 'Volume gift keeps used traffic, time, purchase amount and wallet');
check($pdo->query("SELECT Status FROM invoice WHERE id_invoice = 'newer-depleted'")->fetchColumn() === 'removebyuser', 'An archived namesake is never updated');
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $preview)['notice']), 'Replay is recognized by the verified operation ID');
$history = SubscriptionsPage::detailsHistory($pdo, 'Exact-Order');
check(count($history['renewals']) === 1 && $history['renewals'][0]['state'] === 'verified'
    && str_contains($history['renewals'][0]['finalize_context'], 'آزمایش جبران')
    && !str_contains(json_encode($history), 'test-only-secret'), 'Exactly one audit row stores the reason and omits the full link');

$preview = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $after, '1', 'days', '3', 'time gift');
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $preview)['success']), 'Time gift succeeds');
$invoice = SubscriptionsPage::find($pdo, 'Exact-Order');
$after = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
check($after['expire'] === $snapshot['expire'] + 3 * 86400 && $after['data_limit'] === (int) (12.5 * 1024 ** 3), 'Time gift keeps traffic');
$preview = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $after, '1', 'disabled', '', 'panel check');
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $preview)['success']), 'Disable verifies the real driver response');
$invoice = SubscriptionsPage::find($pdo, 'Exact-Order');
$after = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
check($invoice['Status'] === 'disablebyadmin' && $after['status'] === 'disabled', 'Admin lock agrees with bot and Mini App');
$preview = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $after, '1', 'active', '', 'end of panel check');
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $preview)['success']), 'Enable verifies and removes the admin lock');
$history = SubscriptionsPage::detailsHistory($pdo, 'Exact-Order');
check(count($history['status']) === 2 && array_column($history['status'], 'status') === ['verified', 'verified'], 'Both status changes are audited');
$online = SubscriptionsPage::listing($pdo, '100', '', '', '', 1, sort: 'username:a', online: true);
check(array_column($online['rows'], 'id_invoice') === ['Exact-Order'] && $online['unavailable'] === 0, 'Online filtering respects the Telegram owner and exact configured panel');
$allOnline = SubscriptionsPage::listing($pdo, '', '', '', '', 1, online: true);
check($allOnline['total'] === 1 && $allOnline['unavailable'] === 1, 'An unsupported panel is distinguishable from a confirmed offline account');
$pdo->exec("UPDATE invoice SET user_info = '{\"expire\":2100000000,\"data_limit\":500,\"used_traffic\":150}' WHERE id_invoice = 'missing-order'");
$lowest = SubscriptionsPage::listing($pdo, '100', '', '', 'main', 1, 1, 'remaining_bytes:a');
check(array_column($lowest['rows'], 'id_invoice') === ['exhausted-alias'], 'Volume is sorted before page slicing, with known exhaustion first');
$record = $pdo->query("SELECT MAX(id) FROM service_other WHERE type = 'admin_subscription_status'")->fetchColumn();
check(BulkDelete::fx_bulk_delete_ids($pdo, 'service_other', 'id', [$record], scope: "type <> 'admin_subscription_status'") === 0, 'Protected history cannot be deleted by selecting its ID');
echo "Web admin subscription search, confirmed operations, and history passed.\n";
