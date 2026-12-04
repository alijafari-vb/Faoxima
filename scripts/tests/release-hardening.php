<?php

declare(strict_types=1);

use Faoxima\Admin\Security\OperationalSecret;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Api\Runtime\Auth;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Settlement\CallbackClaims;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MariaDB/MySQL database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, token VARCHAR(100)) DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO user VALUES ('10', 'legacy-token')");
$pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', Auth::sessionTableDefinition()));
$first = Auth::issueToken(10);
$second = Auth::issueToken(10);
check($first !== $second && Auth::userFromToken($first)['id'] === '10' && Auth::userFromToken($second)['id'] === '10',
    'Multiple verified devices receive separate valid sessions');
check(Auth::userFromToken('legacy-token') === null, 'Legacy bearer is rejected');
$stored = $pdo->query("SELECT LOWER(HEX(token_hash)) FROM miniapp_session")->fetchAll(PDO::FETCH_COLUMN);
check(count($stored) === 2 && in_array(hash('sha256', $first), $stored, true) && in_array(hash('sha256', $second), $stored, true),
    'Session storage does not contain the raw bearer');
$expire = $pdo->prepare('UPDATE miniapp_session SET expires_at = ? WHERE token_hash = UNHEX(?)');
$expire->execute([time(), hash('sha256', $first)]);
check(Auth::userFromToken($first) === null && Auth::userFromToken($second) !== null, 'Expiry affects only the expired session');

$pdo->exec('CREATE TEMPORARY TABLE admin (id_admin VARCHAR(30) PRIMARY KEY, username VARCHAR(100),
    password VARCHAR(100), password_hash VARCHAR(255), rule VARCHAR(30))');
$pdo->exec("INSERT INTO admin VALUES ('10','root','first-fixture-password',NULL,'administrator'),
    ('20','root','second-fixture-password',NULL,'support'), ('30','owner','owner-fixture-password',NULL,'administrator')");
check(WebAccess::findByUsername($pdo, 'root') === false, 'Ambiguous names cannot resolve');
WebAccess::migrateCredentials($pdo);
WebAccess::migrateCredentials($pdo);
$manager = WebAccess::findByUsername($pdo, 'admin-10');
$support = WebAccess::findByUsername($pdo, 'admin-20');
$owner = WebAccess::findByUsername($pdo, 'owner');
check($manager['password'] === '' && password_verify('first-fixture-password', $manager['password_hash'])
    && $support['rule'] === 'support' && password_verify('second-fixture-password', $support['password_hash'])
    && password_verify('owner-fixture-password', $owner['password_hash']), 'Migration preserves passwords, identity, roles and unique names');

putenv('FAOXIMA_FIXTURE_OPERATION_SECRET=' . str_repeat('e', 32));
check(OperationalSecret::matches('FAOXIMA_FIXTURE_OPERATION_SECRET', str_repeat('e', 32))
    && !OperationalSecret::matches('FAOXIMA_FIXTURE_OPERATION_SECRET', 'first-fixture-password')
    && !OperationalSecret::matches('FAOXIMA_UNSET_FIXTURE_SECRET', ''), 'Operational credentials are independent and absent configuration is rejected');

$pdo->exec("CREATE TEMPORARY TABLE invoice (id_invoice VARCHAR(50) PRIMARY KEY, id_user VARCHAR(30),
    username VARCHAR(100), Service_location VARCHAR(50), Status VARCHAR(40), user_info TEXT, notifctions TEXT)");
$pdo->exec('CREATE TEMPORARY TABLE marzban_panel (name_panel VARCHAR(50), code_panel VARCHAR(50))');
$pdo->exec("INSERT INTO invoice VALUES ('east-order','10','same','east','active','{}','{}'), ('west-order','20','same','west','active','{}','{}'),
    ('archived','10','other','east','removebyuser','{}','{}')");
$pdo->exec("INSERT INTO marzban_panel VALUES ('east','eastern'), ('west','western')");
check(SubscriptionInvoice::forPanelEvent($pdo, 'same', null) === null, 'Cross-panel duplicates require panel identity');
check(SubscriptionInvoice::forPanelEvent($pdo, 'same', 'western')['id_invoice'] === 'west-order'
    && SubscriptionInvoice::forPanelEvent($pdo, 'same', 'unknown') === null, 'Panel code constrains event resolution');
$archived = $pdo->query("SELECT * FROM invoice WHERE id_invoice = 'archived'")->fetch(PDO::FETCH_ASSOC);
check(SubscriptionInvoice::savePanelSnapshot($pdo, $archived, ['status' => 'active']) === 'removebyuser'
    && $pdo->query("SELECT Status FROM invoice WHERE id_invoice = 'archived'")->fetchColumn() === 'removebyuser', 'Provider observation does not restore a removed invoice');
$waiting = SubscriptionInvoice::forPanelEvent($pdo, 'same', 'eastern');
check(SubscriptionInvoice::savePanelSnapshot($pdo, $waiting, ['status' => 'on_hold']) === 'send_on_hold'
    && (int) $pdo->query("SELECT JSON_EXTRACT(notifctions, '$.on_hold_reminded') FROM invoice WHERE id_invoice = 'east-order'")->fetchColumn() === 0,
    'A new waiting cycle explicitly starts with a pending reminder');

$pdo->exec("CREATE TABLE Payment_report (id INT PRIMARY KEY, id_order VARCHAR(191) UNIQUE, id_user VARCHAR(40), price VARCHAR(40),
    Payment_Method VARCHAR(40), payment_Status VARCHAR(32), source VARCHAR(20), direct_payment_done INT DEFAULT 0,
    payment_processing_version INT DEFAULT 0, tronado_local_state VARCHAR(30), tronado_review_reason VARCHAR(255),
    tronado_paid_toman INT, dec_not_confirmed TEXT) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE service_other (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100),
    value VARCHAR(100), time VARCHAR(100), price VARCHAR(40), type VARCHAR(32), status VARCHAR(30), output TEXT) ENGINE=InnoDB");
check(Schema::ensureSchema($pdo), 'Payment fulfillment schema can be prepared');
$pdo->exec("INSERT INTO Payment_report (id,id_order,id_user,price,Payment_Method,payment_Status) VALUES
    (1,'one','10','16110','cart to cart','Unpaid'), (2,'two','20','16110','cart to cart','waiting'),
    (3,'three','20','16120','cart to cart','Unpaid')");
$ambiguous = hash('sha256', 'ambiguous fixture');
check(CallbackClaims::claimCard($pdo, 16110.0, $ambiguous) === null, 'Equal candidate amounts do not auto-settle');
check((int) $pdo->query("SELECT COUNT(*) FROM service_other WHERE type = 'card_sms_review'")->fetchColumn() === 1,
    'Ambiguous evidence is recorded once for manual review');
$pdo->exec("UPDATE Payment_report SET payment_Status = 'cancelled' WHERE id = 2");
check(CallbackClaims::claimCard($pdo, 16110.0, $ambiguous) === null, 'Ambiguous evidence remains unclaimable after a cancellation');
$unique = hash('sha256', 'unique fixture');
$claim = CallbackClaims::claimCard($pdo, 16120.0, $unique);
check($claim['payment']['id_order'] === 'three' && CallbackClaims::claimCard($pdo, 16120.0, $unique) === null
    && $pdo->query("SELECT payment_Status FROM Payment_report WHERE id = 3")->fetchColumn() === 'paid',
    'Unique evidence is recorded and settled once');

echo "Release checks passed for Mini App sessions, legacy admin migration, panel event identity and card payment ambiguity.\n";
