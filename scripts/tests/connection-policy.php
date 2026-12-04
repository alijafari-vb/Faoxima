<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\PanelProviders;
use Faoxima\Api\Handlers\PurchaseHandler;
use Faoxima\Core\Cron\Schedules;
use Faoxima\Cron\Services\IpLimitNotifier;
use Faoxima\Services\Fulfillment\Purchase;
use Faoxima\Services\Panels\ConnectionPolicy;
use Faoxima\Services\Subscriptions\PlanLabel;
use Faoxima\Telegram\Support\ServiceProductIdentity;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkConnection(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

final class FixtureConnectionInsights
{
    public static array $ips = [];
    public static int $requests = 0;
    public static bool $available = true;

    public static function rebeccaClientIpIndex(string $panel): array
    {
        self::$requests++;
        return ['status' => self::$available, 'users' => self::$ips];
    }
}
final class FixtureConnectionCron
{
    public static string $directory;

    public static function rx_cron_runtime_dir(): string
    {
        return self::$directory;
    }

    public static function rx_cron_time_up(): bool
    {
        return false;
    }
}
final class FixtureConnectionTask
{
    public static function rx_cron_task_complete(string $message): void
    {
    }
}
final class FixtureConnectionProvisioning
{
    public array $payload;

    public function createUser(string $panel, string $product, string $username, array $payload, bool $rename): array
    {
        $this->payload = $payload;
        return ['username' => $username];
    }
}
function sendmessage($owner, $message, ...$args): void
{
    $GLOBALS['connectionMessages'][] = [$owner, $message];
}
class_alias(FixtureConnectionInsights::class, \Faoxima\Services\Panels\Drivers\Rebecca::class);
class_alias(FixtureConnectionCron::class, \Faoxima\Cron\Runtime\CronRuntime::class);
class_alias(FixtureConnectionTask::class, \Faoxima\Cron\Runtime\TaskState::class);

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MySQL or MariaDB database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
define('RX_APP_RUNTIME_LOADED', true);
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(10))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TABLE textbot (id_text VARCHAR(100) PRIMARY KEY, text TEXT)");
$pdo->exec("CREATE TABLE fx_activity (user_id VARCHAR(40), occurred_at BIGINT, kind VARCHAR(40), state VARCHAR(20),
    actor_kind VARCHAR(20), actor_id VARCHAR(40), channel VARCHAR(20), source_table VARCHAR(40), source_id VARCHAR(40), phase VARCHAR(2), details TEXT)");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(30) PRIMARY KEY, username VARCHAR(70), rule VARCHAR(40), password_hash VARCHAR(255), iplogin VARCHAR(200))");
$pdo->exec("INSERT INTO admin VALUES ('1','admin','administrator','fixture-password-hash',NULL)");
$admin = $pdo->query("SELECT * FROM admin")->fetch(PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE marzban_panel (id INT PRIMARY KEY, code_panel VARCHAR(20), name_panel VARCHAR(70), type VARCHAR(20),
    limit_panel VARCHAR(12), ip_limit_guard VARCHAR(20), shop_features TEXT, national_net_status VARCHAR(20)) DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO marzban_panel VALUES (1,'r1','Rebecca Fixture','rebecca','unlimited','onipguard','{\"directbuy\":\"1\"}',NULL),
    (2,'r2','Other Location','Manualsale','unlimited','offipguard',NULL,NULL)");
$pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(40) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(70), Service_location VARCHAR(70),
    Status VARCHAR(20), ip_limit VARCHAR(20), ip_last_seen TEXT, pricing_snapshot TEXT) DEFAULT CHARSET=utf8mb4");
$pdo->exec("INSERT INTO invoice VALUES ('a','10','first','Rebecca Fixture','active','2','[\"192.0.2.1\"]',NULL),
    ('b','20','second','Rebecca Fixture','active','1',NULL,NULL)");

$panel = static fn (): array => PanelProviders::find($pdo, 1);
$key = 'fixture-revision-key';
$save = static function (array $policy, ?string $revision = null, int $id = 1) use ($pdo, $admin, $key): void {
    PanelProviders::update($pdo, $id, [
        'revision' => $revision ?? PanelProviders::revision(PanelProviders::find($pdo, $id), $key),
        'connection_policy' => $policy,
    ], $key, $admin);
};
$reject = static function (callable $call, string $message): void {
    try {
        $call();
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException($message);
};

checkConnection(ConnectionPolicy::customIpLimit($panel()) === 0 && ConnectionPolicy::notification($panel())['mode'] === 'details',
    'Existing locations have a compatible default');
$revision = PanelProviders::revision($panel(), $key);
$save(['mode' => 'summary', 'cooldown' => '۱۵', 'custom_limit' => '۲'], $revision);
checkConnection(ConnectionPolicy::customIpLimit($panel()) === 2 && PanelProviders::features($panel())['directbuy'] === '1',
    'The web form saves Persian digits and preserves existing storefront features');
$reject(static fn () => $save(['custom_limit' => '3'], $revision), 'Stale forms must not change connection policy');
$reject(static fn () => $save(['custom_limit' => '101']), 'Excessive connection limits must fail validation');
$reject(static fn () => $save(['cooldown' => '1.5']), 'Fractions are rejected by the cooldown setting');
$reject(static fn () => $save(['mode' => 'details'], null, 2), 'An unsupported provider cannot enable IP monitoring');
checkConnection(ConnectionPolicy::customIpLimit(['national_net_status' => 'on_national_net'] + $panel()) === 0,
    'Custom limits are not advertised for inventory-only orders');

$quotePanel = $panel() + [
    'mainvolume' => '{"f":1}', 'maxvolume' => '{"f":20}', 'maintime' => '{"f":1}', 'maxtime' => '{"f":30}',
    'customvolume' => '{"f":1}', 'pricecustomvolume' => '{"f":1000}', 'pricecustomtime' => '{"f":1000}',
];
$purchase = new PurchaseHandler(['id' => '10', 'agent' => 'f'], []);
$product = (new ReflectionMethod(PurchaseHandler::class, 'buildCustomProduct'))->invoke($purchase, $quotePanel, ['traffic_gb' => 3, 'time_days' => 7]);
checkConnection($product['ip_limit'] === 2 && $product['price_product'] === 10000.0,
    'The mini app resolves a custom plan and its limit together without affecting price');
ServiceProductIdentity::recordPurchase('a', ['code_product' => 'customvolume']);
checkConnection(PlanLabel::isCustom(['name_product' => 'A customized label',
    'pricing_snapshot' => $pdo->query("SELECT pricing_snapshot FROM invoice WHERE id_invoice='a'")->fetchColumn()]),
    'A delayed purchase recognizes custom plans by their durable product identity');
$save(['custom_limit' => '5']);
$provider = new FixtureConnectionProvisioning();
Purchase::provisionWalletPurchase($provider, $panel(), $product, 'first', [], false);
checkConnection(ConnectionPolicy::customIpLimit($panel()) === 5 && $provider->payload['ip_limit'] === 2,
    'Provisioning uses the frozen order limit even after the position limit changes');
Purchase::provisionWalletPurchase($provider, $panel(), ['code_product' => 'stock-plan'], 'first', [], false);
checkConnection(!isset($provider->payload['ip_limit']), 'Fixed plans retain their normal provider settings');

FixtureConnectionCron::$directory = sys_get_temp_dir() . '/faoxima-ip-' . bin2hex(random_bytes(6));
mkdir(FixtureConnectionCron::$directory, 0700);
$GLOBALS['connectionMessages'] = [];
try {
    $notifier = new IpLimitNotifier($pdo);
    checkConnection(Schedules::rx_cron_job_work_available('ip_block_notify', $pdo) === true, 'An opted-in panel is scheduled');
    $first = &FixtureConnectionInsights::$ips['first'];
    $first = ['192.0.2.1', '2001:0db8:0:0:0:0:0:1'];
    FixtureConnectionInsights::$ips['second'] = ['198.51.100.1'];
    $notifier->run();
    checkConnection(FixtureConnectionInsights::$requests === 1 && $GLOBALS['connectionMessages'] === [],
        'One access-insights request serves both customers, and legacy data bootstraps silently');
    $first = ['2001:db8::1', '192.0.2.1', '192.0.2.1'];
    $notifier->run();
    checkConnection($GLOBALS['connectionMessages'] === [], 'Reordering, IPv6 spelling and duplicate addresses do not create an alert');

    $first = ['192.0.2.2', '2001:db8::1'];
    $notifier->run();
    checkConnection(count($GLOBALS['connectionMessages']) === 1 && $GLOBALS['connectionMessages'][0][0] === '10'
        && str_contains($GLOBALS['connectionMessages'][0][1], '<code>a</code>')
        && !str_contains($GLOBALS['connectionMessages'][0][1], '192.0.2.'), 'The summary reports a replacement without exposing an IP');
    $first = ['192.0.2.3', '2001:db8::1'];
    $notifier->run();
    checkConnection(count($GLOBALS['connectionMessages']) === 1, 'An immediate second change is throttled');

    $save(['mode' => 'off']);
    $requests = FixtureConnectionInsights::$requests;
    $first = ['192.0.2.4', '2001:db8::1'];
    $notifier->run();
    checkConnection(FixtureConnectionInsights::$requests === $requests && $panel()['ip_limit_guard'] === 'onipguard',
        'Muting skips polling and preserves the location guard');
    checkConnection(Schedules::rx_cron_job_work_available('ip_block_notify', $pdo) === false, 'Muted panels do not create cron work');
    $save(['mode' => 'details', 'cooldown' => '0']);
    $notifier->run();
    checkConnection(count($GLOBALS['connectionMessages']) === 1, 'Re-enabling alerts does not replay a missed event');

    FixtureConnectionInsights::$available = false;
    $notifier->run();
    FixtureConnectionInsights::$available = true;
    $first = ['192.0.2.5', '2001:db8::1'];
    $notifier->run();
    checkConnection(count($GLOBALS['connectionMessages']) === 2 && str_contains($GLOBALS['connectionMessages'][1][1], '192.0.2.4'),
        'A provider error preserves the baseline and a later replacement includes the previous IP in detailed mode');
    $save(['guard' => 'offipguard']);
    $requests = FixtureConnectionInsights::$requests;
    $notifier->run();
    checkConnection(FixtureConnectionInsights::$requests === $requests && ConnectionPolicy::customIpLimit($panel()) === 5,
        'Turning off monitoring leaves actual provisioning limits in place');
} finally {
    $cursor = FixtureConnectionCron::$directory . '/ip_block_notify.cursor';
    if (is_file($cursor)) {
        unlink($cursor);
    }
    rmdir(FixtureConnectionCron::$directory);
}

echo "Provider connection settings, custom order limits, frozen provisioning, and notification delivery passed.\n";
