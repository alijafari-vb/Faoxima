<?php

declare(strict_types=1);

use Faoxima\Admin\Activity\ActivityActor;
use Faoxima\Admin\Activity\ActivityContext;
use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Activity\ActivitySchema;
use Faoxima\Services\Fulfillment\Purchase;
use Faoxima\Services\Renewal\ReservationStore;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/jdf.php';

$dsn = getenv('FAOXIMA_ACTIVITY_TEST_DSN') ?: throw new RuntimeException('Set a fresh, empty activity test database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
if ($pdo->query('SHOW TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('Refusing to run against a database that already contains tables.');
}

$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+03:30'");
$pdo->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, register VARCHAR(30), Balance BIGINT, User_Status VARCHAR(32), agent VARCHAR(12), number VARCHAR(30), step VARCHAR(32))");
$pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(60) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(70), Service_location VARCHAR(70),
    Status VARCHAR(30), name_product VARCHAR(80), price_product VARCHAR(30), time_sell VARCHAR(30),
    Volume VARCHAR(20), Volume_unit VARCHAR(5), Service_time VARCHAR(20), note VARCHAR(500), ip_limit INT, user_info TEXT, subscription_token VARCHAR(60))");
$pdo->exec("CREATE TABLE wallet_ledger (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), direction VARCHAR(10), amount BIGINT,
    balance_after BIGINT, category VARCHAR(50), id_order VARCHAR(60), ref_table VARCHAR(40), ref_id VARCHAR(40), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE Payment_report (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), id_invoice VARCHAR(60), time VARCHAR(25),
    at_updated VARCHAR(25), price VARCHAR(20), Payment_Method VARCHAR(20), payment_Status VARCHAR(30), card_photo_file_id TEXT)");
$pdo->exec("CREATE TABLE checkout_order (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), target VARCHAR(60), meta TEXT,
    operation VARCHAR(40), status VARCHAR(20), final_price BIGINT, updated_at INT, payment_method VARCHAR(60),
    wallet_amount BIGINT, external_amount BIGINT, fulfillment_state VARCHAR(20))");
$pdo->exec("CREATE TABLE service_other (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(70), value TEXT, output TEXT,
    type VARCHAR(80), time VARCHAR(30), price VARCHAR(20), status VARCHAR(30))");
$pdo->exec("CREATE TABLE cancel_service (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), id_invoice VARCHAR(60), username VARCHAR(70), status VARCHAR(40),
    resolved_at VARCHAR(30), refund_amount BIGINT, description TEXT)");
$pdo->exec("CREATE TABLE support_message (id INT AUTO_INCREMENT PRIMARY KEY, iduser VARCHAR(40), idsupport VARCHAR(40), Tracking VARCHAR(30),
    status VARCHAR(20), time VARCHAR(30), text TEXT, result VARCHAR(20))");
$pdo->exec("CREATE TABLE Requestagent (id VARCHAR(40) PRIMARY KEY, status VARCHAR(20), type VARCHAR(20), time VARCHAR(30))");
$pdo->exec("CREATE TABLE DiscountSell (id INT AUTO_INCREMENT PRIMARY KEY, codeDiscount VARCHAR(30), target_user VARCHAR(40),
    status VARCHAR(20), price VARCHAR(20), limitDiscount INT, section VARCHAR(30), value_type VARCHAR(20))");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40) PRIMARY KEY, rule VARCHAR(20), password_hash VARCHAR(100))");
$pdo->exec(ReservationStore::queuedTableDdl());
ReservationStore::ensureSchema($pdo);

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$history = static fn (string $user, string $order = '', array $filters = []): array => ActivityHistory::page($pdo, $user, $order, $filters);

$pdo->exec("INSERT INTO user VALUES ('42', '1796000000', 1000, 'Active', 'f', 'none', 'home'), ('99', 'none', 0, 'Active', 'f', 'none', 'home')");
$pdo->exec("INSERT INTO invoice VALUES ('AbC', '42', 'vpn-user', 'main', 'active', 'Thirty', '400', '1796000000', '20', 'GB', '30', NULL, 0, NULL, NULL)");
$pdo->exec(<<<'SQL'
INSERT INTO service_other (id_user, username, value, output, type, time, price, status) VALUES
    ('42','vpn-user','{"invoice_id":"AbC"}','bad-json','extra_user','2026/11/25 12:14:15','50','done'),
    ('42','vpn-user','{}','{}','extra_time_user','unknown','50','done')
SQL);
check(array_sum(ActivitySchema::install($pdo)) === 5 && array_sum(ActivitySchema::install($pdo)) === 0, 'Backfill should be complete and idempotent.');
check($history('42', 'AbC')['total'] === 2 && $history('42', 'abc')['total'] === 0, 'Subscription history is case-sensitive and requires an explicit reference.');
check($history('42')['total'] === 4 && $history('99')['total'] === 1, 'User histories must be isolated before any transfer.');
$legacy = $history('42', 'AbC', ['activity_kind' => 'volume'])['items'][0]['subscription'];
check($legacy['username'] === 'vpn-user' && $legacy['panel_user_id'] === null, 'Old events retain recorded names without inventing a historical panel ID.');

ActivityActor::identify($pdo, 'web', 'admin', '11');
$pdo->beginTransaction();
$pdo->exec("UPDATE user SET Balance = 1400, User_Status = 'block', step = 'ignored' WHERE id = '42'");
$pdo->exec("INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category) VALUES ('42','credit',400,1400,'admin_credit')");
$pdo->commit();
$admin = $history('42', '', ['activity_actor' => 'admin', 'activity_channel' => 'web']);
check($admin['total'] === 3 && array_unique(array_column($admin['items'], 'actor_id')) === ['11'], 'Admin context and profile change persist with the wallet ledger.');
$balance = $history('42', '', ['activity_kind' => 'wallet_balance', 'activity_by' => '۱۱'])['items'][0];
check(json_decode($balance['details'], true)['before']['Balance'] === 1000 && (int) $balance['amount'] === 400, 'Balance history stores both sides of the change.');
$pdo->beginTransaction();
$pdo->exec("UPDATE user SET Balance = 0 WHERE id = '42'");
$pdo->rollBack();
check($admin['total'] === $history('42', '', ['activity_actor' => 'admin'])['total'], 'Rolled-back wallet writes do not appear in the audit.');

ActivityActor::identify($pdo, 'miniapp', 'user', '42');
$pdo->exec("INSERT INTO Payment_report (id_user,id_invoice,price,Payment_Method,payment_Status,card_photo_file_id)
    VALUES ('42','AbC','500','test_method','unpaid','PRIVATE-RECEIPT')");
$pdo->exec("UPDATE Payment_report SET payment_Status = 'paid' WHERE id = 1");
$pdo->exec("UPDATE invoice SET user_info = '{\"panel_user_id\":123,\"subscription_url\":\"PRIVATE-LINK\"}' WHERE id_invoice = 'AbC'");
ActivityHistory::recordRotation($pdo, ['id_user' => '42', 'id_invoice' => 'AbC']);
$pdo->exec("INSERT INTO cancel_service (id_user,id_invoice,username,status,description) VALUES ('42','AbC','vpn-user','pending','PRIVATE-REASON')");
$pdo->exec("INSERT INTO invoice VALUES ('Trial', '42', 'trial', 'main', 'send_on_hold', 'سرویس تست', '0', UNIX_TIMESTAMP(), '100', 'MB', '1', NULL, 0, NULL, NULL)");
ActivityActor::observeSubscription($pdo, static fn () => $pdo->exec("UPDATE invoice SET Status = 'active' WHERE id_invoice = 'Trial'"));
$observed = $history('42', 'Trial', ['activity_kind' => 'subscription_sync', 'activity_actor' => 'system'])['items'][0];
check($observed['actor_id'] === null, 'A user viewing their subscription is not blamed for a state already observed from the provider.');
$pdo->exec("INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category) VALUES ('42','credit',90,1490,'topup_crypto')");
$pdo->exec("INSERT INTO Requestagent VALUES ('42', 'waiting', 'n2', UNIX_TIMESTAMP())");
check($history('42', 'Trial', ['activity_kind' => 'trial', 'activity_channel' => 'miniapp'])['total'] === 1
    && $history('42', '', ['activity_kind' => 'wallet_topup'])['total'] === 1, 'The initial trial and crypto top-up are auditable.');
ActivityActor::identify($pdo, 'telegram', 'admin', '11');
$pdo->exec("UPDATE cancel_service SET status = 'accept', refund_amount = 80 WHERE id = 1");
$pdo->exec(<<<'SQL'
INSERT INTO renewal_operation (op_id, source, service_key, username, name_panel, id_invoice, state, stage, before_state, result_state, finalize_context, created_at, updated_at)
VALUES ('op-1','admin','key-1','vpn-user','main','AbC','verified','finish','{"data_limit":400}','{"data_limit":800}',
    '{"uid":"42","adm":"11","quick":"vol"}',UNIX_TIMESTAMP(),UNIX_TIMESTAMP())
SQL);
$volume = $history('42', 'AbC', ['activity_kind' => 'admin_volume', 'activity_actor' => 'admin'])['items'][0];
check(json_decode($volume['details'], true)['after_bytes'] === 800 && $volume['actor_id'] === '11', 'Administrator volume changes retain their target and actor.');
$pdo->exec("INSERT INTO DiscountSell (codeDiscount,target_user,status,price,limitDiscount) VALUES ('PRIVATE-DISCOUNT','42','active','50',3)");
$pdo->exec("UPDATE DiscountSell SET price = '60' WHERE id = 1");
$pdo->exec("DELETE FROM DiscountSell WHERE id = 1");
$codes = $history('42', '', ['activity_kind' => 'discount_manage']);
check($codes['total'] === 3 && !str_contains(json_encode($codes), 'PRIVATE-DISCOUNT'), 'Code management is tracked without recording usable codes.');
$pdo->exec("INSERT INTO checkout_order (id_user,target,meta,operation,status,final_price) VALUES ('42','AbC','{}','extend','completed',30)");
$pdo->exec("INSERT INTO checkout_order (id_user,target,meta,operation,status,final_price) VALUES ('42','vpn-user','{\"invoice_id\":\"AbC\"}','extend','completed',32)");
$pdo->exec("INSERT INTO wallet_ledger (id_user,direction,amount,category,id_order) VALUES ('42','credit',19,'topup_crypto','AbC')");
$pdo->exec("INSERT INTO wallet_ledger (id_user,direction,amount,category,ref_table,ref_id) VALUES ('42','debit',20,'service_action','invoice','AbC')");
$pdo->exec("UPDATE fx_activity SET subject_checked = 0, subject_invoice = NULL, subject_context = NULL WHERE source_table = 'checkout_order'");
ActivitySchema::install($pdo);
check($history('42', 'AbC', ['activity_kind' => 'checkout'])['total'] === 1 && $history('42', '', ['activity_kind' => 'checkout'])['total'] === 2,
    'The migration resolves checkout by explicit metadata and retains unlinked events in the user history.');
check($history('42', 'AbC', ['activity_kind' => 'wallet_topup'])['total'] === 0
    && $history('42', '', ['activity_order' => 'AbC', 'activity_kind' => 'wallet_entry'])['total'] === 1,
    'A payment number collision cannot attach a wallet top-up to an unrelated subscription.');
$pdo->exec("UPDATE invoice SET username = 'new-name', user_info = '{\"panel_user_id\":456}' WHERE id_invoice = 'AbC'");
$rotation = $history('42', 'AbC', ['activity_kind' => 'rotate_link'])['items'][0]['subscription'];
check($rotation['username'] === 'vpn-user' && $rotation['panel_user_id'] === '123'
    && $rotation['current_username'] === 'new-name' && $rotation['current_panel_user_id'] === '456',
    'Historical identity and current invoice data remain distinct across rename and panel ID changes.');
$pdo->exec("UPDATE invoice SET id_user = '99' WHERE id_invoice = 'AbC'");
$both = ['activity_kind' => 'transfer'];
check($history('42', '', $both)['total'] === 1 && $history('99', '', $both)['total'] === 1, 'A transfer is visible to both the former and new owner.');
check($history('42', 'AbC', ['activity_kind' => 'refund', 'activity_state' => 'success'])['total'] === 1, 'Refund submission and approval retain separate states.');
$pdo->exec("DELETE FROM invoice WHERE id_invoice = 'AbC'");
check(ActivityHistory::archive($pdo, 'AbC')['user_id'] === '99', 'Hard-deleted subscriptions retain their activity.');
$rows = $history('99', 'AbC', ['activity_sort' => 'amount_high'])['items'];
check((int) $rows[0]['amount'] === 500 && !str_contains(json_encode($rows), 'PRIVATE-'), 'Money sort is global, and the audit does not expose receipts, URLs or refund reasons.');
check($history('42', '', ['activity_from' => '2026-11-25', 'activity_to' => '2026-11-25'])['total'] === 1,
    'Date ranges use Tehran local time with an inclusive final day.');
$jalali = gregorian_to_jalali(2026, 11, 25, '/');
check($history('42', '', ['activity_from' => $jalali, 'activity_to' => $jalali])['total'] === 1, 'Jalali and Gregorian filters are equivalent.');
$first = $history('42');
$second = $history('42', '', ['activity_page' => 2]);
check(count($first['items']) === 5 && count($second['items']) === 5
    && array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')) === [],
    'The embedded activity pages contain five distinctly ordered events at a time.');
check(count($history('99', 'AbC')['items']) === 5, 'The embedded subscription timeline also stays at five events.');
$filtered = ActivityHistory::directory($pdo, ['activity_user' => '۹۹', 'activity_order' => 'AbC', 'activity_kind' => 'transfer']);
check($filtered['total'] === 1 && $filtered['items'][0]['related_user_id'] === '42', 'The directory can combine user and order filters.');
check(ActivityHistory::directory($pdo, ['activity_q' => 'vpn-user'])['total'] >= 1, 'Search finds a historically captured subscription name.');
$eventId = $filtered['items'][0]['id'];
check(in_array($eventId, array_column(ActivityHistory::directory($pdo, ['activity_q' => (string) $eventId])['items'], 'id'), true),
    'The event identifier in the expanded details is searchable.');
check(ActivityHistory::directory($pdo, ['activity_q' => 'https://example.test/private'])['invalid_search'], 'Private URLs are rejected as search terms.');
$invalid = ActivityHistory::directory($pdo, ['activity_user' => 'user-name', 'activity_from' => '1405/19/01']);
check($invalid['total'] === 0 && array_keys($invalid['invalid_filters']) === ['activity_user', 'activity_from'],
    'Invalid scope and date filters cannot fall back to an unfiltered directory.');
check(ActivityHistory::directory($pdo, ['activity_phase' => 'b', 'activity_source' => 'invoice'])['total'] === 1,
    'Imported baselines can be filtered independently by source and phase.');
check(ActivityHistory::page($pdo, '', '', [])['total'] === 0, 'An empty embedded scope cannot return the global directory.');

foreach ([
    'fx_activity_wallet_ledger_i_v2' => 'fx_activity_wallet_ledger_i',
    ActivityContext::TRIGGER => ActivityContext::LEGACY_TRIGGER,
] as $current => $legacy) {
    $definition = $pdo->query("SHOW CREATE TRIGGER `$current`")->fetch(PDO::FETCH_NUM)[2];
    $legacyDefinition = str_replace($current, $legacy, $definition);
    if ($legacy === 'fx_activity_wallet_ledger_i') {
        $legacyDefinition = preg_replace(
            "/CAST\(CASE WHEN NEW.ref_table = 'service_other' AND NEW.ref_id REGEXP '[^']+' THEN NEW.ref_id END AS UNSIGNED\)/",
            'CAST(NEW.ref_id AS UNSIGNED)',
            $legacyDefinition
        );
        check(str_contains($legacyDefinition, 'CAST(NEW.ref_id AS UNSIGNED)'), 'The fixture restores the unguarded legacy expression.');
    }
    $pdo->exec("DROP TRIGGER `$current`");
    $pdo->exec($legacyDefinition);
}
$recordCount = (int) $pdo->query('SELECT COUNT(*) FROM fx_activity')->fetchColumn();
check(ActivitySchema::install($pdo, false) === [] && ActivitySchema::install($pdo, false) === [],
    'The trigger-only upgrade completes and can be repeated.');
check((int) $pdo->query('SELECT COUNT(*) FROM fx_activity')->fetchColumn() === $recordCount,
    'Replacing the old triggers retains existing activity without duplicate imports.');
$triggerNames = $pdo->query('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')
    ->fetchAll(PDO::FETCH_COLUMN);
check(in_array('fx_activity_wallet_ledger_i_v2', $triggerNames, true) && in_array(ActivityContext::TRIGGER, $triggerNames, true)
    && !in_array('fx_activity_wallet_ledger_i', $triggerNames, true) && !in_array(ActivityContext::LEGACY_TRIGGER, $triggerNames, true),
    'Both old trigger definitions are retired.');

$pdo->exec("ALTER TABLE user ADD maxbuyagent VARCHAR(20) NULL");
$pdo->exec("ALTER TABLE wallet_ledger ADD description VARCHAR(500) NULL");
$pdo->exec("INSERT INTO user (id, Balance, User_Status, agent, maxbuyagent) VALUES ('46', 10000, 'Active', 'n2', '0')");
$pdo->exec("INSERT INTO invoice VALUES ('84d4499b', '46', 'mixed-order', 'main', 'unpaid', 'Thirty', '130000',
    UNIX_TIMESTAMP(), '20', 'GB', '30', NULL, 0, NULL, NULL)");
ActivityActor::identify($pdo, 'telegram', 'user', '46');
$fund = static fn (): array => Purchase::fundWalletInvoice(
    $pdo, ['id' => '46', 'Balance' => 10000, 'agent' => 'n2', 'maxbuyagent' => '0'], '84d4499b', 'main',
    'mixed-order', 130000, '', 'fixture purchase', 'telegram:fixture', ['delivery' => []]
);
check(!empty($fund()['ok']) && $fund()['reason'] === 'invoice_already_claimed',
    'A credit-backed purchase succeeds with the audit triggers and cannot charge twice.');
$debits = $history('46', '84d4499b', ['activity_kind' => 'wallet_entry']);
check($debits['total'] === 1 && (int) $debits['items'][0]['amount'] === -130000
    && (int) json_decode($debits['items'][0]['details'], true)['balance'] === -120000,
    'Mixed-character invoice references and negative reseller balances remain auditable after the upgrade.');

$provider = new class {
    public function createUser(): array
    {
        return ['no_mutation' => true, 'msg' => 'Fixture rejected creation before writing'];
    }
};
$provision = Purchase::provisionFunded($pdo, '46', '84d4499b', $provider, ['name_panel' => 'main', 'type' => 'Manualsale'],
    ['code_product' => 'fixture'], 'mixed-order', []);
check(!$provision['uncertain'], 'A confirmed provider rejection permits a refund.');
$refund = static fn (): string => Purchase::refundWalletInvoice($pdo, '46', '84d4499b', 130000, '', 'fixture refund');
check($refund() === 'refunded' && $refund() === 'already_refunded', 'A rejected purchase restores the balance once.');
$refunds = $history('46', '84d4499b', ['activity_kind' => 'wallet_refund']);
check($refunds['total'] === 1 && (int) $refunds['items'][0]['amount'] === 130000
    && (int) $pdo->query("SELECT Balance FROM user WHERE id = '46'")->fetchColumn() === 10000,
    'The refunded purchase restores the recorded starting balance and keeps one refund event.');

$pdo->exec("INSERT INTO service_other (id_user, username, value, type, time, price, status)
    VALUES ('46','mixed-order','{\"invoice_id\":\"84d4499b\"}','extra_user',UNIX_TIMESTAMP(),'10','done')");
$operationId = $pdo->lastInsertId();
$ledger = $pdo->prepare("INSERT INTO wallet_ledger (id_user, direction, amount, category, ref_table, ref_id)
    VALUES ('46','debit',10,'service_action','service_other',?)");
$ledger->execute([$operationId]);
$ledger->execute(['84d4499b']);
check($history('46', '84d4499b', ['activity_kind' => 'wallet_entry'])['total'] === 2,
    'Numeric operation references still resolve, while malformed operation references remain unlinked.');

ActivitySchema::stop($pdo);
$count = $history('42')['total'];
$pdo->exec("UPDATE user SET Balance = 1800 WHERE id = '42'");
check($history('42')['total'] === $count, 'Stopping recording retains historical rows.');
echo "Activity schema, legacy import, wallet rollback, actors, filtering, transfer and archive passed.\n";
