<?php

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Admin\Web\Support\SearchFilter;
use Faoxima\Services\Subscriptions\PlanLabel;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionTable;

require_once __DIR__ . '/../src/bootstrap.php';
Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/lib/ad_boot.php';
if (!$pdo instanceof PDO) {
    http_response_code(503);
    exit;
}
$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
$adminId = (string) $admin['id_admin'];
Csrf::fx_csrf_guard();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/../jdf.php';

$input = static fn (array $from, string $key): string => is_string($from[$key] ?? null) ? trim($from[$key]) : '';
$subscriptionEscape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = static function (array $params = []): string {
    $queryString = Pagination::fx_qs(array_filter($params, static fn ($value) => $value !== ''));
    return 'subscriptions.php' . ($queryString === '' ? '' : '?' . $queryString);
};
$statusLabels = SubscriptionsPage::statuses();
$pageNumber = max(1, (int) $input($_GET, 'p'));
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$action = $isPost ? $input($_POST, 'action') : '';
$owner = ServiceSearch::numericId($input($_GET, 'owner')) ?? '';
$status = $input($_GET, 'status');
$status = isset($statusLabels[$status]) ? $status : '';
$location = $input($_GET, 'panel');
$location = strlen($location) <= 200 ? $location : '';
$filters = ['owner' => $owner, 'status' => $status, 'panel' => $location];
$notices = [];
if ($isPost && $action === 'service_lookup') {
    $query = $input($_POST, 'q');
    if (strlen($query) > ServiceSearch::MAX_QUERY_LENGTH) {
        $_SESSION['fx_subscription_search_notice'] = 'عبارت جست‌وجو بیش از حد طولانی است.';
    } elseif (ServiceSearch::isPrivate($query)) {
        $saved = array_filter($_SESSION['fx_subscription_lookups'] ?? [], static fn (array $entry): bool => $entry['until'] > time());
        $key = bin2hex(random_bytes(12));
        $saved[$key] = ['term' => $query, 'until' => time() + 900, 'admin' => $adminId];
        $_SESSION['fx_subscription_lookups'] = array_slice($saved, -8, null, true);
        $filters['lookup'] = $key;
    } elseif ($query !== '') {
        $filters['q'] = $query;
    }
    $filters['status'] = isset($statusLabels[$input($_POST, 'status')]) ? $input($_POST, 'status') : '';
    $filters['owner'] = ServiceSearch::numericId($input($_POST, 'owner')) ?? '';
    $filters['panel'] = strlen($input($_POST, 'panel')) <= 200 ? $input($_POST, 'panel') : '';
    header('Location: ' . $url($filters), true, 303);
    exit;
}

$query = $input($_GET, 'q');
$key = $input($_GET, 'lookup');
$search = $query;
$searchValid = true;
if (!empty($_SESSION['fx_subscription_search_notice'])) {
    $notices['error'] = $_SESSION['fx_subscription_search_notice'];
    unset($_SESSION['fx_subscription_search_notice']);
}
if (ServiceSearch::isPrivate($query) || strlen($query) > ServiceSearch::MAX_QUERY_LENGTH) {
    $query = $search = '';
    $searchValid = false;
    $notices['error'] = 'عبارت جست‌وجو را از فرم همین صفحه بفرستید.';
} elseif ($key !== '') {
    $saved = $_SESSION['fx_subscription_lookups'][$key] ?? null;
    $query = '';
    if ($saved === null || $saved['until'] <= time() || ($saved['admin'] ?? '') !== $adminId) {
        $searchValid = false;
        $notices['error'] = 'جست‌وجوی قبلی منقضی شده است. دوباره جست‌وجو کنید.';
    } else {
        $search = $saved['term'];
        $filters['lookup'] = $key;
    }
} elseif ($query !== '') {
    $filters['q'] = $query;
}

$id = $input($_GET, 'id');
$invoice = null;
$preview = null;
$amount = $reason = $selectedAction = '';
if ($id !== '') {
    $invoice = strlen($id) <= 800 ? SubscriptionsPage::find($pdo, $id) : null;
    if ($invoice !== null && $owner !== '' && (string) $invoice['id_user'] !== $owner) {
        $invoice = null;
    }
    if ($invoice === null) {
        http_response_code(404);
        $notices['error'] = 'برای این شمارهٔ سفارش، اشتراکی در فهرست مدیریت پیدا نشد.';
    }
} elseif ($isPost) {
    http_response_code(400);
    exit;
}

$listUrl = $url($filters + ['p' => $pageNumber > 1 ? $pageNumber : '']);
$detailParams = $filters + ['id' => $id, 'p' => $pageNumber > 1 ? $pageNumber : ''];
$detailUrl = $url($detailParams);
if ($invoice !== null) {
    require_once __DIR__ . '/../panels.php';
    $provider = new ManagePanel();
    $panel = SubscriptionsPage::panel($invoice);
    $sessionKey = 'fx_subscription_preview';
    if ($action === 'confirm' || $action === 'cancel') {
        $saved = $_SESSION[$sessionKey] ?? [];
        $token = $input($_POST, 'preview');
        if ($token !== '' && hash_equals($saved['token'] ?? '', $token)) {
            unset($_SESSION[$sessionKey]);
            if ($action === 'cancel') {
                header('Location: ' . $detailUrl, true, 303);
                exit;
            }
            try {
                $feedback = SubscriptionActions::confirm($pdo, $provider, $id, $adminId, $saved);
            } catch (Throwable $error) {
                error_log('[admin subscription] confirmation failed (' . $error::class . ')');
                $feedback = ['error' => 'نتیجهٔ عملیات تأیید نشد. وضعیت و سوابق اشتراک را بررسی کنید.'];
            }
        } else {
            $feedback = ['error' => 'پیش‌نمایش معتبر نیست. دوباره پیش‌نمایش بگیرید.'];
        }
        $_SESSION['fx_subscription_feedback'] = ['id' => $id, 'messages' => $feedback];
        header('Location: ' . $detailUrl, true, 303);
        exit;
    }
    $snapshot = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
    $actions = SubscriptionActions::available($invoice, $panel, $snapshot);
    $history = SubscriptionsPage::detailsHistory($pdo, $id);
    $feedback = $_SESSION['fx_subscription_feedback'] ?? [];
    if (($feedback['id'] ?? '') === $id) {
        $notices += $feedback['messages'];
        unset($_SESSION['fx_subscription_feedback']);
    }
    if ($action === 'preview') {
        unset($_SESSION[$sessionKey]);
        $selectedAction = $input($_POST, 'operation');
        $amount = $input($_POST, 'amount');
        $reason = $input($_POST, 'reason');
        $preview = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $snapshot, $adminId, $selectedAction, $amount, $reason);
        if (isset($preview['error'])) {
            $notices['error'] = $preview['error'];
            $preview = null;
        } else {
            $_SESSION[$sessionKey] = $preview;
        }
    }
} elseif ($id === '') {
    $listing = $searchValid ? SubscriptionsPage::listing($pdo, $owner, $search, $status, $location, $pageNumber)
        : ['rows' => [], 'page' => 1, 'pages' => 1, 'total' => 0];
    $panels = $pdo->query('SELECT DISTINCT name_panel FROM marzban_panel ORDER BY name_panel')->fetchAll(PDO::FETCH_COLUMN);
}

$date = static fn (int $time): string => $time > 0 ? jdate('Y/m/d H:i', $time) : '—';
$liveLabels = ['active' => 'فعال', 'limited' => 'اتمام حجم', 'expired' => 'اتمام زمان', 'disabled' => 'غیرفعال',
    'on_hold' => 'در انتظار اولین اتصال', 'credit_suspended' => 'تعلیق اعتبار پنل'];
$operationLabels = [
    'verified' => 'تأیید شده', 'failed' => 'ناموفق', 'review' => 'نیازمند بررسی', 'uncertain' => 'در انتظار تأیید پنل',
    'applying' => 'در حال اجرا', 'reconciling' => 'در حال بررسی', 'manual_review' => 'نیازمند بررسی مدیر',
    'finalizing' => 'در انتظار ثبت نهایی',
    'queued' => 'در صف', 'ready' => 'آمادهٔ اجرا', 'processing' => 'در حال اجرا',
    'pending' => 'در انتظار', 'waiting' => 'در انتظار شرط اجرا', 'retry' => 'در انتظار تلاش مجدد',
    'blocked' => 'متوقف', 'cancelled' => 'لغوشده', 'applied' => 'اعمال‌شده',
];
$traffic = static fn (int $bytes): string => $bytes === 0 ? 'نامحدود' : SubscriptionTable::formatTraffic($bytes);
$expiry = static function (int $time, ?int $duration = null, bool $pending = false) use ($date): string {
    if ($pending) {
        return $duration > 0 ? 'از نخستین اتصال، ' . (string) round($duration / 86400, 2) . ' روز' : 'از نخستین اتصال';
    }
    return $time > 0 ? $date($time) : 'نامحدود';
};
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= $id === '' ? 'اشتراک‌ها' : 'جزئیات اشتراک' ?></title>
    <link rel="stylesheet" href="css/theme.css?v=identity104">
    <link rel="stylesheet" href="css/subscriptions.css?v=1">
    <script src="js/theme.js?v=dark62" defer></script>
    <script src="js/subscriptions.js?v=1" defer></script>
</head>
<body>
<section id="container">
<?php require __DIR__ . '/header.php'; ?>
<section id="main-content">
<div class="wrapper fx-subscription-admin">
    <div class="page-head">
        <div>
            <h1 class="page-head__title"><?= Icons::icon('list', 'svg-icon svg-lg') ?> <?= $id === '' ? 'اشتراک‌ها' : 'جزئیات اشتراک' ?></h1>
            <?php if ($id !== ''): ?>
                <div class="page-head__sub"><a class="text-link" href="<?= $subscriptionEscape($listUrl) ?>">بازگشت به فهرست اشتراک‌ها</a></div>
            <?php elseif ($owner !== ''): ?>
                <div class="page-head__sub"><a class="text-link" href="user.php?id=<?= $subscriptionEscape($owner) ?>">بازگشت به پروفایل <bdi><?= $subscriptionEscape($owner) ?></bdi></a></div>
            <?php endif; ?>
        </div>
        <?php if ($invoice !== null): ?>
            <a class="btn btn-outline" href="user.php?id=<?= $subscriptionEscape($invoice['id_user']) ?>">مدیریت کاربر</a>
        <?php elseif ($owner !== '' && $id === ''): ?>
            <a class="btn btn-outline" href="subscriptions.php">همهٔ اشتراک‌ها</a>
        <?php endif; ?>
    </div>

    <?php foreach ($notices as $kind => $message): ?>
        <div class="alert alert-<?= $kind === 'success' ? 'success' : ($kind === 'error' ? 'danger' : 'info') ?>" role="status"><?= $subscriptionEscape($message) ?></div>
    <?php endforeach; ?>

    <?php if ($id === ''): ?>
        <?= SearchFilter::fx_search_ui('subscriptions.php', $query, $filters, 'نام اشتراک، شناسه یا لینک اشتراک', 'q', true) ?>
        <details class="subscription-search-help">
            <summary>روش‌های جست‌وجو</summary>
            <p>برای حساب تلگرام از <bdi>@example</bdi> یا <bdi>tg:123456</bdi> و برای شمارهٔ سفارش از <bdi>order:AB123</bdi> استفاده کنید.</p>
        </details>
        <form class="subscription-filters" method="get" action="subscriptions.php">
            <?php foreach (array_intersect_key($filters, array_flip(['owner', 'q', 'lookup'])) as $name => $value): ?>
                <?php if ($value !== ''): ?><input type="hidden" name="<?= $subscriptionEscape($name) ?>" value="<?= $subscriptionEscape($value) ?>"><?php endif; ?>
            <?php endforeach; ?>
            <label>وضعیت
                <select name="status" class="form-control">
                    <option value="">همه</option>
                    <?php foreach ($statusLabels as $value => $label): ?>
                        <option value="<?= $subscriptionEscape($value) ?>" <?= $status === $value ? 'selected' : '' ?>><?= $subscriptionEscape($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>موقعیت
                <select name="panel" class="form-control">
                    <option value="">همه</option>
                    <?php foreach ($panels as $name): ?>
                        <option value="<?= $subscriptionEscape($name) ?>" <?= $name === $location ? 'selected' : '' ?>><?= $subscriptionEscape($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn btn-outline" type="submit">اعمال فیلتر</button>
        </form>
        <div class="card">
            <div class="card__head"><h2 class="card__title">فهرست اشتراک‌ها</h2></div>
            <?php if ($listing['rows'] === []): ?>
                <p class="subscription-empty"><?= $searchValid ? 'اشتراکی با این مشخصات پیدا نشد.' : 'برای دیدن نتیجه دوباره جست‌وجو کنید.' ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="app-table">
                        <thead><tr><th>نام اشتراک</th><th>شناسهٔ اشتراک</th><th>کاربر تلگرام</th><th>شماره سفارش</th><th>موقعیت</th><th>وضعیت ثبت‌شده</th></tr></thead>
                        <tbody>
                        <?php foreach ($listing['rows'] as $row): ?>
                            <tr>
                                <td><a class="text-link" href="<?= $subscriptionEscape($url($filters + ['id' => $row['id_invoice'], 'p' => $listing['page']])) ?>"><bdi><?= $subscriptionEscape($row['username']) ?></bdi></a></td>
                                <td><bdi><?= $subscriptionEscape($row['panel_user_id'] ?? ServiceSearch::cachedPanelUserId($row) ?? '—') ?></bdi></td>
                                <td><a class="text-link" href="user.php?id=<?= $subscriptionEscape(rawurlencode($row['id_user'])) ?>"><bdi><?= $subscriptionEscape(ServiceSearch::telegramUsername($row['owner_username'] ?? '') !== null ? '@' . $row['owner_username'] : $row['id_user']) ?></bdi></a></td>
                                <td><bdi><?= $subscriptionEscape($row['id_invoice']) ?></bdi></td>
                                <td><?= $subscriptionEscape($row['Service_location']) ?></td>
                                <td><span class="badge <?= $row['Status'] === 'active' ? 'badge-success' : 'badge-info' ?>"><?= $subscriptionEscape($statusLabels[$row['Status']] ?? 'نامشخص') ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?= Pagination::fx_pager_html($listing['page'], $listing['pages'], $listing['total'], count($listing['rows']), 'subscriptions.php', $filters) ?>
    <?php elseif ($invoice !== null): ?>
        <div class="subscription-grid">
            <article class="card">
                <div class="card__head"><h2 class="card__title">اطلاعات اشتراک</h2></div>
                <dl class="subscription-data">
                    <div><dt>نام اشتراک</dt><dd><bdi><?= $subscriptionEscape($invoice['username']) ?></bdi></dd></div>
                    <div><dt>شناسهٔ اشتراک</dt><dd><bdi><?= $subscriptionEscape(($snapshot['state'] === 'live' ? ServiceSearch::detailPanelUserId($pdo, $invoice, $snapshot['panel_user_id']) : ServiceSearch::cachedPanelUserId($invoice)) ?? '—') ?></bdi></dd></div>
                    <div><dt>شماره سفارش</dt><dd><a class="text-link" href="invoice.php?q=<?= $subscriptionEscape(rawurlencode('order:' . $id)) ?>"><bdi><?= $subscriptionEscape($id) ?></bdi></a></dd></div>
                    <div><dt>شناسهٔ تلگرام کاربر</dt><dd><a class="text-link" href="user.php?id=<?= $subscriptionEscape(rawurlencode($invoice['id_user'])) ?>"><bdi><?= $subscriptionEscape($invoice['id_user']) ?></bdi></a></dd></div>
                    <div><dt>موقعیت</dt><dd><?= $subscriptionEscape($invoice['Service_location']) ?></dd></div>
                    <div><dt>نام پلن</dt><dd><?= PlanLabel::escapedDisplay($invoice) ?></dd></div>
                    <div><dt>وضعیت ثبت‌شده</dt><dd><?= $subscriptionEscape($statusLabels[$invoice['Status']] ?? 'نامشخص') ?></dd></div>
                </dl>
            </article>
            <article class="card">
                <div class="card__head"><h2 class="card__title">وضعیت زندهٔ پنل</h2></div>
                <?php if ($snapshot['state'] === 'live'): ?>
                    <?php $onlineAt = ctype_digit($snapshot['online_at']) ? (int) $snapshot['online_at'] : (int) strtotime($snapshot['online_at']); ?>
                    <dl class="subscription-data">
                        <div><dt>وضعیت</dt><dd><?= $subscriptionEscape($liveLabels[$snapshot['status']] ?? 'نامشخص') ?></dd></div>
                        <div><dt>حجم کل</dt><dd><bdi><?= $subscriptionEscape($traffic($snapshot['data_limit'])) ?></bdi></dd></div>
                        <div><dt>حجم مصرف‌شده</dt><dd><bdi><?= $subscriptionEscape(SubscriptionTable::formatTraffic($snapshot['used_traffic'])) ?></bdi></dd></div>
                        <div><dt>حجم باقی‌مانده</dt><dd><bdi><?= $subscriptionEscape($snapshot['data_limit'] === 0 ? 'نامحدود' : SubscriptionTable::formatTraffic(max(0, $snapshot['data_limit'] - $snapshot['used_traffic']))) ?></bdi></dd></div>
                        <div><dt>انقضا</dt><dd><?= $subscriptionEscape($expiry($snapshot['expire'], $snapshot['pending_duration'], $snapshot['pending'])) ?></dd></div>
                        <div><dt>آخرین اتصال</dt><dd><bdi><?= $subscriptionEscape($date($onlineAt)) ?></bdi></dd></div>
                        <div><dt>آخرین بررسی</dt><dd><bdi><?= $subscriptionEscape($date($snapshot['checked_at'])) ?></bdi></dd></div>
                    </dl>
                    <?php if ($snapshot['link'] !== ''): ?>
                        <label class="subscription-link">لینک اشتراک
                            <span><input id="subscription-url" class="form-control" type="text" dir="ltr" readonly value="<?= $subscriptionEscape($snapshot['link']) ?>"><button type="button" class="btn btn-outline" data-copy-subscription>کپی</button></span>
                        </label>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="subscription-empty"><?= $subscriptionEscape(match ($snapshot['state']) {
                        'missing' => 'پنل در دسترس است، اما این اشتراک را پیدا نکرد.',
                        'ambiguous' => 'بیش از یک سفارش به همین نام در این پنل متصل است. هویت اشتراک باید بررسی شود.',
                        'unsupported' => 'این نوع اشتراک جزئیات زنده در پنل وب ندارد.',
                        default => 'وضعیت زنده از پنل دریافت نشد. اتصال پنل را بررسی کنید.',
                    }) ?></p>
                <?php endif; ?>
            </article>
        </div>
        <?php require __DIR__ . '/lib/subscriptions/actions.php'; ?>
        <?php require __DIR__ . '/lib/subscriptions/history.php'; ?>
    <?php endif; ?>
</div>
</section>
</section>
</body>
</html>
