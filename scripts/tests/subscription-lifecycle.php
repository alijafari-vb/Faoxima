<?php

declare(strict_types=1);

use Faoxima\Orders\Pricing\ExchangePricing;
use Faoxima\Orders\Pricing\PlanPrices;
use Faoxima\Services\Fulfillment\Purchase;
use Faoxima\Services\Fulfillment\WalletExtensions;
use Faoxima\Wallet\Balance\Balances;
use Faoxima\Services\Renewal\AdministrativePlans;
use Faoxima\Services\Renewal\AdministrativeSettlement;
use Faoxima\Services\Renewal\AdminRenewalFlow;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Renewal\WalletRenewal;
use Faoxima\Services\Subscriptions\InvoiceDeletion;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
$dsn = getenv('FAOXIMA_TEST_DSN');
if (!$dsn) {
    throw new RuntimeException('Set FAOXIMA_TEST_DSN to a disposable MySQL/MariaDB database.');
}
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

function check(bool $outcome, string $label): void
{
    if (!$outcome) {
        throw new RuntimeException($label);
    }
}

$pdo->exec("CREATE TEMPORARY TABLE invoice (id_invoice VARCHAR(40) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100),
    Status VARCHAR(40), uuid TEXT, user_info TEXT)");
$pdo->exec('CREATE TEMPORARY TABLE Payment_report (id_user VARCHAR(40), id_invoice VARCHAR(100))');
$pdo->exec("CREATE TEMPORARY TABLE service_other (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100),
    value VARCHAR(1000), type VARCHAR(30), time VARCHAR(30), price DECIMAL(12,2), output TEXT, status VARCHAR(30),
    CONSTRAINT history_write_blocked CHECK (type <> 'extend_user'))");
$pdo->exec('CREATE TEMPORARY TABLE renewal_operation (ref VARCHAR(40), id_invoice VARCHAR(40), username VARCHAR(100), source VARCHAR(20), state VARCHAR(20))');
$pdo->exec("INSERT INTO invoice VALUES
    ('active', '10', 'one', 'active', NULL, NULL),
    ('draft', '10', 'two', 'Unpaid', NULL, NULL),
    ('pay', '10', 'three', 'unpaid', NULL, NULL),
    ('remote', '10', 'four', 'unpaid', 'remote-uuid', NULL),
    ('wallet', '10', 'five', 'end_of_time', NULL, NULL)");
$pdo->exec("INSERT INTO Payment_report VALUES ('10', 'getconfigafterpay|three')");
check(InvoiceDeletion::selected($pdo, ['active', 'draft', 'pay', 'remote']) === 1, 'Only the unprovisioned, unlinked draft may be deleted');
check($pdo->query('SELECT id_invoice FROM invoice ORDER BY id_invoice')->fetchAll(PDO::FETCH_COLUMN) === ['active', 'pay', 'remote', 'wallet'], 'Active and protected orders remain');

$reference = str_repeat('a', 32);
$order = ['operation_id' => $reference, 'invoice_id' => 'wallet', 'wallet_state' => 'charged'];
$stmt = $pdo->prepare("INSERT INTO service_other VALUES (1, '10', 'five', ?, 'wallet_renewal', '2026/01/01', 12345, ?, 'pending')");
$stmt->execute([json_encode($order), json_encode(['history' => ['code_product' => 'plan-a', 'Service_time' => 30]])]);
$funding = ['id' => 1, 'order' => $order, 'price' => 12345.0];
check(WalletRenewal::claim($pdo, $funding), 'Reserve may be claimed once');
check(!WalletRenewal::claim($pdo, $funding), 'A repeated claim is rejected');
try {
    WalletRenewal::result($pdo, $funding, 'applied', true, ['status' => true, 'operation_id' => $reference]);
    throw new RuntimeException('The injected history constraint did not fail');
} catch (PDOException $expected) {
    check(str_contains($expected->getMessage(), 'history_write_blocked'), 'History failure was injected intentionally');
}
$pending = $pdo->query('SELECT * FROM service_other WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
check($pending['status'] === 'pending', 'Invoice history failure rolls back completion');
check($pdo->query("SELECT Status FROM invoice WHERE id_invoice = 'wallet'")->fetchColumn() === 'end_of_time', 'Invoice activation did not escape the transaction');
$stmt = $pdo->prepare("INSERT INTO renewal_operation VALUES (?, 'wallet', 'five', 'miniapp', 'verified')");
$stmt->execute([$reference]);
$pdo->exec('ALTER TABLE service_other DROP CONSTRAINT history_write_blocked');
check(WalletRenewal::recover($pdo, $pending), 'Cron recovery finalizes a verified renewal');
check(!WalletRenewal::recover($pdo, $pending), 'Repeating recovery does not repeat completion');
$history = $pdo->query("SELECT value, price FROM service_other WHERE type = 'extend_user'")->fetchAll(PDO::FETCH_ASSOC);
check(count($history) === 1, 'Exactly one paid history row exists');
$value = json_decode($history[0]['value'], true);
check($value['invoice_id'] === 'wallet' && $value['id_order'] === $reference && (float) $history[0]['price'] === 12345.0,
    'History is tied to the original subscription, operation and actual wallet charge');
check($pdo->query("SELECT Status FROM invoice WHERE id_invoice = 'wallet'")->fetchColumn() === 'active', 'Verified operation activates the subscription');

$pdo->exec("ALTER TABLE invoice ADD Service_location VARCHAR(50), ADD name_product VARCHAR(100), ADD price_product DECIMAL(12,2)");
$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, Balance INT NOT NULL, agent VARCHAR(5), maxbuyagent VARCHAR(100))");
$pdo->exec("CREATE TEMPORARY TABLE wallet_ledger (
    id_user VARCHAR(40), direction VARCHAR(10), amount INT, balance_after INT, category VARCHAR(40),
    description TEXT, id_order VARCHAR(40), ref_table VARCHAR(40), ref_id VARCHAR(40)
)");
$account = $pdo->prepare('INSERT INTO user (id, Balance, agent, maxbuyagent) VALUES (?, ?, ?, ?)');
$purchase = $pdo->prepare("INSERT INTO invoice (id_invoice, id_user, username, Status, Service_location, name_product, price_product)
    VALUES (?, ?, ?, 'unpaid', 'test-panel', 'test-plan', 1000)");
$scenarios = [
    // role, stored cap, starting balance, expected balance
    'unlimited' => ['n2', '0', 0, -1000],
    'already-in-debt' => ['n2', '0', -500, -1500],
    'exact-cap' => ['n2', '1000', 0, -1000],
    'over-cap' => ['n2', '999', 0, 0],
    'ordinary' => ['f', '0', 0, 0],
    'level-one' => ['n', '0', 0, 0],
    'missing-cap' => ['n2', null, 0, 0],
    'invalid-cap' => ['n2', 'invalid', 0, 0],
    'funded' => ['f', '0', 1500, 500],
];
foreach ($scenarios as $id => [$role, $limit, $before, $after]) {
    $account->execute([$id, $before, $role, $limit]);
    $purchase->execute([$id, $id, $id]);
    $user = ['id' => $id, 'agent' => $role, 'maxbuyagent' => $limit];
    if (in_array($id, ['over-cap', 'ordinary'], true)) {
        $user = ['id' => $id, 'agent' => 'n2', 'maxbuyagent' => '2000'];
    }
    $charge = Purchase::fundWalletInvoice($pdo, $user, $id, 'test-panel', $id, 1000, '', 'fixture', 'telegram:' . $id);
    $expected = $after !== $before;
    check($charge['ok'] === $expected, "Purchase credit eligibility for $id");
    $balance = $pdo->prepare('SELECT Balance FROM user WHERE id = ?');
    $balance->execute([$id]);
    check((int) $balance->fetchColumn() === $after, "Wallet balance for $id");
    if ($expected) {
        $retry = Purchase::fundWalletInvoice($pdo, $user, $id, 'test-panel', $id, 1000, '', 'fixture', 'telegram:' . $id);
        check($retry['reason'] === 'invoice_already_claimed', "Retry is blocked for $id");
    }
    $debits = $pdo->prepare("SELECT COUNT(*) FROM wallet_ledger WHERE id_user = ? AND direction = 'debit'");
    $debits->execute([$id]);
    check((int) $debits->fetchColumn() === (int) $expected, "Ledger debit is written once for $id");
}
foreach ([
    ['volume-unlimited', 'n2', '0', -500, -1500],
    ['volume-at-cap', 'n2', '1500', -500, -1500],
    ['volume-over-cap', 'n2', '1499', -500, -500],
    ['volume-level-one', 'n', '0', 0, 0],
    ['volume-missing-cap', 'n2', null, 0, 0],
] as [$id, $role, $cap, $before, $after]) {
    $account->execute([$id, $before, $role, $cap]);
    $profile = ['id' => $id, 'agent' => $role, 'maxbuyagent' => $cap];
    $allowed = $after !== $before;
    check(Balances::allowsResellerCredit($profile, $before, 1000) === $allowed, "Mini App wallet routing for $id");
    $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Status) VALUES (?,?,?,'active')")->execute([$id,$id,$id]);
    $order = ['operation_id' => $id, 'invoice_id' => $id, 'discount_code' => ''];
    $result = WalletExtensions::reserve($pdo, $profile, $id, $order, 'extra_user', 1000, $role, 'fixture');
    check($result['ok'] === $allowed, "Extra traffic credit eligibility for $id");
    check((int) Balances::read($pdo, $id) === $after, "Extra traffic wallet balance for $id");
    if ($allowed) {
        $retry = WalletExtensions::reserve($pdo, $profile, $id, $order, 'extra_user', 1000, $role, 'fixture');
        check($retry['reason'] === 'operation_already_recorded', "Extra traffic can only charge once for $id");
        check((int) Balances::read($pdo, $id) === $after, "Extra traffic retry preserves balance for $id");
    } else {
        check($result['reason'] === 'insufficient_balance', "Actual rejection reason is insufficient balance for $id");
    }
    $debits = $pdo->prepare("SELECT COUNT(*) FROM wallet_ledger WHERE id_user = ? AND direction = 'debit'");
    $debits->execute([$id]);
    check((int) $debits->fetchColumn() === (int) $allowed, "Extra traffic has exactly one ledger debit when successful for $id");
}

$pdo->exec("CREATE TEMPORARY TABLE product (id INT PRIMARY KEY, price_product VARCHAR(40))");
$pdo->exec("INSERT INTO product VALUES (1, '180000')");
PlanPrices::ensureColumn($pdo);
PlanPrices::ensureColumn($pdo);
$prices = PlanPrices::fromForm(['role_price' => ['n' => '150000', 'n2' => '130000']]);
$pdo->prepare("UPDATE product SET role_prices = ? WHERE id = 1")->execute([$prices]);
$product = $pdo->query("SELECT * FROM product WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
foreach (['f' => 180000, 'n' => 150000, 'n2' => 130000] as $role => $price) {
    check((int) ExchangePricing::fxApplyToProduct($product, [], $role)['price_product'] === $price, "A shared plan quote uses the price for $role");
}
check((int) PlanPrices::forRole(['price_product' => '180000'], 'n2') === 180000, 'Legacy plan price stays valid for every allowed role');
check((int) PlanPrices::forRole(['price_product' => '180000', 'role_prices' => PlanPrices::fromForm(['role_price' => ['n2' => '0']])], 'n2') === 0, 'An explicit zero overrides the base price');
check(PlanPrices::fromForm(['role_price' => ['n' => '', 'n2' => '']]) === null, 'Blank price overrides inherit the base amount');
try {
    PlanPrices::fromForm(['role_price' => ['n' => '-30']]);
    throw new RuntimeException('Negative reseller price was accepted');
} catch (InvalidArgumentException $expected) {
}
$pdo->exec("ALTER TABLE invoice ADD Volume VARCHAR(30), ADD Service_time VARCHAR(30), ADD time_sell BIGINT");
$pdo->exec("UPDATE invoice SET Status = 'limited', Service_location = 'east', Volume = '10', Service_time = '30',
    price_product = 150000 WHERE id_invoice = 'wallet'");
$adminInvoice = $pdo->query("SELECT * FROM invoice WHERE id_invoice = 'wallet'")->fetch(PDO::FETCH_ASSOC);
$panel = ['name_panel' => 'east', 'type' => 'rebecca'];
$expires = time() + 86400 * 3;
$gib = 1024 ** 3;
$snapshot = ['ok' => true, 'exists' => true, 'status' => 'limited', 'expire' => $expires, 'data_limit' => 10 * $gib, 'used_traffic' => 10 * $gib];
$adminVolume = array_replace(AdminRenewalFlow::rxArNew('900', $adminInvoice, $panel),
    ['quick' => 'vol', 'mode' => 'custom', 'm' => 'carry_all', 'vt' => 'finite', 'vg' => 4, 'dt' => 'unchanged', 'nf' => 0]);
$plan = AdministrativePlans::arBuild($pdo, null, $panel, $adminVolume, $snapshot);
check($plan['ok'] && $plan['plan']['data_limit'] === 14 * $gib && $plan['plan']['expire'] === $expires
    && $plan['plan']['target_used_traffic'] === 10 * $gib, 'Admin traffic extension restores a depleted subscription and preserves expiration and usage');
$adminDays = array_replace($adminVolume, ['quick' => 'days', 'vt' => 'unchanged', 'dt' => 'finite', 'dg' => 5]);
$dayPlan = AdministrativePlans::arBuild($pdo, null, $panel, $adminDays,
    array_replace($snapshot, ['status' => 'active', 'used_traffic' => 2 * $gib]));
check($dayPlan['ok'] && $dayPlan['plan']['expire'] === $expires + 5 * 86400
    && $dayPlan['plan']['data_limit'] === 10 * $gib && $dayPlan['plan']['target_used_traffic'] === 2 * $gib,
    'Admin day extension preserves traffic and adds exactly the requested days');
check(AdministrativePlans::arBuild($pdo, null, $panel, $adminDays, array_replace($snapshot, ['expire' => 0]))['reason'] === 'unlimited_time',
    'Admin is told when the time is already unlimited');

$pdo->exec('DROP TEMPORARY TABLE renewal_operation');
check(ReservationStore::ensureSchema($pdo), 'Admin renewal operation schema is available');
$context = AdministrativeSettlement::arFinalizeContext($adminVolume, $plan, $adminInvoice, $panel);
$opId = 'admin-fixture-' . bin2hex(random_bytes(8));
$operation = $pdo->prepare("INSERT INTO renewal_operation (op_id, source, service_key, username, name_panel, id_invoice,
    state, stage, finalize_state, finalize_context, result_state, created_at, updated_at)
    VALUES (?, 'admin', ?, 'five', 'east', 'wallet', 'verified', 'done', 'pending', ?, ?, ?, ?)");
$operation->execute([$opId, $opId, json_encode($context), '{"status":"active"}', time(), time()]);
check(AdministrativeSettlement::arFinalizeOperation($pdo, $opId)['status'] === 'done', 'Verified admin extension settles');
check(AdministrativeSettlement::arFinalizeOperation($pdo, $opId)['status'] === 'done', 'Repeating admin finalization is safe');
$invoice = $pdo->query("SELECT Status, Volume, Service_time, price_product FROM invoice WHERE id_invoice = 'wallet'")->fetch(PDO::FETCH_ASSOC);
check($invoice['Status'] === 'active' && (float) $invoice['price_product'] === 150000.0
    && $invoice['Volume'] === '10' && $invoice['Service_time'] === '30', 'Admin extension restores local status and preserves original purchase terms');
$history = $pdo->query("SELECT output FROM service_other WHERE type = 'extend_user_by_admin'")->fetchAll(PDO::FETCH_COLUMN);
check(count($history) === 1 && json_decode($history[0], true)['invoice_id'] === 'wallet', 'Admin extension writes one history record linked to the original purchase');
$pdo->prepare('DELETE FROM renewal_operation WHERE op_id = ?')->execute([$opId]);
echo "Subscription lifecycle checks passed.\n";
