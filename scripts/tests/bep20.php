<?php

declare(strict_types=1);

use Faoxima\Payments\Crypto\Bep20;
use Faoxima\Payments\Crypto\Bep20Rpc;
use Faoxima\Payments\Crypto\Bep20Watcher;
use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Admin\Web\Pages\DirectCryptoSettings;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
define('RX_APP_RUNTIME_LOADED', true);
define('RX_CRON_INIT_LOADED', true);

function checkBep20(bool $passed, string $test): void
{
    if (!$passed) {
        throw new RuntimeException($test);
    }
}

function sendmessage(...$args): array
{
    return ['ok' => true];
}

final class FixtureBep20Rpc
{
    public int $final = 10;
    public array $headers = [];
    public array $events = [];
    public bool $rejectLogs = false;

    public function checkNetwork(): void
    {
    }

    public function block(int|string $number): array
    {
        $number = $number === 'finalized' ? $this->final : $number;
        return ['number' => $number, 'hash' => '0x' . str_pad(dechex($number), 64, '0', STR_PAD_LEFT), 'time' => $this->headers[$number]];
    }

    public function logs(string $wallet, int $from, int $to): array
    {
        if ($this->rejectLogs) {
            throw new RuntimeException('rpc_response');
        }
        return array_filter($this->events, static fn (array $event): bool => $event['block'] >= $from && $event['block'] <= $to);
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MySQL or MariaDB database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("CREATE TABLE Payment_report (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), id_order VARCHAR(191) UNIQUE,
    time VARCHAR(24), price INT, payment_Status VARCHAR(24), Payment_Method VARCHAR(40), id_invoice VARCHAR(200),
    crypto_currency VARCHAR(20), crypto_network VARCHAR(20), crypto_amount DECIMAL(30,9), crypto_wallet_to VARCHAR(255),
    crypto_iranian_mode TINYINT, crypto_rate_irt DECIMAL(20,4), source VARCHAR(12), crypto_tx_hash VARCHAR(100) UNIQUE,
    crypto_hash_at BIGINT, direct_payment_done INT DEFAULT 0, at_updated VARCHAR(24), dec_not_confirmed TEXT)
    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, Balance BIGINT, username VARCHAR(40)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO user VALUES ('10',0,'bep20_fixture'),('20',0,'bep20_late'),('30',0,'bep20_race')");
$pdo->exec("CREATE TABLE crypto_wallets (currency VARCHAR(20) PRIMARY KEY, wallet_address VARCHAR(255), enabled TINYINT) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(16))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TABLE PaySetting (NamePay VARCHAR(60) PRIMARY KEY, ValuePay VARCHAR(190))");
$pdo->exec("INSERT INTO PaySetting VALUES ('bep20_auto','1')");
$pdo->exec("CREATE TABLE topicid (idreport VARCHAR(30), report VARCHAR(32))");
$pdo->exec("INSERT INTO topicid VALUES ('0','buyreport'),('0','otherservice'),('0','otherreport'),('0','errorreport'),('0','porsantreport')");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40) PRIMARY KEY, username VARCHAR(64), password_hash VARCHAR(190), rule VARCHAR(24), iplogin VARCHAR(100))");
$pdo->exec("INSERT INTO admin VALUES ('100','owner','fixture-hash','administrator',NULL)");
$pdo->exec("CREATE TABLE fx_activity (user_id VARCHAR(40), occurred_at BIGINT, kind VARCHAR(40), state VARCHAR(20),
    actor_kind VARCHAR(20), actor_id VARCHAR(40), channel VARCHAR(20), source_table VARCHAR(40), source_id VARCHAR(40),
    phase VARCHAR(2), details TEXT) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE textbot (id_text VARCHAR(80), text TEXT)");
$wallet = '0x' . str_repeat('a', 40);
$pdo->prepare("INSERT INTO crypto_wallets VALUES ('USDT_BEP20',?,1)")->execute([$wallet]);
Bep20::install($pdo);
Bep20::install($pdo);
$now = time();
$first = new FixtureBep20Rpc();
$second = new FixtureBep20Rpc();
$first->headers[10] = $second->headers[10] = $now - 10;
$watch = new Bep20Watcher($pdo, [$first, $second]);
checkBep20(Bep20::create($pdo, '10', 100000, 100000, '0|0', 'miniapp', null)['error'] === 'bep20-unavailable', 'Fresh install is fail closed');
$second->rejectLogs = true;
$watch->run();
checkBep20(!Bep20::ready(Bep20::stream($pdo, $wallet)) && Bep20::stream($pdo, $wallet)['last_error'] === 'rpc_response',
    'A node that supports finalized blocks but refuses log queries must not open deposits');
$second->rejectLogs = false;
$watch->run();
checkBep20(Bep20::ready(Bep20::stream($pdo, $wallet)), 'Two agreeing providers establish readiness');
checkBep20(CheckoutSchema::ensureSchema($pdo), 'Checkout fixture is ready');
try {
    Bep20::create($pdo, '99', 89000, 100000, 'getconfigafterpay|fixture', 'miniapp', 'unavailable-checkout');
    throw new LogicException('A payment was issued without attaching its checkout');
} catch (RuntimeException $error) {
    checkBep20($error->getMessage() === 'bep20_checkout_attach'
        && (int) $pdo->query('SELECT COUNT(*) FROM Payment_report')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM fx_bep20_invoice')->fetchColumn() === 0,
        'Reservation and payment disappear together if the checkout association fails');
}
$invoice = Bep20::create($pdo, '10', 100000, 100000, '0|0', 'miniapp', null);
$late = Bep20::create($pdo, '20', 100000, 100000, '0|0', 'miniapp', null);
$cancelled = Bep20::create($pdo, '30', 100000, 100000, '0|0', 'miniapp', null);
checkBep20(!empty($invoice['ok']) && $invoice['amount_exact'] !== $late['amount_exact'] && $invoice['amount_exact'] !== $cancelled['amount_exact'],
    'Amounts have separate permanent reservations across users');
checkBep20(Bep20::create($pdo, '10', 100000, 100000, '0|0', 'miniapp', null)['order_id'] === $invoice['order_id'],
    'Duplicate checkout resumes the existing invoice');
checkBep20(!Bep20::cancel($pdo, $cancelled['order_id'], '20') && Bep20::cancel($pdo, $cancelled['order_id'], '30'), 'Only the owner can cancel');
checkBep20(Bep20::reserved($pdo, $wallet, $cancelled['amount_exact']), 'Cancellation preserves the amount reservation');
checkBep20(ManualCrypto::crypto_attach_hash($invoice['order_id'], str_repeat('e',64))['error'] === 'bep20-automatic',
    'Customer hash cannot change auto payment state');

$saved = Bep20::invoice($pdo, $invoice['order_id']);
$expire = $pdo->prepare('UPDATE fx_bep20_invoice SET expires_at=? WHERE order_id=?');
$expire->execute([$now + 5, $late['order_id']]);
$event = static function (string $order, string $digit, int $index, int $block, ?string $amount = null) use ($pdo, $first, $wallet): array {
    $reserved = Bep20::invoice($pdo, $order);
    return [
        'tx' => '0x' . str_repeat($digit, 64), 'index' => $index, 'block' => $block,
        'block_hash' => $first->block($block)['hash'], 'wallet' => $wallet, 'sender' => '0x' . str_repeat('b', 40),
        'units' => $amount ?? $reserved['amount_units'],
    ];
};
$first->headers[11] = $second->headers[11] = $now + 4;
$first->headers[12] = $second->headers[12] = $now + 6;
$first->final = $second->final = 12;
$good = $event($invoice['order_id'], '1', 0, 11);
$first->events = ['1:0' => $good];
$watch->run();
checkBep20(Bep20::stream($pdo, $wallet)['last_error'] === 'log_disagreement'
    && (int) Bep20::stream($pdo, $wallet)['block_number'] === 10, 'Disagreement neither advances the cursor nor settles');
$first->events['2:1'] = $event($late['order_id'], '2', 1, 12);
$first->events['3:0'] = $event($cancelled['order_id'], '3', 0, 11);
$first->events['4:0'] = $event($invoice['order_id'], '4', 0, 11, '1');
$second->events = $first->events;
$pdo->exec("CREATE TRIGGER fixture_block_write BEFORE INSERT ON fx_bep20_transfer FOR EACH ROW
    BEGIN IF NEW.state = 'accepted' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rollback'; END IF; END");
$watch->run();
checkBep20((int) Bep20::stream($pdo, $wallet)['block_number'] === 10
    && (int) $pdo->query("SELECT COUNT(*) FROM Payment_report WHERE payment_Status='paid'")->fetchColumn() === 0,
    'Recording evidence and payment claim roll back together on a write failure');
$pdo->exec("DROP TRIGGER fixture_block_write");
$watch->run();

$states = array_column(Bep20::recentTransfers($pdo, false, 1), 'state', 'tx_hash');
checkBep20(in_array($states[$good['tx']] ?? null, ['accepted','delivered'], true), 'Exact confirmed payment is accepted');
checkBep20(($states['0x' . str_repeat('2',64)] ?? null) === 'outside_window', 'Late payment is reviewed');
checkBep20(($states['0x' . str_repeat('3',64)] ?? null) === 'invoice_closed', 'Payment after cancellation is reviewed');
checkBep20(($states['0x' . str_repeat('4',64)] ?? null) === 'unmatched_amount', 'An amount differing by token units never auto-credits');
$balance = (int) $pdo->query("SELECT Balance FROM user WHERE id='10'")->fetchColumn();
checkBep20($balance === 100000, 'The accepted transfer uses the actual wallet and ledger workflow');
$watch->run();
checkBep20((int) $pdo->query("SELECT Balance FROM user WHERE id='10'")->fetchColumn() === $balance
    && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE category='topup_crypto'")->fetchColumn() === 1,
    'Replay cannot create a second wallet entry');
checkBep20(!Bep20::cancel($pdo, $invoice['order_id'], '10'), 'A settled invoice cannot be cancelled');
$admin = ['id_admin'=>'100', 'username'=>'owner', 'rule'=>'administrator', 'password_hash'=>'fixture-hash'];
$review = ['tx_hash' => '0x' . str_repeat('2',64), 'log_index' => '1', 'note' => 'پرداخت پس از مهلت رسیده است.'];
DirectCryptoSettings::reviewTransfer($pdo, $review, $admin);
checkBep20(!in_array($review['tx_hash'], array_column(Bep20::recentTransfers($pdo, true, 1), 'tx_hash'), true)
    && (int) $pdo->query("SELECT COUNT(*) FROM fx_activity")->fetchColumn() === 1,
    'A reviewed transfer leaves the review queue and records its administrator');

$log = [
    'address' => Bep20Rpc::TOKEN, 'removed' => false, 'topics' => [
        '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
        '0x' . str_repeat('0',24) . str_repeat('b',40), '0x' . str_repeat('0',24) . substr($wallet, 2),
    ],
    'transactionHash' => $good['tx'], 'blockHash' => $good['block_hash'], 'blockNumber' => '0xb', 'logIndex' => '0x0',
    'data' => '0x' . str_pad('de0b6b3a7640000', 64, '0', STR_PAD_LEFT),
];
checkBep20(Bep20Rpc::event($log, $wallet)['units'] === '1000000000000000000', 'Solidity uint256 is converted to exact base units');
foreach ([['removed'=>true], ['address'=>$wallet], ['topics'=>array_reverse($log['topics'])]] as $bad) {
    try {
        Bep20Rpc::event(array_replace($log, $bad), $wallet);
        throw new LogicException('Invalid RPC event was accepted');
    } catch (RuntimeException $error) {
        checkBep20($error->getMessage() === 'invalid_transfer', 'Wrong token, receiver or orphaned event is rejected');
    }
}
checkBep20(Bep20::amountDisplay($saved['amount_units']) === $invoice['amount_exact'], 'Invoice amount is preserved exactly');
echo "BEP20 reservations, chain agreement, expiry, cancellation, reviewed transfers and exactly-once wallet credit passed.\n";
