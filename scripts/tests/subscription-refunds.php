<?php

declare(strict_types=1);

use Faoxima\Services\Fulfillment\SubscriptionRefunds;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Set FAOXIMA_TEST_DSN to a disposable MySQL/MariaDB database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);

function check(bool $outcome, string $message): void
{
    if (!$outcome) {
        throw new RuntimeException($message);
    }
}

function telegram($method, $payload, $token = null): array
{
    $GLOBALS['notifications'][] = [$method, $payload];
    return ['ok' => $GLOBALS['delivery']];
}

$pdo->exec("CREATE TEMPORARY TABLE invoice (id_invoice VARCHAR(40) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100),
    Status VARCHAR(40), name_product VARCHAR(100), Service_location VARCHAR(100), Service_time VARCHAR(10), price_product INT, time_sell VARCHAR(200) DEFAULT '1700000000',
    discount_amount VARCHAR(200), discount_code VARCHAR(200)) DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TEMPORARY TABLE cancel_service (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40),
    username VARCHAR(100), description TEXT, status VARCHAR(25))");
$pdo->exec("CREATE TEMPORARY TABLE service_other (id_user VARCHAR(40), username VARCHAR(100), status VARCHAR(25),
    type VARCHAR(30), value VARCHAR(150), price DECIMAL(12,2), id INT AUTO_INCREMENT PRIMARY KEY,
    time VARCHAR(40), output TEXT)");
$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, Balance INT)");
$pdo->exec("CREATE TEMPORARY TABLE setting (redis_enabled VARCHAR(20))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TEMPORARY TABLE marzban_panel (name_panel VARCHAR(100), type VARCHAR(40), shop_features TEXT)");
$pdo->exec("INSERT INTO marzban_panel VALUES ('east', 'rebecca', '{\"refund\":\"1\"}'), ('west', 'rebecca', '{\"refund\":\"1\"}')");
$pdo->exec("CREATE TEMPORARY TABLE admin (id_admin VARCHAR(40), rule VARCHAR(30))");
$pdo->exec("INSERT INTO admin VALUES ('99', 'administrator'), ('98', 'Seller')");
$pdo->exec("CREATE TEMPORARY TABLE nm_config_stock (assigned_invoice VARCHAR(40))");
$pdo->exec("CREATE TEMPORARY TABLE wallet_ledger (
    id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), direction VARCHAR(10), amount INT, balance_after INT,
    category VARCHAR(40), description TEXT, id_order VARCHAR(40), ref_table VARCHAR(40), ref_id VARCHAR(40)
)");
$pdo->exec("INSERT INTO user VALUES ('10', 1000), ('20', 3000)");
$pdo->exec("INSERT INTO invoice (id_invoice,id_user,username,Status,name_product,Service_location,Service_time,price_product) VALUES
    ('old', '10', 'same', 'removedbyadmin', 'plan', 'east', '30', 300000),
    ('new', '10', 'same', 'active', 'plan', 'east', '30', 200000),
    ('west', '10', 'same', 'active', 'plan', 'west', '30', 200000),
    ('legacy', '20', 'another', 'active', 'plan', 'east', '30', 150000)");
$pdo->exec("INSERT INTO cancel_service (id_user, username, description, status) VALUES
    ('10', 'same', 'old closed request', 'accept'), ('20', 'another', 'old pending request', 'waiting')");
$pdo->exec("INSERT INTO service_other (id_user,username,status,type,value,price) VALUES ('10', 'same', 'done', 'extra_user', '{\"invoice_id\":\"new\"}', 40000),
    ('10', 'same', 'done', 'extra_user', '{\"invoice_id\":\"old\"}', 90000),
    ('10', 'same', 'done', 'extra_user', 'bad legacy value', 20000),
    ('20', 'same', 'done', 'extra_user', '{\"invoice_id\":\"new\"}', 100000)");

$now = time();
$live = ['status' => 'active', 'panel_user_id' => '46', 'data_limit' => 1000, 'used_traffic' => 500, 'expire' => $now + 15 * 86400];
$renewed = ['id_user' => '10', 'username' => 'cycle', 'id_invoice' => 'cycle-id', 'price_product' => 400000, 'Service_time' => 90];
$event = $pdo->prepare('INSERT INTO service_other (id_user,username,status,type,value,price,time,output) VALUES (?,?,?,?,?,?,?,?)');
$event->execute(['10', 'cycle', 'done', 'extra_user', '{"invoice_id":"cycle-id"}', 30000, (string) ($now - 86400), '{}']);
$event->execute(['10', 'cycle', 'paid', 'extend_user', '{"invoice_id":"cycle-id","Service_time":30}', 100000, (string) ($now - 60), '{"status":true,"plan":{"policy":"reset_all"}}']);
$event->execute(['10', 'cycle', 'done', 'extra_user', '{"invoice_id":"cycle-id"}', 20000, (string) ($now - 30), '{}']);
$state = ['status' => 'active', 'data_limit' => 1000, 'used_traffic' => 0, 'expire' => $now + 15 * 86400];
check(SubscriptionRefunds::automaticAmount($pdo, $renewed, $state, $now) === 60000, 'Refund uses the verified renewal and extras in its own cycle');
$event->execute(['10', 'cycle', 'paid', 'extend_user', '{"invoice_id":"cycle-id","Service_time":30}', 100000, (string) ($now - 10), '{"status":true,"plan":{"policy":"carry_all"}}']);
check(SubscriptionRefunds::automaticAmount($pdo, $renewed, $state, $now) === null, 'An additive renewal requires review instead of dropping paid carried quota');
$event->execute(['10', 'cycle', 'paid', 'extend_user', '{"invoice_id":"cycle-id","Service_time":30}', 100000, (string) ($now - 5), '{"status":true,"queued":true}']);
check(SubscriptionRefunds::automaticAmount($pdo, $renewed, $state, $now) === null, 'An unresolved queued renewal requires manual refund calculation');

$provider = new class($live) {
    public bool $failed = false;
    public int $removals = 0;
    public array $accounts;
    public function __construct(array $live)
    {
        $this->accounts = ['east/same' => $live, 'west/same' => array_replace($live, ['panel_user_id' => '91']), 'east/another' => $live];
    }
    public function DataUser(string $panel, string $name): array
    {
        return $this->accounts["$panel/$name"] ?? ['status' => 'Unsuccessful', 'http_code' => 404];
    }
    public function RemoveUser(string $panel, string $name): array
    {
        $this->removals++;
        if ($this->failed) {
            return ['status' => 'Unsuccessful'];
        }
        unset($this->accounts["$panel/$name"]);
        return ['status' => 'successful'];
    }
};
$GLOBALS['notifications'] = [];
$GLOBALS['delivery'] = false;
$new = SubscriptionRefunds::invoice($pdo, 'new', '10');
check(SubscriptionRefunds::invoice($pdo, 'new', '20') === null, 'Another owner cannot request a refund');
$first = SubscriptionRefunds::submit($pdo, $provider, $new, '10', '  <دلیل>  ');
check($first['status'] === 'delivery_failed', 'Failed Telegram delivery keeps a retryable request');
$GLOBALS['delivery'] = true;
$request = SubscriptionRefunds::submit($pdo, $provider, $new, '10', 'replacement reason');
check($request['id'] === $first['id'] && $request['status'] === 'submitted', 'Retry notifies on the same request');
$id = $request['id'];
$sent = end($GLOBALS['notifications'])[1];
check($sent['chat_id'] === '99' && str_contains($sent['text'], '&lt;دلیل&gt;') && str_contains($sent['reply_markup'], "subrf:auto:$id"),
    'Submission keeps the original escaped reason and sends a valid callback to an approving administrator');
check(SubscriptionRefunds::submit($pdo, $provider, $new, '10', '')['status'] === 'duplicate', 'One pending request per invoice across both channels');

$west = SubscriptionRefunds::invoice($pdo, 'west', '10');
$separate = SubscriptionRefunds::submit($pdo, $provider, $west, '10', '');
check($separate['status'] === 'submitted' && $separate['id'] !== $id, 'Same username in two panels can have independent requests');
check(SubscriptionRefunds::reject($pdo, $separate['id'], 'web:99', 'original review'), 'Rejection applies only to the targeted request');
$decision = SubscriptionRefunds::request($pdo, $separate['id']);
check($decision['decided_by'] === 'web:99' && $decision['decision_reason'] === 'original review' && (int) $decision['resolved_at'] >= $now
    && (int) $decision['requested_at'] >= $now, 'The decision actor, reason, time and original request time persist together');
$westAgain = SubscriptionRefunds::submit($pdo, $provider, $west, '10', 'second try');
check($westAgain['status'] === 'submitted' && $westAgain['id'] !== $separate['id'], 'A rejected request can be replaced for the same eligible order');
check(SubscriptionRefunds::approve($pdo, $provider, $separate['id'], 100)['status'] === 'closed', 'An old rejected button has no effect');
check(SubscriptionRefunds::automaticAmount($pdo, $new, $live, $now) === 60000, 'Auto refund uses only linked purchase and extra amounts');
check(SubscriptionRefunds::legacyRequest($pdo, 'old') === null, 'A closed order cannot take a legacy request');
check(SubscriptionRefunds::legacyRequest($pdo, 'legacy')['id_invoice'] === 'legacy', 'A unique legacy pending request can be linked by its old order button');

$automatic = SubscriptionRefunds::approve($pdo, $provider, $id, 70000, true);
check($automatic['status'] === 'quote_changed' && $provider->removals === 0
    && SubscriptionRefunds::request($pdo, $id)['status'] === 'waiting', 'A changed automatic quote needs new approval before any side effects');
$provider->accounts['east/same']['panel_user_id'] = '47';
check(SubscriptionRefunds::approve($pdo, $provider, $id, 60000)['status'] === 'review_required', 'Cannot remove a reused username with a different Rebecca ID');
check($provider->removals === 0, 'Mismatched identity never reaches the provider');
$provider->accounts['east/same']['panel_user_id'] = '46';
$provider->failed = true;
check(SubscriptionRefunds::approve($pdo, $provider, $id, 60000)['status'] === 'processing', 'Remote failure preserves the approved amount for retry');
check((int) $pdo->query("SELECT Balance FROM user WHERE id = '10'")->fetchColumn() === 1000, 'Remote failure does not credit the wallet');
unset($provider->accounts['east/same']);
$provider->failed = false;
check(SubscriptionRefunds::approve($pdo, $provider, $id, 10)['amount'] === 60000, 'A known absent account can reconcile at the originally approved amount');
check(SubscriptionRefunds::approve($pdo, $provider, $id, 60000)['status'] === 'closed', 'Repeated approval cannot credit twice');
check((int) $pdo->query("SELECT Balance FROM user WHERE id = '10'")->fetchColumn() === 61000, 'Wallet credited exactly once');
check((int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE ref_id = 'new'")->fetchColumn() === 1, 'Exactly one ledger credit for the order');
check(SubscriptionRefunds::invoice($pdo, 'new', '10')['Status'] === 'removedbyadmin', 'Order remains as a refund record');
check(SubscriptionRefunds::invoice($pdo, 'west', '10')['Status'] === 'active', 'Same username in another panel is untouched');
$pdo->exec("ALTER TABLE invoice ADD source_panel_code VARCHAR(40), ADD user_info TEXT");
$pdo->exec("INSERT INTO invoice (id_invoice,id_user,username,Status,name_product,Service_location,Service_time,price_product,source_panel_code,user_info) VALUES ('stock', '20', 'stock-account', 'active', 'plan', 'east', '30', 25000, 'east-code', 'fixture')");
$pdo->exec("INSERT INTO nm_config_stock VALUES ('stock')");
$stock = SubscriptionRefunds::invoice($pdo, 'stock', '20');
$stockRequest = SubscriptionRefunds::submit($pdo, $provider, $stock, '20', '');
$callCount = $provider->removals;
check($stockRequest['status'] === 'submitted', 'A subscription with locally delivered configuration uses the same review workflow');
check(SubscriptionRefunds::approve($pdo, $provider, $stockRequest['id'], 25000)['status'] === 'refunded'
    && $provider->removals === $callCount, 'Local stock is refunded without removing a provider user');
check(!(int) $pdo->query("SELECT COUNT(*) FROM nm_config_stock WHERE assigned_invoice = 'stock'")->fetchColumn(), 'Only the assigned stock item is removed');
$pdo->exec("INSERT INTO invoice (id_invoice,id_user,username,Status,name_product,Service_location,Service_time,price_product,source_panel_code,user_info) VALUES
    ('national-stock', '20', 'national-account', 'nm_refund_pending', 'plan', 'east', '30', 12000, 'east-code', 'fixture'),
    ('national-reject', '20', 'national-reject-account', 'nm_refund_pending', 'plan', 'east', '30', 20000, 'east-code', 'fixture')");
$pdo->exec("INSERT INTO nm_config_stock (assigned_invoice) VALUES ('national-stock')");
$national = SubscriptionRefunds::registerNational($pdo, 'national-stock');
check($national !== null && SubscriptionRefunds::registerNational($pdo, 'national-stock') === $national, 'Legacy national reviews share the same request ID');
check(SubscriptionRefunds::approve($pdo, $provider, $national, 11999, true, 'web:99')['status'] === 'quote_changed', 'National purchase amount is rechecked');
check(SubscriptionRefunds::approve($pdo, $provider, $national, 12000, true, 'web:99')['status'] === 'refunded'
    && SubscriptionRefunds::approve($pdo, $provider, $national, 12000, true, 'telegram:99')['status'] === 'closed', 'National refund and replay use the shared ledger guard');
check((int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE ref_id = 'national-stock'")->fetchColumn() === 1
    && SubscriptionRefunds::request($pdo, $national)['decided_by'] === 'web:99', 'Shared national refund persists its decision and one credit');
$nationalRejection = SubscriptionRefunds::registerNational($pdo, 'national-reject');
check(SubscriptionRefunds::reject($pdo, $nationalRejection, 'telegram:99', 'documented')
    && SubscriptionRefunds::invoice($pdo, 'national-reject')['Status'] === 'active'
    && SubscriptionRefunds::registerNational($pdo, 'national-reject') === null, 'National rejection restores active status and cannot be reprocessed');
echo "Subscription refund submission, approval and retry checks passed.\n";
