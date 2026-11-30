<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Pages\PanelEngagement;
use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelNavigation;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/jdf.php';
restore_exception_handler();

function check(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $action, string $message): void
{
    try {
        $action();
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException($message);
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MariaDB/MySQL database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET time_zone = '+03:30'");
$pdo->exec("CREATE TABLE fx_activity (user_id VARCHAR(40), occurred_at BIGINT, kind VARCHAR(40), state VARCHAR(20),
    actor_kind VARCHAR(20), actor_id VARCHAR(40), channel VARCHAR(20), source_table VARCHAR(40), source_id VARCHAR(40),
    phase VARCHAR(2), details TEXT) ENGINE=InnoDB");

$admin = ['id_admin' => '101', 'username' => 'owner', 'rule' => 'administrator',
    'password_hash' => password_hash('owner-fixture-administrator', PASSWORD_DEFAULT), 'iplogin' => null];
$staff = ['id_admin' => '102', 'username' => 'staff', 'rule' => 'support', 'password_hash' => 'fixture-hash'];

check(PanelAccess::allows($admin, 'reports.php') && !PanelAccess::allows($staff, 'reports.php')
    && PanelAccess::allows($staff, 'tickets.php', 'POST', '101', 'reply')
    && !PanelAccess::allows($staff, 'tickets.php', 'POST', '101', 'filter_delete') && !PanelAccess::allows($staff, 'user.php', 'POST'),
    'Report access and staff write access are checked independently');
check(PanelNavigation::search($staff, '101', 'گزارش') === [] && PanelNavigation::search($admin, '101', 'گزارش') !== [],
    'Navigation search follows the same permissions');
check(PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'https://panel.test', 'HTTP_HOST' => 'panel.test', 'HTTPS' => 'on'])
    && !PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'http://panel.test', 'HTTP_HOST' => 'panel.test', 'HTTPS' => 'on'])
    && !PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'https://sibling.test', 'HTTP_HOST' => 'panel.test', 'HTTP_SEC_FETCH_SITE' => 'same-site']),
    'Origin checks restrict cross-site writes, including sibling domains and mismatched scheme');
$proxied = ['HTTP_ORIGIN' => 'https://panel.test', 'HTTP_HOST' => 'backend.internal:8080'];
check(PanelAccess::sameOriginPost($proxied + ['HTTP_SEC_FETCH_SITE' => 'same-origin'])
    && PanelAccess::sameOriginPost($proxied, 'https://panel.test/')
    && !PanelAccess::sameOriginPost($proxied + ['HTTP_X_FORWARDED_HOST' => 'panel.test'])
    && !PanelAccess::sameOriginPost($proxied + ['HTTP_SEC_FETCH_SITE' => 'cross-site'], 'https://panel.test'),
    'Public origins work behind a proxy without trusting forwarded Host or allowing a cross-site POST');
check(PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'same-origin'])
    && PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'null'])
    && !PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'cross-site'])
    && !PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'https://sender.test/path', 'HTTP_SEC_FETCH_SITE' => 'same-origin']),
    'An opaque origin may proceed to the session token check while malformed and cross-site origins are denied');
check(WebAccess::allowsIp('["2001:db8::1"]', '2001:0db8:0:0:0:0:0:1', [\Faoxima\Admin\Web\Support\Csrf::class, 'fx_admin_decode_ip_entries']),
    'Equivalent IPv6 spellings match the IP policy');
$sessionDirectory = sys_get_temp_dir() . '/faoxima-test-session-' . bin2hex(random_bytes(6));
check(mkdir($sessionDirectory, 0700), 'The isolated session directory is available');
session_save_path($sessionDirectory);
check(session_start(), 'The fixture session starts successfully');
PanelAccess::authenticate($admin);
$now = (int) $_SESSION['panel_last_seen'];
check(PanelAccess::sessionValid($_SESSION, $admin, $now) && !PanelAccess::sessionValid($_SESSION, $admin, $now + 1800)
    && !PanelAccess::sessionValid($_SESSION, array_replace($admin, ['rule' => 'support']), $now)
    && !PanelAccess::sessionValid($_SESSION, array_replace($admin, ['password_hash' => 'rotated']), $now),
    'Idle expiry, role changes and password rotation revoke the existing session');
session_destroy();
rmdir($sessionDirectory);

$pdo->exec('CREATE TABLE admin (id_admin VARCHAR(30) PRIMARY KEY, username VARCHAR(70), rule VARCHAR(40),
    password_hash VARCHAR(255), iplogin VARCHAR(200)) ENGINE=InnoDB');
$pdo->prepare('INSERT INTO admin (id_admin, username, rule, password_hash, iplogin) VALUES (?, ?, ?, ?, ?)')
    ->execute(array_values($admin));
$pdo->exec("CREATE TABLE setting (Channel_Report VARCHAR(30), daywarn VARCHAR(20)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO setting VALUES ('-10012345','2')");
$pdo->exec("CREATE TABLE topicid (report VARCHAR(30) PRIMARY KEY, idreport VARCHAR(20)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO topicid VALUES ('buyreport','0')");
$pdo->exec("CREATE TABLE departman (id INT AUTO_INCREMENT PRIMARY KEY, name_departman VARCHAR(200), idsupport VARCHAR(40)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO departman (name_departman, idsupport) VALUES ('General','101')");
$sections = PanelSettings::sections();
$key = 'fixture-key';
$topicsBefore = PanelSettings::revision(PanelSettings::values($pdo, $sections['topics']), $key);
$reportBefore = PanelSettings::revision(PanelSettings::values($pdo, $sections['reporting']), $key);
check(PanelSettings::save($pdo, 'reporting', $sections['reporting'], ['Channel_Report' => '-10068745'], $reportBefore, $key, $admin) === 1,
    'The reporting destination updates transactionally');
rejects(static fn () => PanelSettings::save($pdo, 'topics', $sections['topics'], ['buyreport' => '12'], $topicsBefore, $key, $admin),
    'A topic form for the previous report group remains stale when topic IDs were already empty');
$single = PanelEngagement::rows($pdo, 'departments')[0];
rejects(static fn () => PanelEngagement::save($pdo, 'departments', [
    'id' => (string) $single['id'], 'revision' => PanelEngagement::revision($single, $key), 'action' => 'remove',
], $admin, $key, ''), 'The only ticket department is protected');
PanelEngagement::save($pdo, 'departments', [
    'id' => '', 'revision' => PanelEngagement::revision(null, $key), 'action' => 'save', 'title' => 'Billing', 'target' => '۱۰۱',
], $admin, $key, '');
check(count(PanelEngagement::rows($pdo, 'departments')) === 2
    && (int) $pdo->query("SELECT COUNT(*) FROM fx_activity WHERE source_table = 'panel_settings'")->fetchColumn() === 2,
    'The added department and its activity record are saved together');

$pdo->exec("CREATE TABLE Payment_report (id INT PRIMARY KEY, \x60time\x60 VARCHAR(60), at_updated VARCHAR(60), id_user VARCHAR(30),
    payment_Status VARCHAR(30), Payment_Method VARCHAR(50), price VARCHAR(30)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO Payment_report VALUES
       (1,'2025/03/20 23:59:58','2025/03/21 00:00:00','101','paid','cart to cart','45000'),
       (2,'2025/03/21 23:59:59',NULL,'102','Unpaid','cart to cart','66000'),
       (3,'2025/03/22 00:00:00',NULL,'103','paid','cart to cart','80000'),
       (4,'2025/03/21 12:00:00',NULL,'104','paid','add balance by admin','120000'),
       (5,'2025/03/21 10:00:00',NULL,'105','paid','زرین‌پال','20000')");
$paymentDay = ['tab' => 'payments', 'period' => 'custom', 'from' => '۱۴۰۴/۰۱/۰۱', 'to' => '2025-03-21'];
$matched = PanelReport::load($pdo, PanelReport::filters($paymentDay + ['dimension' => 'cart to cart']));
check((int) $matched['all']['quantity'] === 2 && (int) $matched['all']['net'] === 45000
    && $matched['trend'][0]['bucket'] === '2025-03-21', 'Local day includes both endpoints correctly and records receipts on settlement day');
$unpaid = PanelReport::load($pdo, PanelReport::filters($paymentDay + ['kind' => 'unpaid', 'dimension' => 'cart to cart']));
check((int) $unpaid['all']['quantity'] === 1 && (int) $unpaid['all']['net'] === 0, 'Status and method compose and unpaid amounts do not become income');
$all = PanelReport::load($pdo, PanelReport::filters($paymentDay));
check((int) $all['all']['net'] === 65000, 'Administrative wallet credit is excluded from external receipts');
rejects(static fn () => PanelReport::filters(['period' => 'custom', 'from' => '۱۴۰۴/۱۲/۳۱', 'to' => '۱۴۰۴/۱۲/۳۱']), 'Invalid Jalali dates are rejected');

echo "Admin workspace access, credential revocation, guarded settings, support departments and report totals passed.\n";
