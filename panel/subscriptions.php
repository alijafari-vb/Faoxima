<?php

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Pages\SubscriptionFollowups;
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
$followupOnly = $input($filterInput, 'followup') === '1';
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
$filters = ['owner' => $owner, 'status' => $status, 'panel' => $location, 'online' => $online ? '1' : '', 'sort' => $sort === 'recent:d' ? '' : $sort, 'product' => $product, 'max_days' => $maxDays, 'max_gb' => $maxGb, 'observation' => $missing ? 'missing' : '', 'followup' => $followupOnly ? '1' : ''];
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
$renewalFields = ['days' => '', 'policy' => 'carry_all', 'trigger' => 'either', 'date' => ''];
if ($id !== '') {
    $invoice = strlen($id) <= 800 ? SubscriptionsPage::find($pdo, $id) : null;
    $hasOwnerScope = $input($_GET, 'owner') !== '';
    if ($invoice !== null && $hasOwnerScope && (string) $invoice['id_user'] !== $owner) {
        $invoice = null;
    }
    if ($invoice === null) {
        if (!$isPost && !$hasOwnerScope && strlen($id) <= 800) {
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
$detailTabs = [
    'overview' => ['نمای کلی', 'circle-info'],
    'operations' => ['عملیات', 'sliders'],
    'followup' => ['پیگیری', 'flag'],
    'history' => ['سوابق', 'clock'],
];
$requestedView = $input($_GET, 'detail_view');
$detailView = match ($action) {
    'add_note', 'set_followup' => 'followup',
    'preview', 'confirm', 'cancel', 'cancel_reservation' => 'operations',
    default => isset($detailTabs[$requestedView]) ? $requestedView : 'overview',
};
$detailLink = static fn (string $view, array $params = []): string => $url($detailParams + ['detail_view' => $view] + $params);
$detailUrl = $detailLink($detailView);
if ($invoice !== null) {
    $followupAvailable = SubscriptionFollowups::available($pdo);
    $followupState = $followupAvailable ? SubscriptionFollowups::latestState($pdo, $invoice) : null;
    $needsFollowup = (int) ($followupState['followup'] ?? 0) === 1;
    $noteDraft = '';
    $panelId = ServiceSearch::cachedPanelUserId($invoice);
    if ($action === 'add_note' || $action === 'set_followup') {
        $body = $input($_POST, 'body');
        $targetState = $input($_POST, 'followup_state');
        try {
            $feedback = match (true) {
                !$followupAvailable => ['error' => 'پیگیری پس از اجرای ارتقای پایگاه داده در دسترس است.'],
                $action === 'add_note' => SubscriptionFollowups::record($pdo, $invoice, $adminId, $input($_POST, 'request'), $body),
                in_array($targetState, ['0', '1'], true) => SubscriptionFollowups::record($pdo, $invoice, $adminId, $input($_POST, 'request'),
                    '', (int) $targetState, $input($_POST, 'expected')),
                default => ['error' => 'وضعیت پیگیری معتبر نیست.'],
            };
        } catch (Throwable $error) {
            error_log('[admin subscription] follow-up failed (' . $error::class . ')');
            $feedback = ['error' => 'ثبت پیگیری تأیید نشد. دوباره تلاش کنید.'];
        }
        $_SESSION['fx_subscription_feedback'] = ['id' => $id, 'messages' => $feedback];
        if ($action === 'add_note' && isset($feedback['error']) && strlen($body) <= SubscriptionFollowups::NOTE_LENGTH * 4
            && mb_check_encoding($body, 'UTF-8') && mb_strlen($body, 'UTF-8') <= SubscriptionFollowups::NOTE_LENGTH) {
            $_SESSION['fx_subscription_feedback']['draft'] = $body;
        }
        header('Location: ' . $detailUrl, true, 303);
        exit;
    }

    $sessionKey = 'fx_subscription_previews';
    if ($action === 'cancel_reservation') {
        $reservation = $input($_POST, 'reservation');
        $feedback = SubscriptionActions::cancelReservation($pdo, $id, ctype_digit($reservation) ? (int) $reservation : 0, $adminId);
        $_SESSION['fx_subscription_feedback'] = ['id' => $id, 'messages' => $feedback];
        header('Location: ' . $detailUrl, true, 303);
        exit;
    }
    if ($detailView === 'overview' || $detailView === 'operations') {
        require_once __DIR__ . '/../panels.php';
        $provider = new ManagePanel();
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
    if (isset($provider)) {
        $panel = SubscriptionsPage::panel($invoice);
        $snapshot = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
        $invoice['Status'] = $snapshot['invoice_status'] ?? $invoice['Status'];
        if ($snapshot['state'] === 'live') {
            $panelId = ServiceSearch::detailPanelUserId($pdo, $invoice, $snapshot['panel_user_id']);
        }
        $actions = SubscriptionActions::available($invoice, $panel, $snapshot);
    }
    if ($detailView === 'operations') {
        $reservations = SubscriptionsPage::reservations($pdo, $id);
    } elseif ($detailView === 'history') {
        $history = SubscriptionsPage::detailsHistory($pdo, $id);
    } elseif ($detailView === 'followup' && $followupAvailable) {
        $notesBefore = $input($_GET, 'notes_before');
        $notesBefore = preg_match('/\A[1-9][0-9]{0,19}\z/', $notesBefore) ? $notesBefore : '';
        $notes = SubscriptionFollowups::notes($pdo, $invoice, $notesBefore);
    }
    $feedback = $_SESSION['fx_subscription_feedback'] ?? [];
    if (($feedback['id'] ?? '') === $id) {
        foreach ($feedback['messages'] as $kind => $message) {
            $notices[$kind] = isset($notices[$kind]) ? $notices[$kind] . ' ' . $message : $message;
        }
        $noteDraft = $feedback['draft'] ?? '';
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
    } elseif ($detailView === 'operations') {
        $selectedAction = $input($_GET, 'operation');
    }
} elseif ($id === '') {
    $followupAvailable = SubscriptionFollowups::available($pdo);
    if ($followupOnly && !$followupAvailable) {
        $searchValid = false;
        $notices['error'] = 'فهرست پیگیری پس از اجرای ارتقای پایگاه داده در دسترس است.';
    }
    $listing = $searchValid ? SubscriptionsPage::listing($pdo, $owner, $search, $status, $location, $pageNumber, sort: $sort, online: $online,
        product: $product, maximums: $maximums, missing: $missing, followupOnly: $followupOnly, showFollowup: $followupAvailable)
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
    <link rel="stylesheet" href="css/subscriptions.css?v=7">
    <link rel="stylesheet" href="css/activity.css?v=contrast1">
    <?php if ($id !== ''): ?><link rel="stylesheet" href="css/subscription-profile.css?v=1"><?php endif; ?>
    <script src="js/theme.js?v=contrast1" defer></script>
    <script src="js/subscriptions.js?v=4" defer></script>
</head>
<body>
<section id="container">
<?php require __DIR__ . '/header.php'; ?>
<section id="main-content">
<div class="wrapper fx-subscription-admin<?= $id === '' ? '' : ' subscription-profile' ?>">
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
        <?php require __DIR__ . '/lib/subscriptions/heading.php'; ?>
    <?php endif; ?>

    <?php foreach ($notices as $kind => $message): ?>
        <div class="alert alert-<?= $kind === 'success' ? 'success' : ($kind === 'error' ? 'danger' : 'info') ?>" role="status"><?= $subscriptionEscape($message) ?></div>
    <?php endforeach; ?>

    <?php if ($id === ''): ?>
        <?php require __DIR__ . '/lib/subscriptions/list.php'; ?>
    <?php elseif ($invoice !== null): ?>
        <div class="subscription-profile-content">
            <?php if ($detailView === 'overview'): ?>
                <?php require __DIR__ . '/lib/subscriptions/detail.php'; ?>
            <?php elseif ($detailView === 'operations'): ?>
                <?php require __DIR__ . '/lib/subscriptions/actions.php'; ?>
                <?php require __DIR__ . '/lib/subscriptions/reservations.php'; ?>
            <?php elseif ($detailView === 'followup'): ?>
                <?php require __DIR__ . '/lib/subscriptions/followup.php'; ?>
            <?php else: ?>
                <?php if ($history['reservations'] !== []): ?>
                    <a class="btn btn-outline subscription-history-link" href="<?= $subscriptionEscape($detailLink('operations')) ?>#subscription-reservations"><?= Icons::icon('hourglass') ?> تمدیدهای رزروی</a>
                <?php endif; ?>
                <?php require __DIR__ . '/lib/subscriptions/history.php'; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (($invoice !== null && $detailView === 'history') || $archived !== null):
        $activityUser = (string) ($invoice['id_user'] ?? $archived['user_id']);
        $activityInvoice = $id;
        $activityPath = 'subscriptions.php';
        $activityScope = array_filter($detailParams + ['detail_view' => 'history'], static fn ($value): bool => $value !== '');
        $activityCurrentPanelId = $panelId ?? null;
        require __DIR__ . '/lib/activity/timeline.php';
    endif; ?>
</div>
</section>
</section>
</body>
</html>
