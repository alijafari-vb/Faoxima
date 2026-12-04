<?php

declare(strict_types=1);

use Faoxima\Wallet\Balance\Balances;
use Faoxima\Wallet\Balance\ResellerCredit;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty test database is required.');
$connect = static fn () => new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo = $connect();
function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
$pdo->exec("CREATE TABLE user (id VARCHAR(30) PRIMARY KEY, Balance INT, agent VARCHAR(5), maxbuyagent VARCHAR(100)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO user VALUES ('regular',0,'n','0'),('advanced',0,'n2','0'),('old',0,'n2','50'),('client',100,'f','unlimited')");
$charge = static fn ($id, $amount) => Balances::charge($pdo, $id, $amount, useResellerPurchaseCredit: true)['ok'];
check(!$charge('regular', 1) && $charge('advanced', 1), 'Old installations retain level defaults');
check($charge('old', 50) && !$charge('old', 1), 'Existing personal numeric limits remain valid');
$pdo->exec("CREATE TABLE shopSetting (Namevalue VARCHAR(100) PRIMARY KEY, value TEXT NOT NULL) ENGINE=InnoDB");
$pdo->exec("INSERT INTO shopSetting VALUES ('reseller_debt_n','70'),('reseller_debt_n2','100')");
$regular = ['agent' => 'n', 'maxbuyagent' => '0'];
check(Balances::allowsResellerCredit($regular, 0, 70, $pdo) && !Balances::allowsResellerCredit($regular, 0, 71, $pdo), 'Preview honors level limit exactly');
check($charge('regular', 70) && !$charge('regular', 1) && !$charge('advanced', 100) && $charge('advanced', 99), 'A purchase may reach but never pass a level limit');
ResellerCredit::updateUser($pdo, 'regular', 'fixed', '۱۰۰');
check($charge('regular', 30) && !$charge('regular', 1), 'Personal numeric override precedes level limit');
ResellerCredit::updateUser($pdo, 'advanced', 'fixed', '۰');
check(!$charge('advanced', 1) && Balances::credit($pdo, 'advanced', 120) && $charge('advanced', 20), 'Zero blocks debt while allowing funded spending and repayments');
ResellerCredit::updateUser($pdo, 'regular', 'inherit', '');
check(!$charge('regular', 1) && Balances::read($pdo, 'regular') == -100, 'Lower limits do not rewrite outstanding debt');
ResellerCredit::updateUser($pdo, 'old', 'unlimited', '');
check($charge('old', 200) && !Balances::charge($pdo, 'old', 1)['ok'], 'No credit for non-purchase debits');
check($charge('client', 100) && !$charge('client', 1), 'Customer role never draws reseller credit');
$pdo->exec("INSERT INTO user VALUES ('race',0,'n','0')");
$second = $connect();
$pdo->beginTransaction();
check($charge('race', 40), 'First debit succeeds');
$second->exec('SET innodb_lock_wait_timeout=1');
check(!Balances::charge($second, 'race', 40, useResellerPurchaseCredit: true)['ok'], 'Second connection cannot debit a locked balance');
$pdo->commit();
check(!Balances::charge($second, 'race', 40, useResellerPurchaseCredit: true)['ok'] && Balances::read($second, 'race') == -40,
    'Retry is rejected once remaining credit is too low');
echo "Reseller credit inheritance, personal overrides, locked debits and backward compatibility passed.\n";
