<?php

declare(strict_types=1);

use Faoxima\Admin\Keyboard\AdminDashboardMenu;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Admin\Security\TelegramAccess;
use Faoxima\Admin\Telegram\Handlers\ManualSaleConversation;
use Faoxima\Admin\Telegram\Runtime\Dispatcher;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Telegram\Runtime\Webhook;
use Faoxima\Telegram\Support\Transport;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/jdf.php';
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
restore_exception_handler();
date_default_timezone_set('Asia/Tehran');
define('RX_APP_RUNTIME_LOADED', true);
define('REFACTORED_LEGACY_ROOT', dirname(__DIR__, 2));

function checkSale(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

function sendmessage($owner, $message, $keyboard = null, ...$args): array
{
    $GLOBALS['manualReplies'][] = [$owner, $message, $keyboard];
    return ['ok' => true];
}

function telegram($method, $args): array
{
    return ['ok' => true];
}

function Editmessagetext($owner, $messageId, $message, $keyboard, ...$args): array
{
    return sendmessage($owner, $message, $keyboard);
}

function sendphoto($owner, CURLFile $photo, string $caption, ?array &$delivery = null): array
{
    $path = $photo->getFilename();
    $GLOBALS['manualPhotos'][] = ['owner' => $owner, 'caption' => $caption, 'path' => $path, 'image' => file_get_contents($path)];
    $ok = empty($GLOBALS['rejectManualPhoto']);
    $delivery = ['delivery_status' => $ok ? 'completed' : 'failed'];
    return ['ok' => $ok];
}

final class FixtureManualSalePanel
{
    public int $calls = 0;
    public bool $uncertain = false;
    public array $users = [];

    public function DataUser(string $panel, string $username): array
    {
        return $this->users[$username] ?? ['status' => 'Unsuccessful', 'msg' => 'User not found'];
    }

    public function createUser(string $panel, string $code, string $username, array $data, bool $rename): array
    {
        $this->calls++;
        checkSale($code === 'customvolume' && !$rename && $data['ip_limit'] === 2, 'The same custom IP limit and exact name reach the provider');
        $this->users[$username] = ['status' => 'active', 'username' => $username, 'data_limit' => $data['data_limit'],
            'expire' => $data['expire'], 'used_traffic' => 0, 'subscription_url' => 'https://fixture.invalid/sub/' . $username,
            'note' => $data['from_id'] . ' |  | ' . $data['type']];
        if ($this->uncertain) {
            throw new RuntimeException('fixture provider timeout after creating the account');
        }
        return ['status' => 'successful', 'username' => $username, 'subscription_url' => $this->users[$username]['subscription_url']];
    }
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MySQL or MariaDB database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("CREATE TABLE user (id VARCHAR(32) PRIMARY KEY, Balance BIGINT, step VARCHAR(50), Processing_value TEXT,
    username VARCHAR(32) DEFAULT 'fixture', register BIGINT DEFAULT 1, codeInvitation VARCHAR(16) DEFAULT 'fixture',
    agent VARCHAR(5) DEFAULT 'f', User_Status VARCHAR(16) DEFAULT 'Active', verify INT DEFAULT 1,
    last_message_time BIGINT DEFAULT 0, message_count INT DEFAULT 0)");
$pdo->exec("INSERT INTO user (id, Balance, step, Processing_value) VALUES ('10',0,'home','0'),('11',0,'home','0'),('20',25000,'home','0')");
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(10), keyboardmain TEXT, Channel_Report VARCHAR(32),
    inlinebtnmain VARCHAR(16), roll_Status VARCHAR(16), Bot_Status VARCHAR(16))");
$pdo->exec("INSERT INTO setting VALUES ('off','','','oninline','rolleoff','botstatuson')");
$pdo->exec("CREATE TABLE shopSetting (Namevalue VARCHAR(32), value VARCHAR(32))");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(32), rule VARCHAR(20))");
$pdo->exec("INSERT INTO admin VALUES ('10','administrator'),('11','support')");
$pdo->exec("CREATE TABLE topicid (report VARCHAR(32), idreport INT)");
$pdo->exec("INSERT INTO topicid VALUES ('otherreport',0)");
$pdo->exec("CREATE TABLE textbot (id_text VARCHAR(32), text TEXT)");
$pdo->exec("CREATE TABLE channels (link VARCHAR(32))");
$pdo->exec("CREATE TABLE marzban_panel (id INT PRIMARY KEY, code_panel VARCHAR(20), name_panel VARCHAR(70), type VARCHAR(20),
    limit_panel VARCHAR(20), position INT, status VARCHAR(16), shop_features TEXT)");
$pdo->exec("INSERT INTO marzban_panel VALUES (1,'r1','Rebecca Fixture','rebecca','unlimited',1,'active','{\"custom_ip_limit\":2}'),
    (2,'r2','Receipt Only','Manualsale','unlimited',2,'active',NULL)");
$pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(70), Service_location VARCHAR(70),
    time_sell VARCHAR(30), name_product VARCHAR(70), price_product VARCHAR(20), Volume VARCHAR(16), Service_time VARCHAR(16),
    Status VARCHAR(20), bottype VARCHAR(20), notifctions TEXT, ip_limit VARCHAR(20), user_info TEXT, discount_amount VARCHAR(20), discount_code VARCHAR(20))
    DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE Payment_report (id_user VARCHAR(32), payment_Status VARCHAR(24), Payment_Method VARCHAR(40), time VARCHAR(30),
    at_updated VARCHAR(30), price VARCHAR(20)) DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE service_other (id_user VARCHAR(32), type VARCHAR(40), price VARCHAR(30), value TEXT, status VARCHAR(20), time VARCHAR(30))");
$pdo->exec("CREATE TABLE cancel_service (id_invoice VARCHAR(200), id_user VARCHAR(32), status VARCHAR(20), refund_amount BIGINT, resolved_at VARCHAR(30))");

checkSale(!ManualSales::available($pdo), 'A previous installation has no manual sales');
ManualSales::install($pdo);
ManualSales::install($pdo);
checkSale(ManualSales::available($pdo) && count(ManualSales::panels($pdo)) === 1, 'Installation is repeatable and lists live provisioning panels only');

$APIKEY = 'local-manual-sale-fixture';
$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = Transport::getTelegramExpectedSecretToken();
class_alias(FixtureManualSalePanel::class, 'ManagePanel');
$webhookClick = static function (string $callback, string $sender = '10'): array {
    global $update, $from_id, $datain, $text, $callback_query_id, $message_id, $Chat_type, $domainhosts,
        $username, $first_name, $last_name, $admin_ids, $adminrulecheck, $rx_admin_instant_deleted, $manualReplies;
    $from_id = $sender;
    $datain = $callback;
    $text = '';
    $Chat_type = 'private';
    $domainhosts = 'fixture.invalid';
    $first_name = $last_name = $username = 'fixture';
    $callback_query_id = 'fixture-callback';
    $message_id = 1;
    $adminrulecheck = ['rule' => 'administrator'];
    $rx_admin_instant_deleted = null;
    $manualReplies = [];
    $update = ['callback_query' => ['id' => $callback_query_id, 'data' => $callback,
        'message' => ['chat' => ['id' => $sender, 'type' => $Chat_type]]]];
    if (Webhook::run() === true && in_array($sender, $admin_ids, true)) {
        Dispatcher::run();
    }
    return $manualReplies[0] ?? [];
};
$textbotlang = json_decode(file_get_contents(dirname(__DIR__, 2) . '/text.json'), true)['fa'];
$setting = ['inlinebtnmain' => 'oninline'];
$keyboardadmin = AdminDashboardMenu::build('administrator', $textbotlang, ['__rxplain__' => 1], null);
$buttons = array_merge(...json_decode($keyboardadmin, true)['inline_keyboard']);
$menuCallback = array_column($buttons, 'callback_data', 'text')['🧾 فروش دستی اشتراک'];
$pdo->exec("UPDATE user SET step='getprice' WHERE id='10'");
foreach ([$menuCallback, 'ms:menu'] as $callback) {
    $reply = $webhookClick($callback);
    $actions = array_column(array_merge(...($reply[2]['inline_keyboard'] ?? [])), 'callback_data');
    checkSale(str_contains($reply[1] ?? '', 'فروش دستی اشتراک') && in_array('adminsale:new', $actions, true)
        && in_array('adm_hub_main', $actions, true), 'New and previously sent dashboard buttons open manual sales through the webhook');
}
checkSale(str_contains($webhookClick('ms:new:20')[1] ?? '', 'نام'), 'A previously sent customer-management button starts the manual sale');
$webhookClick($menuCallback);
foreach (['10', '20'] as $sender) {
    foreach (['myst:username:a:1', 'ms:username:a:1'] as $callback) {
        checkSale(str_contains($webhookClick($callback, $sender)[1] ?? '', 'اشتراک‌های من'), 'Subscription table navigation works for admins and customers');
    }
}

$ManagePanel = new FixtureManualSalePanel();
$access = TelegramAccess::forSender('10', ['10', '11']);
$staffAccess = TelegramAccess::forSender('11', ['10', '11']);
$command = static function (string $input, bool $callback = true, string $role = 'administrator', string $type = 'private') use ($pdo, $access, $staffAccess): void {
    $id = $role === 'support' ? '11' : '10';
    $message = ['chat' => ['type' => $type, 'id' => $id]];
    $update = $callback ? ['callback_query' => ['data' => $input, 'message' => $message, 'id' => 'test']]
        : ['message' => $message + ['text' => $input]];
    $statement = $pdo->prepare('SELECT * FROM user WHERE id=?');
    $statement->execute([$id]);
    checkSale(ManualSaleConversation::handle($pdo, $role === 'support' ? $staffAccess : $access, $role, $update, $statement->fetch(PDO::FETCH_ASSOC)),
        'Manual sale actions are handled by their isolated conversation');
};
$draft = static fn (): array => json_decode($pdo->query("SELECT Processing_value FROM user WHERE id='10'")->fetchColumn(), true) ?: [];
$findInvoice = static fn (string $id): array => $pdo->query("SELECT * FROM invoice WHERE id_invoice=" . $pdo->quote($id))->fetch(PDO::FETCH_ASSOC);

$command('adminsale:new:20', true, 'support');
$command('adminsale:new:20', true, 'administrator', 'group');
checkSale($draft() === [] || $pdo->query("SELECT step FROM user WHERE id='10'")->fetchColumn() === 'home', 'Private admin gate rejects staff and groups');
$command('adminsale:new:20');
$id = $draft()['id'];
$command('abc name', false);
checkSale($draft()['stage'] === 'name', 'Invalid text does not advance the wizard');
$command('Customer-Promo', false);
$command('۱۲', false);
$command('۳۰', false);
$command('۳۰۰٬۰۰۰', false);
$command('adminsale:status:' . $id . ':unpaid');
$manualPhotos = [];
$command('adminsale:finish:' . $id);
$photo = $manualPhotos[0] ?? [];
$link = 'https://fixture.invalid/sub/customer-promo';
checkSale(($photo['owner'] ?? null) === '10' && strip_tags($photo['caption'] ?? '') === "🔗 لینک اشتراک\n$link"
    && getimagesizefromstring($photo['image'])[2] === IMAGETYPE_PNG && !is_file($photo['path'])
    && !str_contains(end($manualReplies)[1], $link), 'The administrator gets a forwardable QR with its URL as the caption and a separate order summary');
if ($path = getenv('FAOXIMA_TEST_QR_OUTPUT')) {
    file_put_contents($path, $photo['image']);
}
$command('adminsale:finish:' . $id);
$command('adminsale:finish:' . $id, true, 'support');
$command('adminsale:finish:' . $id, true, 'administrator', 'group');
checkSale(count($manualPhotos) === 1 && str_contains(end($manualReplies)[1], $link),
    'Reopening, staff, and group clicks cannot resend the QR, and the admin can retrieve the link from the order');
$record = ManualSales::find($pdo, $id);
$invoice = $findInvoice($id);
checkSale($record['state'] === 'delivered' && $record['paid_at'] === null && $invoice['id_user'] === '20'
    && $invoice['username'] === 'customer-promo' && (int) $invoice['price_product'] === 300000 && !SubscriptionRefunds::eligible($invoice)
    && $ManagePanel->calls === 1 && count(ManualSales::listing($pdo, 'unpaid', 0)) === 1,
    'An unpaid named order is delivered once, linked to the customer, and available for manual collection');
checkSale(ManualSales::connection($pdo, $id) === $link, 'The administrator can retrieve the delivered connection');
$now = time();
$report = static fn (string $view): array => PanelReport::load($pdo, PanelReport::filters(['tab' => 'manual_sales', 'manual_view' => $view]))['all'];
checkSale((int) $report('booked')['net'] === 300000 && (int) $report('collected')['net'] === 0
    && (int) $report('unpaid')['net'] === 300000, 'Delivery alone creates booking and balance due, rather than a receipt');

$command('adminsale:pay:' . $id . ':0');
$command('adminsale:setpaid:' . $id . ':0');
$command('adminsale:setpaid:' . $id . ':0');
checkSale((int) $report('collected')['net'] === 300000 && (int) $report('unpaid')['net'] === 0
    && count(ManualSales::history($pdo, $id)) === 1, 'Stale receipt callbacks cannot record another payment');
$command('adminsale:fix:' . $id . ':1');
$command('وجه هنوز واریز نشده بود', false);
$command('adminsale:setpaid:' . $id . ':0');
$history = ManualSales::history($pdo, $id);
checkSale(count($history) === 2 && $history[0]['action'] === 'reversed' && $history[0]['actor_id'] === '10'
    && $history[0]['reason'] === 'وجه هنوز واریز نشده بود' && (int) $report('collected')['net'] === 0
    && (int) $report('unpaid')['net'] === 300000 && $findInvoice($id)['Status'] === 'active',
    'Reversal is a signed audit event and cannot disable the delivered subscription');

$command('adminsale:new');
$external = $draft()['id'];
$command('adminsale:auto:' . $external);
checkSale((bool) preg_match('/\Au[a-f0-9]{10}\z/', $draft()['username']), 'The admin can pick automatic naming');
$command('5', false);
$command('10', false);
$command('50000', false);
$command('adminsale:status:' . $external . ':paid');
$rejectManualPhoto = true;
$command('adminsale:finish:' . $external);
$rejectManualPhoto = false;
checkSale(count($manualPhotos) === 2 && str_contains(end($manualReplies)[1], ManualSales::connection($pdo, $external)),
    'A Telegram photo failure still delivers the link as text');
checkSale(ManualSales::find($pdo, $external)['customer_id'] === null && $findInvoice($external)['id_user'] === '10'
    && (int) $report('collected')['net'] === 50000, 'External sales are delivered to the admin and may start as paid');
checkSale((int) $pdo->query("SELECT SUM(Balance) FROM user")->fetchColumn() === 25000
    && (int) $pdo->query('SELECT COUNT(*) FROM Payment_report')->fetchColumn() === 0, 'Manual sales do not withdraw a wallet or enter gateway settlement');

$ManagePanel->uncertain = true;
$review = str_repeat('b', 16);
$reviewDraft = ['id' => $review, 'username' => 'timeout-user', 'volume' => 3, 'days' => 15,
    'price' => 100000, 'paid' => false, 'panel' => 'r1', 'customer' => '20'];
checkSale(ManualSales::create($pdo, $ManagePanel, '10', $reviewDraft)['state'] === 'review', 'A timeout records a reviewable order');
checkSale(ManualSales::create($pdo, $ManagePanel, '10', $reviewDraft)['state'] === 'review' && $ManagePanel->calls === 3,
    'Reopening an uncertain order cannot send another create request');
$pdo->prepare('UPDATE admin_manual_sale SET created_at=? WHERE id=?')->execute([$now - 61, $review]);
$remoteExpiry = $ManagePanel->users['timeout-user']['expire'];
$ManagePanel->users['timeout-user']['expire'] += 86400;
$command('adminsale:verify:' . $review);
checkSale(ManualSales::find($pdo, $review)['state'] === 'review' && count($manualPhotos) === 2,
    'Read-only recovery rejects an account with different terms');
$ManagePanel->users['timeout-user']['expire'] = $remoteExpiry;
$command('adminsale:verify:' . $review);
$command('adminsale:verify:' . $review);
checkSale(ManualSales::find($pdo, $review)['state'] === 'delivered' && $ManagePanel->calls === 3 && count($manualPhotos) === 3
    && str_contains(end($manualPhotos)['caption'], 'https://fixture.invalid/sub/timeout-user'),
    'Read-only recovery delivers the confirmed account QR and does not create it or send the QR again');
$pdo->prepare("INSERT INTO Payment_report VALUES ('20','paid','fixture',?,NULL,'10000')")->execute([(string) $now]);
$payments = PanelReport::load($pdo, PanelReport::filters(['tab' => 'payments']));
checkSale((int) $payments['all']['net'] === 60000 && (int) $payments['all']['outgoing'] === 300000,
    'Unified web payments count receipts and corrections alongside ordinary payments exactly once');
$grouped = array_column(Statistics::rx_stats_real_payment_totals($pdo), null, 'Payment_Method');
checkSale((int) $grouped['فروش دستی']['sumpay'] === 50000 && (int) $grouped['فروش دستی']['countpay'] === 1,
    'Telegram payment totals include net manual receipts and ignore reversed settlements');
Statistics::snapshotPurchase($pdo, $id, $now);
$sales = PanelReport::load($pdo, PanelReport::filters(['tab' => 'sales']));
checkSale((int) $sales['all']['net'] === 450000, 'General sales include each delivered manual order once, even with a legacy sale snapshot');
$pdo->prepare('UPDATE admin_manual_sale SET created_at=? WHERE id=?')->execute([$now - 86400, $external]);
$today = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d');
$on = static fn (string $view): array => PanelReport::load($pdo, PanelReport::filters(['tab' => 'manual_sales', 'manual_view' => $view,
    'period' => 'custom', 'from' => $today, 'to' => $today]))['all'];
checkSale((int) $on('booked')['net'] === 400000 && (int) $on('collected')['net'] === 50000,
    'Booking and collection respect their independent report dates');

echo "Manual sale webhook routing, wizard, access, QR and text delivery, idempotency, payment corrections, recovery, and web totals passed.\n";
