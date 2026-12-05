<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Pages\SubscriptionFollowups;
use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\BulkDelete;
use Faoxima\Cron\Services\ServiceMonitor;
use Faoxima\Services\Subscriptions\SubscriptionCleanup;
use Faoxima\Services\Renewal\ReservationExecution;
use Faoxima\Services\Renewal\ReservationOrders;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;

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
    } elseif ($path === '/api/user/cleanup-cron') {
        $marker = $stateFile . '.cleanup';
        if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
            file_put_contents($marker, 'deleted');
            echo '{"detail":"Deleted"}';
        } elseif (is_file($marker)) {
            http_response_code(404);
            echo '{"detail":"User not found"}';
        } else {
            echo json_encode([
                'id' => 62, 'username' => 'cleanup-cron', 'status' => 'expired', 'expire' => time() - 3 * 86400,
                'data_limit' => 500, 'used_traffic' => 250, 'data_limit_reset_strategy' => 'no_reset',
            ]);
        }
    } elseif ($path === '/api/user/activated' || $path === '/api/user/waiting') {
        $activated = str_ends_with($path, '/activated');
        echo json_encode([
            'id' => $activated ? 47 : 48, 'username' => basename($path), 'status' => $activated ? 'active' : 'on_hold',
            'expire' => $activated ? time() + 3600 : null, 'data_limit' => 500, 'used_traffic' => $activated ? 250 : 500,
        ]);
    } elseif ($path === '/api/user/offline') {
        http_response_code(503);
        echo '{"detail":"unavailable"}';
    } elseif ($path === '/api/v2/users/depleted' && $_SERVER['REQUEST_METHOD'] === 'PUT') {
        $live = array_replace($live, json_decode(file_get_contents('php://input'), true));
        file_put_contents($stateFile, json_encode($live));
        echo json_encode($live);
    } elseif ($path === '/api/user/depleted/reset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $live['used_traffic'] = 0;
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
if ($pdo->query('SHOW TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('Run this test against a fresh, empty database.');
}

$pdo->exec("CREATE TABLE setting (panel_curl_timeout INT, redis_enabled VARCHAR(10))");
$pdo->exec("INSERT INTO setting VALUES (5, 'off')");
$pdo->exec("CREATE TABLE textbot (id_text VARCHAR(100), text TEXT)");
$pdo->exec("CREATE TABLE marzban_panel (
    id INT, name_panel VARCHAR(100), code_panel VARCHAR(20), type VARCHAR(30), url_panel VARCHAR(250), api_key VARCHAR(50), subvip VARCHAR(10))");
$pdo->exec("INSERT INTO marzban_panel VALUES (1, 'main', 'main-p', 'rebecca', 'http://127.0.0.1:43498', 'fixture-key', 'off'),
    (2, 'elsewhere', 'other-p', 'Manualsale', '', '', 'off')");
$pdo->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, username VARCHAR(32), Balance INT)");
$pdo->exec("INSERT INTO user VALUES ('100', 'real_owner', 9000), ('46', 'other_owner', 0)");
$pdo->exec("CREATE TABLE invoice (
    id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100), Status VARCHAR(40),
    time_sell VARCHAR(30), Service_location VARCHAR(100), name_product VARCHAR(100), price_product VARCHAR(20),
    notifctions TEXT, uuid TEXT, user_info TEXT, invalidated_at INT UNSIGNED NULL) DEFAULT COLLATE=utf8mb4_unicode_ci");
$insert = $pdo->prepare("INSERT INTO invoice (id_invoice, id_user, username, Status, time_sell, Service_location, name_product,
    price_product, notifctions, uuid, user_info, invalidated_at)
    VALUES (?, ?, ?, ?, '1980000000', ?, 'sample-plan', '20000', NULL, ?, ?, NULL)");
$insert->execute(['Exact-Order', '100', 'depleted', 'end_of_volume', 'main', '11111111-2222-4333-8444-555555555555', '{"panel_user_id":46}']);
$insert->execute(['other-46', '46', 'in-name-46', 'active', 'elsewhere', null, '{}']);
$insert->execute(['missing-order', '100', 'missing', 'active', 'main', null, '{}']);
$insert->execute(['offline-order', '100', 'offline', 'active', 'main', null, '{}']);
$insert->execute(['unpaid-order', '100', 'unpaid', 'unpaid', 'main', null, '{}']);
$insert->execute(['newer-depleted', '100', 'depleted', 'removebyuser', 'main', null, '{}']);
$insert->execute(['exhausted-alias', '100', 'legacy-limited', 'limited', 'main', null, '{}']);
$pdo->exec("UPDATE invoice SET time_sell = '1990000000' WHERE id_invoice = 'newer-depleted'");
$pdo->exec("CREATE TABLE service_other (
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

check(!SubscriptionFollowups::available($pdo), 'A pre-upgrade database has no follow-up table');
SubscriptionFollowups::ensureSchema($pdo);
SubscriptionFollowups::ensureSchema($pdo);
check(SubscriptionFollowups::available($pdo), 'Follow-up migration can be retried');
$followupInvoice = SubscriptionsPage::find($pdo, 'Exact-Order');
$request = static fn (): string => bin2hex(random_bytes(16));
$noteToken = $request();
$body = "پیگیری\nچک بعد از تمدید";
check(isset(SubscriptionFollowups::record($pdo, $followupInvoice, 'admin', $noteToken, $body)['success'])
    && isset(SubscriptionFollowups::record($pdo, $followupInvoice, 'admin', $noteToken, $body)['success'])
    && isset(SubscriptionFollowups::record($pdo, $followupInvoice, 'admin2', $noteToken, $body)['error']), 'A note is idempotent and bound to its author');
check(SubscriptionFollowups::notes($pdo, array_replace($followupInvoice, ['id_invoice' => 'exact-order']), '')['rows'] === []
    && SubscriptionFollowups::notes($pdo, array_replace($followupInvoice, ['id_user' => '46']), '')['rows'] === []
    && array_column(SubscriptionFollowups::notes($pdo, $followupInvoice, '')['rows'], 'body') === [$body]
    && SubscriptionFollowups::latestState($pdo, $followupInvoice) === null, 'Notes use exact order and owner identity and do not open follow-up');
check(isset(SubscriptionFollowups::record($pdo, $followupInvoice, 'admin', $request(), str_repeat('آ', 801))['error'])
    && isset(SubscriptionFollowups::record($pdo, array_replace($followupInvoice, ['id_user' => '46']), 'admin', $request(), $body)['error']),
    'Updating requires a valid note and the current owner');
check(isset(SubscriptionFollowups::record($pdo, $followupInvoice, 'admin', $request(), '', 1, '0')['success']), 'Open follow-up');
$defaultList = SubscriptionsPage::listing($pdo, '100', '', '', '', 1, showFollowup: true);
$flaggedList = SubscriptionsPage::listing($pdo, '100', '', 'end_of_volume', 'main', 1, perPage: 1, followupOnly: true);
check(array_column(array_filter($defaultList['rows'], static fn (array $row): bool => (int) $row['needs_followup'] === 1), 'id_invoice') === ['Exact-Order']
    && $flaggedList['total'] === 1 && array_column($flaggedList['rows'], 'id_invoice') === ['Exact-Order']
    && SubscriptionsPage::listing($pdo, '46', '', '', '', 1, followupOnly: true)['total'] === 0, 'Follow-up markers and filtering honor subscription and owner scope');
$opened = (string) SubscriptionFollowups::latestState($pdo, $followupInvoice)['id'];
check(isset(SubscriptionFollowups::record($pdo, $followupInvoice, 'admin2', $request(), '', 0, '0')['error'])
    && isset(SubscriptionFollowups::record($pdo, $followupInvoice, 'admin2', $request(), '', 0, $opened)['success'])
    && SubscriptionsPage::listing($pdo, '', '', '', '', 1, followupOnly: true)['total'] === 0, 'Only the current revision can be closed and it leaves the queue');
for ($i = 1; $i <= 15; $i++) {
    SubscriptionFollowups::record($pdo, $followupInvoice, 'admin', $request(), "Note $i");
}
$latestNotes = SubscriptionFollowups::notes($pdo, $followupInvoice, '');
$olderNotes = SubscriptionFollowups::notes($pdo, $followupInvoice, $latestNotes['older']);
check(count($latestNotes['rows']) === 15 && $latestNotes['rows'][0]['body'] === 'Note 15'
    && count($olderNotes['rows']) === 3 && $olderNotes['rows'][0]['actor_id'] === 'admin2'
    && $olderNotes['older'] === '', 'Notes and state changes paginate without overlap');

$provider = new ManagePanel();
$invoice = SubscriptionsPage::find($pdo, 'Exact-Order');
$panel = SubscriptionsPage::panel($invoice);
$snapshot = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
check($snapshot['state'] === 'live' && $snapshot['status'] === 'limited' && $snapshot['panel_user_id'] === '46'
    && $snapshot['link'] === 'https://subscriptions.test/sub/test-only-secret', 'Live data distinguishes exhausted subscriptions and normalizes the link');
check(SubscriptionsPage::snapshot($pdo, $provider, SubscriptionsPage::find($pdo, 'missing-order'), $panel)['state'] === 'missing'
    && SubscriptionsPage::snapshot($pdo, $provider, SubscriptionsPage::find($pdo, 'offline-order'), $panel)['state'] === 'unavailable', '404 and panel failure have separate states');
check(array_column(SubscriptionsPage::listing($pdo, '', '', '', '', 1, missing: true)['rows'], 'id_invoice') === ['missing-order'],
    'Only an observed missing subscription enters the monitoring queue');
$zeroTraffic = array_column(SubscriptionsPage::listing($pdo, '', '', 'end_of_volume', '', 1,
    product: 'sample-plan', maximums: ['remaining_bytes' => 0])['rows'], 'id_invoice');
sort($zeroTraffic);
check($zeroTraffic === ['Exact-Order', 'exhausted-alias'], 'Plan, status and remaining traffic filters compose');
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

$invoice = SubscriptionsPage::find($pdo, 'Exact-Order');
$current = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
$renew = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $current, '1', 'renew', '5', 'تمدید آزمایشی',
    ['days' => '10', 'policy' => 'reset_all']);
check(!empty($renew['plan']['reset_usage']) && $renew['plan']['target_remaining'] === 5 * 1024 ** 3, 'Renewal previews the resulting quota and usage reset');
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $renew)['success']), 'Immediate renewal succeeds with real Rebecca driver calls');
$invoice = SubscriptionsPage::find($pdo, 'Exact-Order');
$current = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
check($current['used_traffic'] === 0 && $current['data_limit'] === 5 * 1024 ** 3
    && $current['expire'] > time() + 9 * 86400 && $current['expire'] <= time() + 10 * 86400, 'Immediate renewal resets usage and assigns the requested duration');
check((int) $invoice['price_product'] === 20000 && $invoice['name_product'] === 'sample-plan', 'Administrative renewal preserves the original purchase information');
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $renew)['notice']), 'Exact replay of an immediate renewal does not reset twice');

$due = time() + 600;
$options = ['days' => '2', 'policy' => 'carry_all', 'trigger' => 'date', 'date' => (string) $due];
check(isset(SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $current, '1', 'reserve', '1', 'invalid date',
    array_replace($options, ['date' => (string) (time() - 60)]))['error']), 'Past reservation dates are refused');
$queued = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $current, '1', 'reserve', '1', 'تمدید در آینده', $options);
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $queued)['success']), 'Reservation stores a pending job');
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $queued)['notice']), 'Reservation confirmation is idempotent');
check(isset(SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $current, '1', 'reserve', '1', 'duplicate', $options)['error']), 'Another open reservation is refused');
$job = ReservationOrders::reservationByPaymentRef($pdo, 'web-admin:' . $queued['token']);
check($job['status'] === 'pending' && (int) $job['price'] === 0
    && SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel)['data_limit'] === $current['data_limit'], 'Pending reservation does not change the live subscription');
check(ReservationExecution::reservationProcessRow($pdo, $provider, $job, $due + 1)['outcome'] === 'applied', 'Cron applies the reservation once the condition is met');
$job = ReservationOrders::reservationByPaymentRef($pdo, 'web-admin:' . $queued['token']);
check(ReservationExecution::reservationProcessRow($pdo, $provider, $job, $due + 1)['outcome'] === 'skipped', 'Cron never applies a completed reservation again');
$history = SubscriptionsPage::detailsHistory($pdo, 'Exact-Order');
check(count($history['reservations']) === 1 && $history['reservations'][0]['status'] === 'applied'
    && str_contains($history['reservations'][0]['fulfillment'], 'تمدید در آینده')
    && !str_contains(json_encode($history), 'test-only-secret'), 'Successful reservation and reason stay in history without the private link');
$invoice = SubscriptionsPage::find($pdo, 'Exact-Order');
$current = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
check($current['data_limit'] === 6 * 1024 ** 3 && (int) $pdo->query("SELECT Balance FROM user WHERE id = '100'")->fetchColumn() === 9000,
    'The reservation applies quota once and leaves the wallet balance intact');

$queued = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $current, '1', 'reserve', '1', 'cancellation', $options);
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $queued)['success']), 'A completed reservation frees the queue slot');
$job = ReservationOrders::reservationByPaymentRef($pdo, 'web-admin:' . $queued['token']);
check(isset(SubscriptionActions::cancelReservation($pdo, 'other-46', (int) $job['id'], '1')['error']), 'Cannot cancel against another invoice');
check(isset(SubscriptionActions::cancelReservation($pdo, 'Exact-Order', (int) $job['id'], '7')['success']), 'A reservation can be cancelled before processing');
check(ReservationExecution::reservationProcessRow($pdo, $provider, $job, $due + 1)['outcome'] === 'skipped', 'A cancelled reservation cannot be claimed');
$cancelled = ReservationOrders::reservationByPaymentRef($pdo, 'web-admin:' . $queued['token']);
check($cancelled['status'] === 'cancelled' && str_contains($cancelled['fulfillment'], '"cancelled_by":"7"'), 'Cancellation records the actor');

$queued = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $current, '1', 'reserve', '1', 'ownership changes', $options);
check(isset(SubscriptionActions::confirm($pdo, $provider, 'Exact-Order', '1', $queued)['success']), 'Cancelled reservations free the queue slot');
$job = ReservationOrders::reservationByPaymentRef($pdo, 'web-admin:' . $queued['token']);
$pdo->exec("UPDATE invoice SET id_user = '46' WHERE id_invoice = 'Exact-Order'");
check(ReservationExecution::reservationProcessRow($pdo, $provider, $job, $due + 1)['reason'] === 'subscription_identity_changed',
    'A scheduled job cannot modify a subscription transferred to another user');

$insert->execute(['first-connection', '100', 'activated', 'send_on_hold', 'main', null, '{"subscription_url":"https://saved.test/sub/token"}']);
$insert->execute(['waiting-connection', '100', 'waiting', 'send_on_hold', 'main', null, '{}']);
$pending = SubscriptionsPage::find($pdo, 'first-connection');
$activated = SubscriptionsPage::snapshot($pdo, $provider, $pending, $panel);
$current = SubscriptionsPage::find($pdo, 'first-connection');
$cached = json_decode($current['user_info'], true);
check($activated['status'] === 'active' && $activated['invoice_status'] === 'active' && $current['Status'] === 'active'
    && $cached['expire'] === $activated['expire'] && $cached['used_traffic'] === 250
    && $cached['subscription_url'] === 'https://saved.test/sub/token', 'Opening admin details synchronizes a first connection without replacing the saved delivery link');
check(SubscriptionInvoice::savePanelSnapshot($pdo, $pending, ['status' => 'on_hold', 'expire' => null]) === 'send_on_hold'
    && SubscriptionsPage::find($pdo, 'first-connection')['Status'] === 'active', 'An older observation cannot undo a committed state and expiry');
check(SubscriptionsPage::listing($pdo, '100', 'order:first-connection', 'active', '', 1)['rows'][0]['days_remaining'] === 1,
    'Cached admin listing and active filter agree after the first connection');
check(SubscriptionsPage::snapshot($pdo, $provider, SubscriptionsPage::find($pdo, 'waiting-connection'), $panel)['pending']
    && ids('order:waiting-connection', status: 'send_on_hold') === ['waiting-connection'], 'Traffic by itself does not replace a confirmed pending state');

$pdo->exec('ALTER TABLE setting ADD cron_status TEXT');
$pdo->exec("UPDATE setting SET cron_status = '{\"volume\":false,\"day\":false,\"remove\":false,\"remove_volume\":false}'");
$pdo->exec("CREATE TABLE topicid (report VARCHAR(30), idreport VARCHAR(30))");
$pdo->exec("INSERT INTO topicid VALUES ('reportcron', 'fixture')");
$pdo->exec("INSERT INTO textbot VALUES ('text_Purchased_services', 'اشتراک‌های من')");
$pdo->exec('ALTER TABLE user ADD status_cron INT DEFAULT 0');
$pdo->exec("ALTER TABLE marzban_panel ADD inboundstatus VARCHAR(20) DEFAULT 'off'");
$pdo->exec('ALTER TABLE invoice ADD time_cron BIGINT, ADD bottype VARCHAR(50)');
$pdo->exec('UPDATE invoice SET time_cron = UNIX_TIMESTAMP()');
$pdo->exec("UPDATE invoice SET Status = 'on_hold', user_info = '{}', time_cron = NULL WHERE id_invoice = 'first-connection'");
$pdo->exec("UPDATE invoice SET time_cron = NULL WHERE id_invoice = 'waiting-connection'");
(new ServiceMonitor())->RunNotifactions();
check(SubscriptionsPage::listing($pdo, '100', 'order:first-connection', 'active', '', 1)['rows'][0]['days_remaining'] === 1
    && SubscriptionsPage::find($pdo, 'waiting-connection')['Status'] === 'send_on_hold', 'Scheduled checks synchronize the first connection even with all notifications disabled');

$now = time();
$timeFlags = ['remove' => true];
$volumeFlags = ['remove_volume' => true];
$grace = ['removedayc' => '2', 'cronvolumere' => '3'];
$limited = ['status' => 'limited', 'expire' => 0, 'data_limit' => 500, 'used_traffic' => 500,
    'data_limit_reset' => 'no_reset', 'online_at' => '2000-01-01', 'panel_user_id' => '60'];
$local = ['Status' => 'end_of_volume', 'user_info' => '{}'];
check(SubscriptionCleanup::due($local, $limited, 'rebecca', $timeFlags, $grace, $now) === null,
    'Unlimited time does not trigger expiration cleanup');
$expired = array_replace($limited, ['status' => 'expired', 'expire' => $now - 2 * 86400]);
check(SubscriptionCleanup::due($local, $expired, 'rebecca', $timeFlags, $grace, $now - 1) === null
    && SubscriptionCleanup::due($local, $expired, 'rebecca', $timeFlags, $grace, $now) === 'removeTime', 'Expiration waits for the full grace period');
$observed = SubscriptionCleanup::observe($limited, [], $now);
check(SubscriptionCleanup::due($local, $limited, 'rebecca', $volumeFlags, $grace, $now) === null,
    'A first observation does not inherit the age of the last connection');
$recorded = array_replace($local, ['user_info' => json_encode($observed)]);
check(SubscriptionCleanup::due($recorded, $limited, 'rebecca', $volumeFlags, $grace, $now + 3 * 86400) === 'removevolume'
    && SubscriptionCleanup::due($recorded, array_replace($limited, ['status' => 'expired']), 'rebecca', $volumeFlags, $grace, $now + 3 * 86400) === 'removevolume'
    && SubscriptionCleanup::due($recorded, array_replace($limited, ['data_limit_reset' => 'month']), 'rebecca', $volumeFlags, $grace, $now + 3 * 86400) === null,
    'Volume grace is tied to the observation and recurring quotas are protected');
$replenished = SubscriptionCleanup::observe(array_replace($limited, ['status' => 'active', 'data_limit' => 1000]), $observed, $now);
check(!isset($replenished['volume_exhausted_at'])
    && SubscriptionCleanup::observe($limited, $replenished, $now + 1)['volume_exhausted_at'] === $now + 1,
    'Replenishment clears the previous observation');
check(SubscriptionCleanup::observe(array_replace($limited, ['panel_user_id' => '61']), $observed, $now + 1)['volume_exhausted_at'] === $now + 1,
    'An observed replacement account cannot inherit an old cleanup clock');

$pdo->exec('CREATE TABLE cancel_service (id_invoice VARCHAR(200), status VARCHAR(30))');
$pdo->exec('CREATE TABLE Payment_report (id_user VARCHAR(40), payment_Status VARCHAR(30), id_invoice VARCHAR(200))');
$insert->execute(['cleanup-order', '100', 'cleanup', 'end_of_volume', 'main', null,
    json_encode(SubscriptionCleanup::observe(array_replace($limited, ['username' => 'cleanup']), [], $now - 4 * 86400))]);
$cleanupInvoice = SubscriptionsPage::find($pdo, 'cleanup-order');
$cleanupProvider = new class($limited + ['username' => 'cleanup']) {
    public int $deletions = 0;
    public function __construct(public array $live) {}
    public function DataUser(): array { return $this->live; }
    public function RemoveUser(): array
    {
        $this->deletions++;
        $this->live = ['status' => 'Unsuccessful', 'http_code' => 404];
        return ['status' => 'Unsuccessful'];
    }
};
$processCleanup = static fn () => SubscriptionCleanup::process($pdo, $cleanupProvider, $cleanupInvoice, 'rebecca', $volumeFlags, $grace);
$pdo->exec("INSERT INTO cancel_service VALUES ('cleanup-order', 'waiting')");
check($processCleanup() === 'skipped' && $cleanupProvider->deletions === 0, 'An open refund protects the subscription');
$pdo->exec("UPDATE cancel_service SET status = 'reject'");
$cleanupProvider->live['panel_user_id'] = '61';
check($processCleanup() === 'skipped' && $cleanupProvider->deletions === 0, 'A reused username with a different Rebecca ID is protected');
$cleanupProvider->live['panel_user_id'] = '60';
check($processCleanup() === 'remove_failed' && $cleanupProvider->deletions === 1
    && SubscriptionCleanup::pendingAttempt(SubscriptionsPage::find($pdo, 'cleanup-order')) !== null,
    'An ambiguous provider response records the attempt and keeps local visibility until reconciled');
check($processCleanup() === 'removevolume' && $cleanupProvider->deletions === 1
    && SubscriptionsPage::find($pdo, 'cleanup-order') === null, 'A confirmed missing account archives the original invoice without deleting twice');
check((int) $pdo->query("SELECT price_product FROM invoice WHERE id_invoice = 'cleanup-order' AND Status = 'removevolume'")->fetchColumn() === 20000,
    'Cleanup retains the original purchase and price');
$insert->execute(['cron-cleanup-order', '100', 'cleanup-cron', 'end_of_time', 'main', null, '{"panel_user_id":"62"}']);
$pdo->exec('ALTER TABLE setting ADD removedayc INT DEFAULT 2, ADD cronvolumere INT DEFAULT 3');
$pdo->prepare('UPDATE setting SET cron_status = ?')->execute([json_encode([
    'volume' => false, 'day' => false, 'remove' => true, 'remove_volume' => false,
])]);
\Faoxima\Core\Database\SelectCache::clearSelectCache('setting');
(new ServiceMonitor())->RunNotifactions();
check($pdo->query("SELECT Status FROM invoice WHERE id_invoice = 'cron-cleanup-order'")->fetchColumn() === 'removeTime'
    && $provider->DataUser('main', 'cleanup-cron')['http_code'] === 404, 'Scheduled cleanup verifies a real Rebecca DELETE and archives the bot subscription');
echo "Web admin subscription search, confirmed operations, and history passed.\n";
