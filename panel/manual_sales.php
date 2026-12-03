<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Telegram\Support\InfoCardRenderer;
use Faoxima\Telegram\Support\QrAndKeys;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
$adminId = (string) $admin['id_admin'];
header('Referrer-Policy: no-referrer');
require_once dirname(__DIR__) . '/jdf.php';

$tabs = ['subscriptions' => 'اشتراک‌های دستی', 'orders' => 'سفارش‌های دستی', 'sale' => 'فروش دستی', 'renew' => 'تمدید دستی'];
$tabIcons = ['subscriptions' => '📦', 'orders' => '📋', 'sale' => '🆕', 'renew' => '🔄'];
$filterIcons = ['paid' => '✅', 'unpaid' => '❌', 'renew' => '🔄', 'sale' => '🆕', 'review' => '🧰'];
$input = static fn (array $source, string $key): string => is_string($source[$key] ?? null) ? trim($source[$key]) : '';
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$number = static fn ($value): string => Pagination::fx_persian_num(number_format((int) $value));
$date = static fn ($ts): string => $ts ? jdate('Y/m/d H:i', (int) $ts) : '—';
$url = static fn (array $args = []): string => 'manual_sales.php' . ($args ? '?' . http_build_query($args) : '');
$go = static function (array $args = []) use ($url): never {
    header('Location: ' . $url($args), true, 303);
    exit;
};
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$provider = static function (): ManagePanel {
    require_once dirname(__DIR__) . '/panels.php';
    return new ManagePanel();
};
$tab = $input($_GET, 'tab');
$tab = isset($tabs[$tab]) ? $tab : 'subscriptions';
$sort = $input($_GET, 'sort');
$hasOrderTable = $tab === 'orders' || ($tab === 'subscriptions' && $input($_GET, 'subscription') !== '');
$sort = in_array($sort, $hasOrderTable ? ManualSales::ORDER_SORTS : ManualSales::SORTS, true) ? $sort : 'recent';
$filter = $input($_GET, 'status');
$filter = isset(ManualSales::FILTERS[$filter]) ? $filter : 'all';
$page = min(9999, max(0, (int) $input($_GET, 'page')));
$eventPage = min(9999, max(0, (int) $input($_GET, 'events')));
$orderId = $input($_GET, 'order');
$subId = $input($_GET, 'subscription');
$lookupKey = $input($_GET, 'lookup');
$previewKey = $input($_GET, 'preview');
$editKey = $input($_GET, 'edit');
$remove = $input($_GET, 'remove');
$ready = ManualSales::available($pdo);
$notice = $_SESSION['fx_manual_notice'] ?? null;
unset($_SESSION['fx_manual_notice']);
$error = '';
$rows = $events = $panels = [];
$orderHref = [];
$order = $sub = $preview = $selected = $live = $qr = $editDraft = null;
$showDelivery = false;
$term = '';
$debtOnly = $input($_GET, 'debt') === '1';

try {
    if (!$ready) {
        throw new InvalidArgumentException('برای فعال شدن این بخش، دستور نصب جدول‌های فروش دستی مدیریت را اجرا کنید.');
    }
    $active = static function (array $entries) use ($adminId): array {
        return array_filter($entries, static fn (array $entry): bool => $entry['until'] > time() && $entry['admin'] === $adminId);
    };
    $lookups = $active($_SESSION['fx_manual_lookups'] ?? []);
    $previews = $active($_SESSION['fx_manual_previews'] ?? []);
    if ($lookupKey !== '') {
        $lookup = $lookups[$lookupKey] ?? null;
        if (!$lookup || $lookup['tab'] !== $tab) {
            throw new InvalidArgumentException('جست‌وجو منقضی شده است. دوباره جست‌وجو کنید.');
        }
        $term = $lookup['term'];
    }
    if ($previewKey !== '') {
        $preview = $previews[$previewKey]['draft'] ?? null;
        if (!$preview) {
            throw new InvalidArgumentException('پیش‌نمایش منقضی شده است. فرم را دوباره تکمیل کنید.');
        }
    }
    if ($editKey !== '') {
        $editDraft = $previews[$editKey]['draft'] ?? null;
    }
    if ($orderId !== '') {
        $order = ManualSales::validId($orderId) ? ManualSales::find($pdo, $orderId) : null;
        if (!$order) {
            throw new InvalidArgumentException('سفارش دستی پیدا نشد.');
        }
        $subId = $order['subscription_id'];
        $fromSubscription = $input($_GET, 'from') === 'sub';
        $orderHref = array_filter(['order' => $order['id'], 'tab' => $fromSubscription ? 'subscriptions' : 'orders',
            'subscription' => $fromSubscription ? $subId : '', 'from' => $fromSubscription ? 'sub' : '',
            'lookup' => $lookupKey, 'sort' => $sort, 'status' => $filter, 'page' => $page]);
        $tab = 'orders';
    }
    if ($subId !== '') {
        $sub = ManualSales::validId($subId) ? ManualSales::subscription($pdo, $subId) : null;
        if (!$sub) {
            throw new InvalidArgumentException('اشتراک دستی پیدا نشد.');
        }
    }
    if ($isPost) {
        $action = $input($_POST, '_action');
        if ($action === 'lookup') {
            $term = $input($_POST, 'q');
            if ($term === '' || strlen($term) > 4000) {
                throw new InvalidArgumentException('عبارت جست‌وجو معتبر نیست.');
            }
            $key = bin2hex(random_bytes(12));
            $lookups[$key] = ['term' => $term, 'tab' => $tab, 'admin' => $adminId, 'until' => time() + 1200];
            $_SESSION['fx_manual_lookups'] = array_slice($lookups, -8, null, true);
            $go(array_filter(['tab' => $tab, 'lookup' => $key, 'status' => $filter, 'sort' => $sort, 'debt' => $debtOnly ? '1' : '']));
        }
        if ($action === 'prepare') {
            $volume = ManualSales::number($input($_POST, 'volume'), 1, 100000);
            $days = ManualSales::number($input($_POST, 'days'), 1, 3650);
            $price = ManualSales::number($input($_POST, 'price'), 0, ManualSales::MAX_PRICE);
            $paid = $input($_POST, 'paid');
            if ($volume === null || $days === null || $price === null || !in_array($paid, ['yes', 'no'], true)) {
                throw new InvalidArgumentException('حجم، مدت، مبلغ و وضعیت پرداخت را کامل کنید.');
            }
            $draft = ['id' => bin2hex(random_bytes(8)), 'volume' => $volume, 'days' => $days, 'price' => $price, 'paid' => $price === 0 || $paid === 'yes'];
            if ($tab === 'renew') {
                $option = $sub === null ? ($lookups[$lookupKey]['options'][$input($_GET, 'target')] ?? null)
                    : ['key' => $sub['id'], 'username' => $sub['username'], 'panel' => $sub['panel_name']];
                if (!$option) {
                    throw new InvalidArgumentException('اشتراک را دوباره از نتایج جست‌وجو انتخاب کنید.');
                }
                $draft += ['target' => $option['key'], 'username' => $option['username'], 'panel_name' => $option['panel']];
            } elseif ($tab === 'sale') {
                $panels = array_column(ManualSaleProvisioning::panels($pdo), null, 'code_panel');
                $panel = $panels[$input($_POST, 'panel')] ?? null;
                $name = ManualSales::username($input($_POST, 'username'));
                if (!$panel || $name === null) {
                    throw new InvalidArgumentException('موقعیت معتبر و نام انگلیسی ۳ تا ۳۲ نویسه‌ای لازم است.');
                }
                $draft += ['username' => $name, 'panel' => $panel['code_panel'], 'panel_name' => $panel['name_panel']];
            } else {
                throw new InvalidArgumentException('فرم ثبت سفارش معتبر نیست.');
            }
            $key = bin2hex(random_bytes(12));
            $previews[$key] = ['draft' => $draft, 'admin' => $adminId, 'until' => time() + 600,
                'return' => array_filter(['tab' => $tab, 'subscription' => $sub['id'] ?? '',
                    'lookup' => $lookupKey, 'target' => $input($_GET, 'target')])];
            $_SESSION['fx_manual_previews'] = array_slice($previews, -6, null, true);
            $go(['tab' => $tab, 'preview' => $key]);
        }
        if ($action === 'submit' && $preview !== null) {
            $placed = ManualSaleProvisioning::submit($pdo, $provider(), $adminId, $preview);
            unset($_SESSION['fx_manual_previews'][$previewKey]);
            if ($placed['state'] === 'delivered') {
                $_SESSION['fx_manual_notice'] = 'سفارش ثبت و تحویل شد.';
            }
            $go(['order' => $placed['id'], 'delivery' => '1']);
        }
        if ($order !== null && $action === 'verify') {
            $verified = ManualSaleProvisioning::verify($pdo, $provider(), $order['id']);
            if ($verified['state'] === 'delivered') {
                $_SESSION['fx_manual_notice'] = 'تحویل سفارش تأیید شد.';
            }
            $go(['delivery' => '1'] + $orderHref);
        }
        if ($order !== null && $action === 'delete_order' && $remove === 'order') {
            $revision = ManualSales::number($input($_POST, 'revision'), 0, 4294967295);
            if ($revision === null) {
                throw new InvalidArgumentException('نسخهٔ سند معتبر نیست.');
            }
            ManualSales::deleteOrder($pdo, $order['id'], $revision);
            $_SESSION['fx_manual_notice'] = 'سفارش و اثر مالی آن از دفتر دستی حذف شد.';
            $go(array_diff_key($orderHref, array_flip(['order', 'from'])));
        }
        if ($order === null && $sub !== null && $action === 'delete_subscription' && in_array($remove, ['ledger', 'full'], true)) {
            ManualSaleProvisioning::deleteSubscription($pdo, $sub['id'], $remove === 'full' ? $provider() : null);
            $_SESSION['fx_manual_notice'] = $remove === 'full'
                ? 'حذف اشتراک از پنل و دفتر دستی تأیید شد.' : 'اشتراک و ماندهٔ آن از دفتر دستی حذف شد.';
            $go(['tab' => 'subscriptions']);
        }
        if ($order !== null && in_array($action, ['payment', 'amount'], true)) {
            $revision = ManualSales::number($input($_POST, 'revision'), 0, 4294967295);
            $reason = $input($_POST, 'reason');
            if ($revision === null) {
                throw new InvalidArgumentException('نسخهٔ سند معتبر نیست.');
            }
            if ($action === 'amount') {
                $amount = ManualSales::number($input($_POST, 'amount'), 0, ManualSales::MAX_PRICE);
                if ($amount === null) {
                    throw new InvalidArgumentException('مبلغ جدید معتبر نیست.');
                }
                ManualSales::changeAmount($pdo, $order['id'], $adminId, $revision, $amount, $reason);
            } else {
                $paid = $input($_POST, 'state');
                if (!in_array($paid, ['paid', 'unpaid'], true)) {
                    throw new InvalidArgumentException('وضعیت پرداخت معتبر نیست.');
                }
                ManualSales::changePayment($pdo, $order['id'], $adminId, $revision, $paid === 'paid', $reason);
            }
            $_SESSION['fx_manual_notice'] = 'سند مالی به‌روزرسانی شد.';
            $go($orderHref);
        }
        throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    error_log('[manual management] Web ' . $exception::class . ' ' . $exception->getCode());
    $error = 'درخواست کامل نشد. وضعیت سفارش را در فهرست بررسی کنید.';
}

try {
    if ($ready) {
        if ($order !== null) {
            $events = ManualSales::history($pdo, $order['id'], $eventPage);
        } elseif ($tab === 'subscriptions' && $sub !== null) {
            $live = ManualSaleProvisioning::live($pdo, $provider(), $sub);
            $rows = ManualSales::listing($pdo, 'all', $page, subscription: $sub['id'], sort: $sort);
        } elseif ($tab === 'subscriptions') {
            $rows = ManualSaleProvisioning::overview($pdo, $term, $sort, $page, $debtOnly);
        } elseif ($tab === 'orders') {
            $rows = ManualSales::listing($pdo, $filter, $page, $term, $sub['id'] ?? '', $sort);
        } elseif ($tab === 'sale') {
            $panels = ManualSaleProvisioning::panels($pdo);
        } elseif ($tab === 'renew') {
            if ($sub !== null) {
                $selected = ['username' => $sub['username'], 'panel' => $sub['panel_name']];
            } elseif ($term !== '') {
                $selected = $lookups[$lookupKey]['options'][$input($_GET, 'target')] ?? null;
                if ($selected === null) {
                    $candidates = ManualSaleProvisioning::renewalCandidates($pdo, $term, $page);
                    $options = [];
                    foreach (array_slice($candidates, 0, 8) as $candidate) {
                        $options[substr(hash('sha256', $candidate['key']), 0, 20)] = $candidate;
                    }
                    $lookups[$lookupKey]['options'] = ($lookups[$lookupKey]['options'] ?? []) + $options;
                    $lookups[$lookupKey]['options'] = array_slice($lookups[$lookupKey]['options'], -80, null, true);
                    $_SESSION['fx_manual_lookups'] = $lookups;
                    $rows = $candidates;
                }
            }
        }
    }
    $showDelivery = $order !== null && $order['state'] === 'delivered' && $input($_GET, 'delivery') === '1';
    $link = $order !== null && $order['state'] !== 'delivered' ? null : ($live['link'] ?? $sub['link'] ?? null);
    if ($showDelivery && $link !== null && !InfoCardRenderer::isQrDisabled()) {
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        $qr = QrAndKeys::createqrcode($link, margin: 100)?->getDataUri();
    }
} catch (Throwable $exception) {
    error_log('[manual management] Read ' . $exception::class . ' ' . $exception->getCode());
    $error = $error ?: 'نمایش بخشی از اطلاعات ممکن نشد. دوباره تلاش کنید.';
}
$args = array_filter(['tab' => $tab, 'lookup' => $lookupKey, 'sort' => $sort, 'status' => $filter, 'debt' => $debtOnly ? '1' : '',
    'subscription' => $sub['id'] ?? '', 'target' => $input($_GET, 'target')]);
$subscriptionHref = $sub === null ? [] : ['subscription' => $sub['id'], 'tab' => 'subscriptions',
    'from_order' => $input($_GET, 'from_order')];
$previous = match (true) {
    $preview !== null => $url(['edit' => $previewKey] + ($previews[$previewKey]['return'] ?? ['tab' => $tab])),
    $remove === 'order' && $order !== null => $url($orderHref),
    in_array($remove, ['ledger', 'full'], true) && $sub !== null => $url(['remove' => 'choose'] + $subscriptionHref),
    $remove === 'choose' && $sub !== null => $url($subscriptionHref),
    $order !== null && $showDelivery => $url($orderHref),
    $order !== null && $input($_GET, 'from') === 'sub' => $url(array_diff_key($orderHref, array_flip(['order', 'from']))),
    $order !== null => $url(['tab' => 'orders', 'status' => $filter, 'lookup' => $lookupKey, 'sort' => $sort, 'page' => $page]),
    $tab === 'renew' && $sub !== null => $url($subscriptionHref),
    $tab === 'renew' && $selected !== null => $url(['tab' => 'renew', 'lookup' => $lookupKey, 'page' => $page]),
    $sub !== null && ManualSales::validId($input($_GET, 'from_order')) => $url(['order' => $input($_GET, 'from_order')]),
    $sub !== null => $url(['tab' => 'subscriptions', 'lookup' => $lookupKey, 'sort' => $sort, 'page' => $page]),
    $tab !== 'subscriptions' || $args['sort'] !== 'recent' || $lookupKey !== '' || $debtOnly || $page > 0 => $url(['tab' => $tab === 'orders' && ($filter !== 'all' || $sort !== 'recent' || $lookupKey !== '') ? 'orders' : 'subscriptions']),
    default => 'index.php',
};
$sortHeading = static function (string $label, string $main, string $other) use ($sort, $url, $args, $escape): string {
    $selected = in_array($sort, [$main, $other], true);
    $descending = in_array($sort, ['name_desc', 'quota_desc', 'debt', 'amount', 'status_desc'], true);
    $direction = $selected ? ($descending ? 'descending' : 'ascending') : 'none';
    $arrow = $selected ? ($descending ? ' ↓' : ' ↑') : '';
    return '<th scope="col" aria-sort="' . $direction . '"><a href="'
        . $escape($url(['sort' => $sort === $main ? $other : $main] + $args)) . '">' . $label . $arrow . '</a></th>';
};
$formValue = static fn (string $key): string => $input($_POST, $key) !== '' ? $input($_POST, $key)
    : (string) ($editDraft[$key] ?? '');
$csrf = Csrf::fx_csrf_field();
$formatState = static fn (array $row): string => $row['state'] !== 'delivered' ? 'review' : ($row['paid_at'] === null ? 'due' : 'paid');
$formatKind = static fn (array $row): string => $row['order_kind'] === 'renew' ? 'تمدید دستی' : 'فروش دستی';
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>فروش دستی مدیریت | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=workspace1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=1">
    <link rel="stylesheet" href="css/manual-sales.css?v=1">
    <script src="js/theme.js?v=workspace1" defer></script>
    <script src="js/subscriptions.js?v=1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw ms-workspace">
    <header class="aw-hero">
        <div class="aw-hero__identity"><span class="aw-hero__mark"><?= Icons::icon('cart-check') ?></span>
            <div><h1>فروش دستی مدیریت</h1><p>صدور، تمدید و پیگیری ماندهٔ پرداخت هر اشتراک</p></div></div>
        <div class="aw-filter__actions">
            <a class="btn btn-outline" href="<?= $escape($previous) ?>">↩️ بازگشت</a>
            <a class="btn btn-outline" href="reports.php?tab=manual_sales">📊 گزارش فروش دستی</a>
        </div>
    </header>
    <nav class="aw-tabs" aria-label="بخش‌های فروش دستی مدیریت">
        <?php foreach ($tabs as $key => $label): ?>
        <a href="<?= $escape($url(['tab' => $key])) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= $tabIcons[$key] ?> <?= $label ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($error !== ''): ?><div class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></div><?php endif; ?>
    <?php if ($notice !== null): ?><div class="aw-notice aw-notice--success" role="status"><?= $escape($notice) ?></div><?php endif; ?>
    <?php if ($ready && $preview !== null): ?>
        <form class="aw-card aw-form" method="post" action="<?= $escape($url(['tab' => $tab, 'preview' => $previewKey])) ?>">
            <?= $csrf ?><input type="hidden" name="_action" value="submit">
            <h2>تأیید <?= isset($preview['target']) ? 'تمدید اشتراک' : 'صدور اشتراک' ?></h2>
            <p><bdi><?= $escape($preview['username']) ?></bdi> · <?= $escape($preview['panel_name']) ?></p>
            <p><?= $number($preview['volume']) ?> گیگ · <?= $number($preview['days']) ?> روز · <?= $number($preview['price']) ?> تومان · <?= $preview['paid'] ? '✅ پرداخت‌شده' : '❌ پرداخت‌نشده' ?></p>
            <?php if (isset($preview['target'])): ?><p class="aw-note">دوره و حجم تازه جایگزین ماندهٔ قبلی می‌شوند. لینک اشتراک حفظ می‌شود.</p><?php endif; ?>
            <footer><button class="btn btn-primary" type="submit">✅ تأیید و اجرا</button><a class="btn btn-outline" href="<?= $escape($previous) ?>">↩️ مرحلهٔ قبل</a></footer>
        </form>
    <?php elseif ($ready && $order !== null && $remove === 'order'): ?>
        <form class="aw-card aw-form ms-remove" method="post" action="<?= $escape($url(['remove' => 'order'] + $orderHref)) ?>">
            <?= $csrf ?><input type="hidden" name="revision" value="<?= (int) $order['payment_revision'] ?>">
            <h2>🗑 حذف سفارش <bdi><?= $escape($order['username']) ?></bdi></h2>
            <p>مبلغ، مانده و دریافت این سفارش از گزارش دستی حذف می‌شود. سرویس روی پنل باقی می‌ماند.</p>
            <footer><button class="btn ms-danger" name="_action" value="delete_order">🗑 تأیید حذف سفارش</button>
                <a class="btn btn-outline" href="<?= $escape($previous) ?>">↩️ بازگشت</a></footer>
        </form>
    <?php elseif ($ready && $order !== null): $review = ManualSaleProvisioning::reviewMessage($order); ?>
        <section class="aw-card ms-detail">
            <div class="aw-card__head"><div><h2><?= ManualSales::kindIcon($order) . ' ' . $formatKind($order) ?> · <bdi><?= $escape($order['username']) ?></bdi></h2>
                <p>کد سفارش <bdi><?= $escape($order['id']) ?></bdi> · <?= $escape($order['panel_name']) ?></p></div>
                <span class="ms-state" data-state="<?= $formatState($order) ?>"><?= ManualSales::statusIcon($order) . ' ' . ManualSales::status($order) ?></span>
            </div>
            <dl class="ms-facts">
                <div><dt>حجم و مدت</dt><dd><?= $number($order['gigabytes']) ?> گیگ · <?= $number($order['days']) ?> روز</dd></div>
                <div><dt>مبلغ سفارش</dt><dd><?= $number($order['amount']) ?> تومان</dd></div>
                <div><dt>مدیر ثبت‌کننده</dt><dd><bdi><?= $escape($order['admin_id']) ?></bdi></dd></div>
                <div><dt>زمان ثبت</dt><dd><bdi><?= $escape($date($order['created_at'])) ?></bdi></dd></div>
                <div><dt>تأیید تحویل</dt><dd><bdi><?= $escape($date($order['delivery_at'])) ?></bdi></dd></div>
                <div><dt>دریافت ثبت‌شده</dt><dd><bdi><?= $escape($date($order['paid_at'])) ?></bdi></dd></div>
            </dl>
            <?php if ($review !== null): ?><p class="aw-note"><?= $escape($review) ?></p><?php endif; ?>
            <div class="aw-filter__actions">
                <?php if ($sub !== null): ?><a class="btn btn-outline" href="<?= $escape($url(['subscription' => $sub['id'], 'from_order' => $order['id']])) ?>">📦 جزئیات اشتراک</a><?php endif; ?>
                <?php if ($order['state'] === 'delivered' && $link !== null): ?><a class="btn btn-outline" href="<?= $escape($url(['delivery' => '1'] + $orderHref)) ?>#delivery">🔗 لینک و QR</a><?php endif; ?>
                <?php if (in_array($order['state'], ['review', 'provisioning'], true)): ?>
                    <form method="post" action="<?= $escape($url($orderHref)) ?>"><?= $csrf ?><button class="btn btn-primary" name="_action" value="verify">🔍 بررسی نتیجه از پنل</button></form>
                <?php else: ?>
                    <a class="btn ms-danger" href="<?= $escape($url(['remove' => 'order'] + $orderHref)) ?>">🗑 حذف سفارش</a>
                <?php endif; ?>
            </div>
        </section>
        <?php if ($showDelivery && $link !== null): ?>
            <section class="aw-card ms-delivery" id="delivery">
                <div><h2>اطلاعات تحویل اشتراک</h2><p><bdi><?= $escape($order['username']) ?></bdi>
                    <?php if (isset($sub['provider_id'])): ?> · شناسهٔ پنل <bdi><?= $escape($sub['provider_id']) ?></bdi><?php endif; ?>
                    · <?= $number($order['gigabytes']) ?> گیگ · <?= $number($order['days']) ?> روز<?= ManualSaleProvisioning::startsOnConnect($order) ? ' از اولین اتصال' : '' ?></p>
                    <label class="aw-field" for="subscription-url">لینک اتصال</label>
                    <div class="ms-link"><input id="subscription-url" readonly value="<?= $escape($link) ?>" dir="ltr" spellcheck="false">
                        <button class="btn btn-outline" type="button" data-copy-subscription>📋 <span>کپی</span></button></div>
                    <p class="aw-note" role="status" data-copy-notice></p></div>
                <?php if ($qr !== null): ?><img width="180" height="180" src="<?= $escape($qr) ?>" alt="QR لینک اتصال اشتراک"><?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if ($order['state'] === 'delivered'): ?>
            <div class="aw-report-grid">
                <form class="aw-card aw-form" method="post" action="<?= $escape($url($orderHref)) ?>">
                    <?= $csrf ?><input type="hidden" name="revision" value="<?= (int) $order['payment_revision'] ?>">
                    <h2>اصلاح مبلغ</h2>
                    <label class="aw-field">مبلغ جدید (تومان)<input name="amount" inputmode="numeric" value="<?= (int) $order['amount'] ?>" required></label>
                    <label class="aw-field">دلیل اصلاح<input name="reason" maxlength="250" required></label>
                    <?php if ($order['paid_at'] !== null && (int) $order['amount'] > 0): ?><p class="aw-note">با تغییر مبلغ، ثبت دریافت قبلی با سند اصلاحی باطل می‌شود.</p><?php endif; ?>
                    <footer><button class="btn btn-outline" type="submit" name="_action" value="amount">✏️ ثبت اصلاح مبلغ</button></footer>
                </form>
                <?php if ((int) $order['amount'] > 0): $paid = $order['paid_at'] !== null; ?>
                    <form class="aw-card aw-form" method="post" action="<?= $escape($url($orderHref)) ?>">
                        <?= $csrf ?><input type="hidden" name="revision" value="<?= (int) $order['payment_revision'] ?>">
                        <input type="hidden" name="state" value="<?= $paid ? 'unpaid' : 'paid' ?>">
                        <h2><?= $paid ? 'ابطال ثبت دریافت' : 'ثبت دریافت وجه' ?></h2>
                        <label class="aw-field"><?= $paid ? 'دلیل ابطال' : 'شمارهٔ پیگیری یا توضیح دریافت' ?><input name="reason" maxlength="250"<?= $paid ? ' required' : '' ?>></label>
                        <footer><button class="btn <?= $paid ? 'btn-outline' : 'btn-primary' ?>" type="submit" name="_action" value="payment"><?= $paid ? '↪️ ابطال دریافت' : '💵 ثبت دریافت' ?></button></footer>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <section class="aw-card">
            <div class="aw-card__head"><h2>سوابق مالی سفارش</h2></div>
            <?php if ($events === []): ?><p class="aw-note">سابقه‌ای ثبت نشده است.</p><?php else: ?>
                <div class="aw-table-wrap"><table class="aw-table"><thead><tr><th>زمان</th><th>مدیر</th><th>سند</th><th>توضیحات</th></tr></thead><tbody>
                <?php foreach (array_slice($events, 0, 8) as $event): ?>
                    <tr><td><bdi><?= $escape($date($event['occurred_at'])) ?></bdi></td><td><bdi><?= $escape($event['actor_id']) ?></bdi></td>
                        <td><?= match ($event['action']) {
                            'received' => 'دریافت ' . $number($event['amount']), 'reversed' => 'ابطال دریافت ' . $number(abs((int) $event['amount'])),
                            default => 'اصلاح ' . $number($event['old_amount']) . ' به ' . $number($event['new_amount']),
                        } ?> تومان</td><td><?= $escape($event['reason']) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <nav class="ms-pagination" aria-label="صفحه‌بندی سوابق مالی">
                <?php if ($eventPage > 0): ?><a class="btn btn-outline" href="<?= $escape($url(['events' => $eventPage - 1] + $orderHref)) ?>">◀️ قبلی</a><?php endif; ?>
                <?php if (count($events) > 8): ?><a class="btn btn-outline" href="<?= $escape($url(['events' => $eventPage + 1] + $orderHref)) ?>">▶️ بعدی</a><?php endif; ?>
            </nav>
        </section>
    <?php elseif ($ready && $sub !== null && in_array($remove, ['choose', 'ledger', 'full'], true)): ?>
        <section class="aw-card aw-form ms-remove">
            <h2>🗑 حذف اشتراک <bdi><?= $escape($sub['username']) ?></bdi></h2>
            <?php $fullAllowed = ManualSaleProvisioning::mayRemoveService($pdo, $sub); ?>
            <?php if ($remove === 'choose'): ?>
                <div class="aw-filter__actions">
                    <a class="btn btn-outline" href="<?= $escape($url(['remove' => 'ledger'] + $subscriptionHref)) ?>">📂 حذف از دفتر دستی</a>
                    <?php if ($fullAllowed): ?><a class="btn ms-danger" href="<?= $escape($url(['remove' => 'full'] + $subscriptionHref)) ?>">🗑 حذف کامل</a><?php endif; ?>
                </div>
                <?php if (!$fullAllowed): ?><p class="aw-note">سرویس از فروش عادی ربات آمده و در این بخش فقط از دفتر دستی حذف می‌شود.</p><?php endif; ?>
            <?php elseif ($remove === 'ledger' || $fullAllowed): ?>
                <p><?= $remove === 'full' ? 'سرویس از پنل حذف می‌شود، لینک قطع می‌شود و سفارش‌ها و مانده از دفتر دستی حذف می‌شوند.'
                    : 'پرونده، سفارش‌ها و مانده از دفتر دستی حذف می‌شوند. سرویس و لینک در پنل باقی می‌مانند.' ?></p>
                <form method="post" action="<?= $escape($url(['remove' => $remove] + $subscriptionHref)) ?>">
                    <?= $csrf ?><button class="btn ms-danger" name="_action" value="delete_subscription">🗑 تأیید حذف</button>
                </form>
            <?php endif; ?>
            <a class="btn btn-outline" href="<?= $escape($previous) ?>">↩️ بازگشت</a>
        </section>
    <?php elseif ($ready && ($tab === 'sale' || ($tab === 'renew' && $selected !== null))): ?>
        <form class="aw-card aw-form" method="post" action="<?= $escape($url($args)) ?>">
            <?= $csrf ?><input type="hidden" name="_action" value="prepare">
            <h2><?= $tab === 'sale' ? 'صدور اشتراک دستی' : 'تمدید اشتراک' ?></h2>
            <?php if ($tab === 'renew'): ?><p><bdi><?= $escape($selected['username']) ?></bdi> · <?= $escape($selected['panel']) ?></p><?php endif; ?>
            <div class="aw-field-grid">
                <?php if ($tab === 'sale'): ?>
                    <label class="aw-field">نام اشتراک<input name="username" value="<?= $escape($formValue('username')) ?>" dir="ltr" minlength="3" maxlength="32" placeholder="mehdi" required></label>
                    <label class="aw-field">موقعیت<select name="panel" required>
                        <?php foreach ($panels as $panel): ?><option value="<?= $escape($panel['code_panel']) ?>"<?= $formValue('panel') === $panel['code_panel'] ? ' selected' : '' ?>><?= $escape($panel['name_panel']) ?></option><?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
                <label class="aw-field">حجم (گیگابایت)<input name="volume" inputmode="numeric" value="<?= $escape($formValue('volume')) ?>" required></label>
                <label class="aw-field">اعتبار (روز)<input name="days" inputmode="numeric" value="<?= $escape($formValue('days')) ?>" required></label>
                <label class="aw-field">مبلغ نهایی (تومان)<input name="price" inputmode="numeric" value="<?= $escape($formValue('price')) ?>" required></label>
                <label class="aw-field">وضعیت پرداخت<select name="paid" required><option value="no">❌ پرداخت‌نشده</option><option value="yes"<?= in_array($formValue('paid'), ['yes', '1'], true) ? ' selected' : '' ?>>✅ پرداخت‌شده</option></select></label>
            </div>
            <?php if ($tab === 'sale' && $panels === []): ?><p class="aw-note">موقعیت فعال سازگار برای صدور در دسترس نیست.</p><?php endif; ?>
            <footer><button class="btn btn-primary" type="submit"<?= $tab === 'sale' && $panels === [] ? ' disabled' : '' ?>>🔍 بازبینی سفارش</button></footer>
        </form>
    <?php elseif ($ready): ?>
        <?php if ($sub !== null && $tab === 'subscriptions'):
            $snap = $live ?? (json_decode((string) $sub['snapshot'], true) ?: []);
            $remaining = isset($snap['data_limit']) && (int) $snap['data_limit'] > 0
                ? Pagination::fx_persian_num(number_format(max(0, $snap['data_limit'] - $snap['used_traffic']) / RX_PF_GIB, 2)) . ' گیگ'
                : ($snap === [] ? 'نامشخص' : 'نامحدود');
            $total = (int) ($snap['data_limit'] ?? 0) > 0
                ? Pagination::fx_persian_num(number_format($snap['data_limit'] / RX_PF_GIB, 2)) . ' گیگ'
                : ($snap === [] ? 'نامشخص' : 'نامحدود');
            $days = ($snap['expire'] ?? 0) > 0 ? $number(ceil(max(0, $snap['expire'] - time()) / 86400)) . ' روز'
                : (isset($snap['pending_duration']) ? $number(ceil($snap['pending_duration'] / 86400)) . ' روز از اولین اتصال' : ($snap === [] ? 'نامشخص' : 'نامحدود'));
            ?>
            <section class="aw-card ms-detail">
                <div class="aw-card__head"><div><h2><bdi><?= $escape($sub['username']) ?></bdi></h2><p><?= $escape($sub['panel_name']) ?></p></div>
                    <div class="aw-filter__actions"><a class="btn btn-primary" href="<?= $escape($url(['tab' => 'renew'] + $subscriptionHref)) ?>">🔄 تمدید اشتراک</a>
                    <a class="btn ms-danger" href="<?= $escape($url(['remove' => 'choose'] + $subscriptionHref)) ?>">🗑 حذف اشتراک</a></div></div>
                <div class="ms-cards">
                    <div><span>ماندهٔ بدهی</span><strong><?= $number($sub['debt']) ?> <small>تومان</small></strong></div>
                    <div><span>جمع سفارش‌ها</span><strong><?= $number($sub['booked']) ?> <small>تومان</small></strong></div>
                    <div><span>وصول ثبت‌شده</span><strong><?= $number($sub['collected']) ?> <small>تومان</small></strong></div>
                </div>
                <dl class="ms-facts"><div><dt>حجم کل</dt><dd><?= $total ?></dd></div><div><dt>حجم باقیمانده</dt><dd><?= $remaining ?></dd></div><div><dt>اعتبار باقیمانده</dt><dd><?= $days ?></dd></div>
                    <div><dt>شناسهٔ پنل</dt><dd><bdi><?= $escape($sub['provider_id'] ?? '—') ?></bdi></dd></div>
                    <div><dt>آخرین خواندن وضعیت</dt><dd><bdi><?= $escape($date($snap['observed_at'] ?? 0)) ?></bdi></dd></div></dl>
                <?php if ($live === null): ?><p class="aw-note">وضعیت زنده در دسترس نیست.</p><?php endif; ?>
                <?php if ($link !== null): ?><div><label class="aw-field" for="subscription-url">لینک اشتراک</label>
                    <div class="ms-link"><input id="subscription-url" dir="ltr" readonly value="<?= $escape($link) ?>">
                        <button class="btn btn-outline" type="button" data-copy-subscription>📋 <span>کپی</span></button></div>
                    <p class="aw-note" role="status" data-copy-notice></p></div><?php endif; ?>
            </section>
        <?php else: ?>
            <form class="aw-card aw-filter" method="post" action="<?= $escape($url(['tab' => $tab, 'sort' => $sort, 'status' => $filter] + ($debtOnly ? ['debt' => '1'] : []))) ?>">
                <?= $csrf ?><input type="hidden" name="_action" value="lookup">
                <label>جست‌وجو در <?= $tab === 'orders' ? 'سفارش‌های دستی' : 'اشتراک‌ها' ?>
                    <input name="q" type="search" dir="auto" maxlength="4000" autocomplete="off" placeholder="<?= $tab === 'orders' ? 'نام، شمارهٔ سفارش یا شناسهٔ اشتراک' : 'نام، شناسه یا لینک اشتراک' ?>" required></label>
                <div class="aw-filter__actions"><button class="btn btn-primary">🔎 جست‌وجو</button><?php if ($term !== ''): ?><a class="btn btn-outline" href="<?= $escape($url(['tab' => $tab])) ?>">🧹 پاک‌کردن جست‌وجو</a><?php endif; ?></div>
            </form>
        <?php endif; ?>
        <section class="aw-card">
            <div class="aw-card__head ms-list-head">
                <div><h2><?= $sub !== null ? 'سفارش‌های این اشتراک' : ($tab === 'renew' ? 'انتخاب اشتراک برای تمدید' : $tabs[$tab]) ?></h2>
                    <?php if ($tab === 'subscriptions' && $sub === null): ?><p>روز و حجم از آخرین بررسی پنل</p><?php endif; ?>
                </div>
                <?php if ($sub === null && $tab !== 'renew'): ?>
                    <nav class="aw-tabs ms-filters" aria-label="فیلتر فهرست">
                        <?php if ($tab === 'orders'): foreach ($filterIcons as $key => $emoji): ?>
                            <a href="<?= $escape($url(['status' => $filter === $key ? 'all' : $key] + $args)) ?>"<?= $filter === $key ? ' aria-current="page"' : '' ?>><?= $emoji ?> <?= ManualSales::FILTERS[$key] ?></a>
                        <?php endforeach; else: ?><a href="<?= $escape($url(['debt' => $debtOnly ? '0' : '1'] + $args)) ?>"<?= $debtOnly ? ' aria-current="true"' : '' ?>>💳 فقط بدهکارها</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>
            <?php if ($rows === []): ?><p class="aw-note"><?= $tab === 'renew' && $term === '' ? 'اشتراک مورد نظر را با فرم بالا پیدا کنید.' : 'در این صفحه موردی پیدا نشد.' ?></p>
            <?php else: ?>
                <div class="aw-table-wrap"><table class="aw-table ms-table"><thead><tr>
                    <?php if ($tab === 'renew'): ?><th>👤 نام اشتراک</th><th>📍 موقعیت</th><th>🔄 عملیات</th>
                    <?php elseif ($tab === 'orders' || $sub !== null): echo $sortHeading('👤 نام اشتراک', 'name', 'name_desc'),
                        $sortHeading('💰 مبلغ (تومان)', 'amount', 'amount_asc'), $sortHeading('📌 وضعیت', 'status', 'status_desc');
                    else: echo $sortHeading('👤 نام اشتراک', 'name', 'name_desc'), $sortHeading('⏳ روز / حجم مانده', 'quota', 'quota_desc'), $sortHeading('💰 بدهی (تومان)', 'debt', 'debt_asc'); endif; ?>
                </tr></thead><tbody>
                <?php foreach (array_slice($rows, 0, 8) as $row): ?>
                    <?php if ($tab === 'renew'): ?><tr><td><bdi><?= $escape($row['username']) ?></bdi></td><td><?= $escape($row['panel']) ?></td>
                        <td><a class="btn btn-outline" href="<?= $escape($url(['target' => substr(hash('sha256', $row['key']), 0, 20)] + $args)) ?>">🔄 انتخاب</a></td></tr>
                    <?php elseif ($tab === 'orders' || $sub !== null): ?>
                        <tr><td><a href="<?= $escape($url(['order' => $row['id'], 'from' => $sub !== null ? 'sub' : '', 'page' => $page] + $args)) ?>">
                            <span role="img" title="<?= $formatKind($row) ?>" aria-label="<?= $formatKind($row) ?>"><?= ManualSales::kindIcon($row) ?></span> <bdi><?= $escape($row['username']) ?></bdi></a></td>
                            <td><bdi><?= $number($row['amount']) ?></bdi></td>
                            <td><span role="img" title="<?= ManualSales::status($row) ?>" aria-label="<?= ManualSales::status($row) ?>"><?= ManualSales::statusIcon($row) ?></span></td></tr>
                    <?php else: $usage = ManualSales::remaining($row); ?>
                        <tr><td><a href="<?= $escape($url(['subscription' => $row['id'], 'page' => $page] + $args)) ?>">
                            <span role="img" title="<?= $usage['description'] ?>" aria-label="<?= $usage['description'] ?>"><?= $usage['badge'] ?></span> <bdi><?= $escape($row['username']) ?></bdi></a></td>
                            <td><span class="ms-metric<?= $usage['low_days'] ? ' ms-metric--alert' : '' ?>"><?= $escape(Pagination::fx_persian_num($usage['days'])) ?></span>
                                <span aria-hidden="true"> / </span><span class="ms-metric<?= $usage['low_traffic'] ? ' ms-metric--alert' : '' ?>"><?= $escape(Pagination::fx_persian_num($usage['traffic'])) ?></span></td>
                            <td><strong class="ms-metric<?= $usage['high_debt'] ? ' ms-metric--alert' : '' ?>"><bdi><?= $number($row['debt']) ?></bdi></strong></td></tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <nav class="ms-pagination" aria-label="صفحه‌بندی فهرست">
                <?php if ($page > 0): ?><a class="btn btn-outline" href="<?= $escape($url(['page' => $page - 1] + $args)) ?>">◀️ قبلی</a><?php endif; ?>
                <?php if (count($rows) > 8 && $page < 9999): ?><a class="btn btn-outline" href="<?= $escape($url(['page' => $page + 1] + $args)) ?>">▶️ بعدی</a><?php endif; ?>
            </nav>
        </section>
    <?php endif; ?>
</div></main></div></body></html>
