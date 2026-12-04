<?php

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Subscriptions\ServiceSearch;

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
$filterInput = $action === 'service_lookup' ? $_POST : $_GET;
$owner = ServiceSearch::numericId($input($filterInput, 'owner')) ?? '';
$status = SubscriptionsPage::normalizeStatus($input($filterInput, 'status'));
$location = $input($filterInput, 'panel');
$location = strlen($location) <= 200 ? $location : '';
$online = $input($filterInput, 'online') === '1';
$missing = !$online && $input($filterInput, 'observation') === 'missing';
$product = $input($filterInput, 'product');
$product = mb_strlen($product) <= 200 ? $product : '';
$maxDays = ServiceSearch::asciiDigits($input($filterInput, 'max_days'));
$maxDays = preg_match('/^[0-9]{1,4}$/D', $maxDays) ? $maxDays : '';
$maxGb = str_replace('٫', '.', ServiceSearch::asciiDigits($input($filterInput, 'max_gb')));
$maxGb = preg_match('/^[0-9]{1,5}(?:\.[0-9]{1,2})?$/D', $maxGb) ? $maxGb : '';
$maximums = [];
if ($maxDays !== '') $maximums['days_remaining'] = (int) $maxDays;
if ($maxGb !== '') $maximums['remaining_bytes'] = (int) round((float) $maxGb * 1024 ** 3);
$sort = $input($filterInput, 'sort');
$sort = isset(SubscriptionsPage::SORTS[$sort]) ? $sort : 'recent:d';
if ($online && !in_array($status, ['', 'active', 'sendedwarn'], true)) {
    $status = '';
}
$filters = ['owner' => $owner, 'status' => $status, 'panel' => $location, 'online' => $online ? '1' : '', 'sort' => $sort === 'recent:d' ? '' : $sort, 'product' => $product, 'max_days' => $maxDays, 'max_gb' => $maxGb, 'observation' => $missing ? 'missing' : ''];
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
    } elseif (($lookup = $input($_POST, 'lookup')) !== '') {
        $filters['lookup'] = $lookup;
    }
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
$archived = null;
$preview = null;
$previewError = '';
$amount = $reason = $selectedAction = '';
$renewalFields = ['days' => '', 'policy' => 'carry_all', 'trigger' => 'either', 'date' => '', 'expiry_date' => ''];
if ($id !== '') {
    $invoice = strlen($id) <= 800 ? SubscriptionsPage::find($pdo, $id) : null;
    if ($invoice !== null && $owner !== '' && (string) $invoice['id_user'] !== $owner) {
        $invoice = null;
    }
    if ($invoice === null) {
        if (!$isPost && $owner === '' && strlen($id) <= 800) {
            $archived = \Faoxima\Admin\Activity\ActivityHistory::archive($pdo, $id);
        }
        if ($archived === null) {
            http_response_code(404);
            $notices['error'] = 'برای این شمارهٔ سفارش، اشتراکی در فهرست مدیریت پیدا نشد.';
        }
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
    $sessionKey = 'fx_subscription_previews';
    if ($action === 'cancel_reservation') {
        $reservation = $input($_POST, 'reservation');
        $feedback = SubscriptionActions::cancelReservation($pdo, $id, ctype_digit($reservation) ? (int) $reservation : 0, $adminId);
        $_SESSION['fx_subscription_feedback'] = ['id' => $id, 'messages' => $feedback];
        header('Location: ' . $detailUrl, true, 303);
        exit;
    }
    if ($action === 'confirm' || $action === 'cancel') {
        $token = $input($_POST, 'preview');
        $saved = $_SESSION[$sessionKey][$token] ?? [];
        if ($token !== '' && ($saved['identity']['id'] ?? '') === $id && ($saved['admin'] ?? '') === $adminId) {
            unset($_SESSION[$sessionKey][$token]);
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
    $invoice['Status'] = $snapshot['invoice_status'] ?? $invoice['Status'];
    $panelId = $snapshot['state'] === 'live'
        ? ServiceSearch::detailPanelUserId($pdo, $invoice, $snapshot['panel_user_id'])
        : ServiceSearch::cachedPanelUserId($invoice);
    $actions = SubscriptionActions::available($invoice, $panel, $snapshot);
    $history = SubscriptionsPage::detailsHistory($pdo, $id);
    require __DIR__ . '/lib/subscriptions/workspace-request.php';
    $feedback = $_SESSION['fx_subscription_feedback'] ?? [];
    if (($feedback['id'] ?? '') === $id) {
        foreach ($feedback['messages'] as $kind => $message) {
            $notices[$kind] = isset($notices[$kind]) ? $notices[$kind] . ' ' . $message : $message;
        }
        unset($_SESSION['fx_subscription_feedback']);
    }
    if ($action === 'preview') {
        $selectedAction = $input($_POST, 'operation');
        $amount = $input($_POST, 'amount');
        $reason = $input($_POST, 'reason');
        foreach ($renewalFields as $field => $default) {
            $renewalFields[$field] = $input($_POST, $field);
        }
        $preview = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $snapshot, $adminId, $selectedAction, $amount, $reason, $renewalFields);
        if (isset($preview['error'])) {
            $previewError = $preview['error'];
            $preview = null;
        } else {
            $previews = array_filter($_SESSION[$sessionKey] ?? [], static fn (array $entry): bool => $entry['expires_at'] > time());
            $previews[$preview['token']] = $preview;
            $_SESSION[$sessionKey] = array_slice($previews, -8, null, true);
        }
    }
} elseif ($id === '') {
    $listing = $searchValid ? SubscriptionsPage::listing($pdo, $owner, $search, $status, $location, $pageNumber, sort: $sort, online: $online, product: $product, maximums: $maximums, missing: $missing)
        : ['rows' => [], 'page' => 1, 'pages' => 1, 'total' => 0, 'unavailable' => 0];
    $panels = $pdo->query('SELECT DISTINCT name_panel FROM marzban_panel ORDER BY name_panel')->fetchAll(PDO::FETCH_COLUMN);
    if ($listing['rows']) {
        $batchScope = bin2hex(random_bytes(12));
        $batchScopes = array_filter($_SESSION['subscription_batch_scopes'] ?? [], static fn (array $scope): bool => $scope['expires'] >= time());
        $batchScopes[$batchScope] = ['expires' => time() + 1800, 'admin' => $adminId, 'back' => $listUrl,
            'ids' => array_map('strval', array_column($listing['rows'], 'id_invoice'))];
        $_SESSION['subscription_batch_scopes'] = array_slice($batchScopes, -12, null, true);
    }
}

$date = static fn (int $time): string => $time > 0 ? jdate('Y/m/d H:i', $time) : '—';
$subscriptionNum = static fn (int|string $number): string => Pagination::fx_persian_num($number);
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
$traffic = static fn (int $bytes): string => $bytes === 0 ? 'نامحدود' : \Faoxima\Services\Subscriptions\SubscriptionTable::formatTraffic($bytes);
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
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/subscriptions.css?v=6">
    <link rel="stylesheet" href="css/activity.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
    <link rel="stylesheet" href="css/subscription-detail.css?v=5">
    <script src="js/subscriptions.js?v=8" defer></script>
</head>
<body>
<section id="container">
<?php require __DIR__ . '/header.php'; ?>
<section id="main-content">
<div class="wrapper fx-subscription-admin<?= $invoice !== null ? ' fx-subscription-detail' : '' ?>">
    <?php if ($id === ''): ?>
        <div class="subscription-heading">
            <div class="subscription-heading__identity">
                <span class="subscription-icon"><?= Icons::icon('list') ?></span>
                <div>
                    <h1><?= $owner === '' ? 'مدیریت اشتراک‌ها' : 'اشتراک‌های کاربر' ?></h1>
                    <?php if ($owner !== ''): ?>
                        <a class="text-link" href="user.php?id=<?= $subscriptionEscape($owner) ?>">پروفایل کاربر <bdi><?= $subscriptionEscape($owner) ?></bdi></a>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($owner !== ''): ?><a class="btn btn-outline" href="subscriptions.php">نمایش همهٔ اشتراک‌ها</a><?php endif; ?>
        </div>
    <?php else: ?>
        <nav class="subscription-crumb" aria-label="مسیر صفحه">
            <a href="<?= $subscriptionEscape($listUrl) ?>"><?= Icons::icon('arrow-right') ?> بازگشت به <?= $online ? 'اشتراک‌های آنلاین' : 'فهرست اشتراک‌ها' ?></a>
        </nav>
        <div class="subscription-heading">
            <div class="subscription-heading__identity">
                <span class="subscription-icon"><?= Icons::icon('package') ?></span>
                <div><span class="subscription-eyebrow"><?= $archived !== null ? 'سابقهٔ اشتراک بایگانی‌شده' : 'جزئیات اشتراک' ?></span>
                    <h1><bdi><?= $subscriptionEscape($invoice['username'] ?? $id) ?></bdi></h1>
                    <?php if ($invoice !== null): ?><div class="subscription-hero-meta"><span>سفارش <bdi><?= $subscriptionEscape($id) ?></bdi></span><span><?= $subscriptionEscape($invoice['Service_location']) ?></span><span class="subscription-status" data-tone="<?= SubscriptionsPage::statusTone($invoice['Status']) ?>"><?= $subscriptionEscape($statusLabels[$invoice['Status']] ?? 'نامشخص') ?></span></div><?php endif; ?>
                </div>
            </div>
            <?php if ($invoice !== null): ?>
                <div class="subscription-buttons">
                    <a class="btn btn-outline" href="guides.php"><?= Icons::icon('circle-info') ?> راهنمای اتصال</a>
                    <a class="btn btn-outline" href="user.php?id=<?= $subscriptionEscape(rawurlencode($invoice['id_user'])) ?>"><?= Icons::icon('user') ?> مدیریت کاربر</a>
                    <?php if ($actions !== []): ?><a class="btn btn-primary" href="#subscription-operations"><?= Icons::icon('sliders') ?> مدیریت سرویس</a><?php endif; ?>
                    <a class="btn btn-outline subscription-refresh" href="<?= $subscriptionEscape($detailUrl) ?>"><?= Icons::icon('refresh') ?> بررسی دوباره</a>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($invoice !== null): ?>
            <nav class="fx-workspace-links" aria-label="بخش‌های اشتراک">
                <a href="#subscription-details"><?= Icons::icon('circle-info') ?> جزئیات اشتراک</a>
                <?php if ($actions !== []): ?><a href="#subscription-operations"><?= Icons::icon('sliders') ?> عملیات اشتراک</a><?php endif; ?>
                <?php if ($history['reservations'] !== []): ?><a href="#subscription-reservations"><?= Icons::icon('hourglass') ?> رزروها</a><?php endif; ?>
                <a href="#subscription-analytics"><?= Icons::icon('clock') ?> روند مصرف</a>
                <a href="#subscription-tools"><?= Icons::icon('link') ?> ابزارهای اشتراک</a>
                <a href="#subscription-diagnostics"><?= Icons::icon('server') ?> عیب‌یابی</a>
                <a href="#activity-history"><?= Icons::icon('clock') ?> سوابق فعالیت</a>
            </nav>
        <?php endif; ?>
    <?php endif; ?>

    <?php foreach ($notices as $kind => $message): ?>
        <div class="alert alert-<?= $kind === 'success' ? 'success' : ($kind === 'error' ? 'danger' : 'info') ?>" role="status"><?= $subscriptionEscape($message) ?></div>
    <?php endforeach; ?>

    <?php if ($id === ''): ?>
        <?php require __DIR__ . '/lib/subscriptions/list.php'; ?>
    <?php endif; ?>
    <?php if ($invoice !== null): ?>
        <div id="subscription-details" class="fx-workspace">
            <?php require __DIR__ . '/lib/subscriptions/detail.php'; ?>
            <?php require __DIR__ . '/lib/subscriptions/workspace.php'; ?>
            <?php require __DIR__ . '/lib/subscriptions/actions.php'; ?>
            <?php require __DIR__ . '/lib/subscriptions/tools.php'; ?>
            <?php require __DIR__ . '/lib/subscriptions/history.php'; ?>
        </div>
    <?php endif; ?>
    <?php if ($invoice !== null || $archived !== null):
        $activityUser = (string) ($invoice['id_user'] ?? $archived['user_id']);
        $activityInvoice = $id;
        $activityPath = 'subscriptions.php';
        $activityScope = array_filter($detailParams, static fn ($value): bool => $value !== '');
        $activityCurrentPanelId = $panelId ?? null;
        require __DIR__ . '/lib/activity/timeline.php';
    endif; ?>
</div>
</section>
</section>
</body>
</html>
