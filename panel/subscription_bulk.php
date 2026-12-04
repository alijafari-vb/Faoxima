<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionTable;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
require_once dirname(__DIR__) . '/jdf.php';
$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
Csrf::fx_csrf_guard();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$adminId = (string) $admin['id_admin'];
$post = static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$num = static fn ($value): string => Pagination::fx_persian_num($value);
$labels = ['selected' => 'منتظر پیش‌نمایش', 'ready' => 'آمادهٔ تأیید', 'success' => 'موفق', 'failed' => 'ناموفق', 'pending' => 'در حال پیگیری'];
$actions = array_intersect_key(SubscriptionActions::LABELS, ['vol' => true, 'days' => true]);
$jobs = array_filter($_SESSION['subscription_batches'] ?? [], static fn (array $job): bool => $job['expires'] >= time());
$key = is_string($_GET['batch'] ?? null) ? $_GET['batch'] : '';
$path = 'subscription_bulk.php?batch=' . rawurlencode($key);
$job = $jobs[$key] ?? null;
if (($job['admin'] ?? null) !== $adminId) $job = null;
$error = '';
$back = $job['back'] ?? 'subscriptions.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $post('action');
    $async = in_array($action, ['preview_row', 'confirm_row'], true) && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
    $rowKey = $post('row');
    try {
        if ($action === 'start') {
            $scopeKey = $post('scope');
            $scope = $_SESSION['subscription_batch_scopes'][$scopeKey] ?? [];
            if (($scope['admin'] ?? null) !== $adminId || ($scope['expires'] ?? 0) < time()) {
                throw new DomainException('فهرست انتخاب منقضی شده است. فهرست را دوباره باز کنید.');
            }
            $back = $scope['back'];
            $ids = is_array($_POST['ids'] ?? null) ? array_unique(array_filter($_POST['ids'], 'is_string')) : [];
            if (!$ids || count($ids) > 20 || array_diff($ids, $scope['ids'])) {
                throw new DomainException('یک تا بیست اشتراک از همین صفحه انتخاب کنید.');
            }
            $rows = [];
            foreach ($ids as $id) {
                $invoice = SubscriptionsPage::find($pdo, $id);
                if ($invoice !== null) {
                    $rows[bin2hex(random_bytes(6))] = ['id' => $id, 'name' => $invoice['username'], 'panel' => $invoice['Service_location'],
                        'state' => 'selected', 'message' => '', 'preview' => null];
                }
            }
            if (count($rows) !== count($ids)) throw new DomainException('برخی اشتراک‌ها تغییر کرده‌اند. انتخاب را از فهرست تازه انجام دهید.');
            $key = bin2hex(random_bytes(16));
            unset($_SESSION['subscription_batch_scopes'][$scopeKey]);
            $jobs[$key] = ['admin' => $adminId, 'back' => $back, 'expires' => time() + 1800, 'rows' => $rows, 'plan' => null];
            $_SESSION['subscription_batches'] = array_slice($jobs, -6, null, true);
            header('Location: subscription_bulk.php?batch=' . $key, true, 303);
            exit;
        }
        if (!$job) throw new DomainException('این انتخاب منقضی شده است. دوباره از فهرست شروع کنید.');
        if ($action === 'plan') {
            if ($job['plan'] !== null) throw new DomainException('مقادیر این پیش‌نمایش از قبل ثبت شده‌اند.');
            $operation = $post('operation');
            $reason = $post('reason');
            $amount = str_replace('٫', '.', ServiceSearch::asciiDigits($post('amount')));
            if (!isset($actions[$operation]) || !preg_match('/^[0-9]{1,5}(?:\.[0-9]{1,2})?$/D', $amount)
                || (float) $amount <= 0 || (float) $amount > 10000 || $reason === '' || mb_strlen($reason) > 200) {
                throw new DomainException('نوع هدیه، مقدار تا ۱۰٬۰۰۰ و دلیل حداکثر ۲۰۰ نویسه را وارد کنید.');
            }
            $job['plan'] = compact('operation', 'amount', 'reason');
        } elseif (in_array($action, ['preview_row', 'confirm_row'], true)) {
            if (!$job['plan'] || !isset($job['rows'][$rowKey])) throw new DomainException('ردیف یا پیش‌نمایش در دسترس نیست.');
            $row = &$job['rows'][$rowKey];
            if ($action === 'preview_row' && $row['state'] === 'selected') {
                $invoice = SubscriptionsPage::find($pdo, $row['id']);
                $preview = ['error' => 'اشتراک دیگر در فهرست در دسترس نیست.'];
                if ($invoice !== null) {
                    require_once dirname(__DIR__) . '/panels.php';
                    $provider = new ManagePanel();
                    $panel = SubscriptionsPage::panel($invoice);
                    $snapshot = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
                    $invoice['Status'] = $snapshot['invoice_status'] ?? $invoice['Status'];
                    $plan = $job['plan'];
                    $preview = SubscriptionActions::preview($pdo, $provider, $invoice, $panel, $snapshot, $adminId, $plan['operation'], $plan['amount'], $plan['reason']);
                }
                if (isset($preview['error'])) {
                    $row['state'] = 'failed';
                    $row['message'] = $preview['error'];
                } else {
                    $row['preview'] = $preview;
                    $row['state'] = 'ready';
                    $formatExpiry = static function ($time, $pending, $duration): string {
                        if ($pending) return $duration > 0 ? $duration . ' ثانیه از اولین اتصال' : 'از اولین اتصال';
                        return $time > 0 ? jdate('Y/m/d H:i', $time) : 'نامحدود';
                    };
                    $target = $preview['plan'];
                    if ($plan['operation'] === 'vol') {
                        $row['message'] = 'حجم باقی‌مانده پیش از تغییر ' . SubscriptionTable::formatTraffic($target['before_remaining']) . ' · پس از تغییر ' . SubscriptionTable::formatTraffic($target['target_remaining']);
                    } else {
                        $row['message'] = 'انقضا پیش از تغییر ' . $formatExpiry($target['before_expire'], $snapshot['pending'], $target['before_pending_duration'])
                            . ' · پس از تغییر ' . $formatExpiry($target['expire'], $target['target_pending'], $target['target_pending_duration']);
                    }
                }
            } elseif ($action === 'confirm_row' && $row['state'] === 'ready') {
                try {
                    require_once dirname(__DIR__) . '/panels.php';
                    $result = SubscriptionActions::confirm($pdo, new ManagePanel(), $row['id'], $adminId, $row['preview']);
                    $row['state'] = isset($result['success']) ? 'success' : (isset($result['notice']) ? 'pending' : 'failed');
                    $row['message'] = reset($result);
                } catch (Throwable $exception) {
                    error_log('[subscription batch confirm] ' . $exception::class);
                    $row['state'] = 'pending';
                    $row['message'] = 'نتیجه تأیید نشد. سابقهٔ همین اشتراک را بررسی کنید.';
                }
                $row['preview'] = null;
            }
            unset($row);
        } else {
            throw new DomainException('عملیات معتبر نیست.');
        }
        $jobs[$key] = $job;
        $_SESSION['subscription_batches'] = $jobs;
        if (!$async) {
            header('Location: ' . $path, true, 303);
            exit;
        }
    } catch (DomainException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('[subscription batch] ' . $exception::class);
        $error = 'بررسی این ردیف کامل نشد. دوباره تلاش کنید.';
    }
    if ($async) {
        header('Content-Type: application/json; charset=utf-8');
        if ($error !== '') http_response_code(422);
        $current = $job['rows'][$rowKey] ?? [];
        echo json_encode(['error' => $error, 'state' => $current['state'] ?? '',
            'label' => $labels[$current['state'] ?? ''] ?? '', 'message' => $current['message'] ?? ''], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark"><head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>هدیهٔ گروهی اشتراک‌ها | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1"><link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script><script src="js/subscription-bulk.js?v=1" defer></script>
</head><body><div id="container"><?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-hero">
        <div class="aw-hero__identity"><span class="aw-hero__mark"><?= Icons::icon('gift') ?></span><div><h1>هدیهٔ گروهی اشتراک‌ها</h1>
        <?php if ($job): ?><p><?= $num(count($job['rows'])) ?> اشتراک انتخاب شده است.</p><?php endif; ?></div></div>
        <a class="btn btn-outline" href="<?= $escape($back) ?>"><?= Icons::icon('arrow-right') ?> بازگشت به فهرست</a>
    </header>
    <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <?php if (!$job): ?><p class="aw-note">برای شروع، اشتراک‌های مورد نظر را از فهرست انتخاب کنید.</p>
    <?php else: ?>
        <?php if (!$job['plan']): ?>
            <form method="post" class="aw-card aw-filter" aria-label="مشخصات هدیه">
                <?= Csrf::fx_csrf_field() ?><input type="hidden" name="action" value="plan">
                <label>نوع هدیه<select name="operation"><?php foreach ($actions as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach; ?></select></label>
                <label>مقدار (گیگ یا روز)<input name="amount" inputmode="decimal" maxlength="8" dir="ltr" required value="<?= $escape($post('amount')) ?>"></label>
                <label>دلیل ثبت هدیه<input name="reason" maxlength="200" required value="<?= $escape($post('reason')) ?>"></label>
                <button class="btn btn-primary" type="submit">تنظیم پیش‌نمایش</button>
            </form>
        <?php else: ?>
            <section class="aw-card" data-batch>
                <header class="aw-card__head"><div><h2><?= $actions[$job['plan']['operation']] ?> · <bdi><?= $num($job['plan']['amount']) ?></bdi></h2>
                    <p><?= $escape($job['plan']['reason']) ?> · رایگان</p></div></header>
                <div class="aw-filter__actions" data-batch-actions hidden>
                    <button class="btn btn-outline" type="button" data-batch-run="preview_row">گرفتن پیش‌نمایش همه</button>
                    <button class="btn btn-primary" type="button" data-batch-run="confirm_row">تأیید ردیف‌های آماده</button>
                </div>
                <p class="aw-note batch-announcement" aria-live="polite" data-batch-status></p>
        <?php endif; ?>
        <?php if (!$job['plan']): ?><section class="aw-card"><header class="aw-card__head"><h2>اشتراک‌های انتخاب‌شده</h2></header><?php endif; ?>
            <div class="batch-results">
                <?php foreach ($job['rows'] as $rowKey => $row): ?>
                <article class="batch-row" data-batch-row data-state="<?= $row['state'] ?>">
                    <div class="batch-row__identity"><a class="text-link" href="subscriptions.php?id=<?= rawurlencode($row['id']) ?>"><bdi><?= $escape($row['name']) ?></bdi></a>
                        <small><bdi><?= $escape($row['id']) ?></bdi> · <?= $escape($row['panel']) ?></small></div>
                    <span class="batch-row__state" data-row-label><?= $labels[$row['state']] ?></span>
                    <p class="aw-note" data-row-message><?= $escape($row['message']) ?></p>
                    <?php if ($job['plan']): ?>
                        <form method="post" data-batch-row-form <?= !in_array($row['state'], ['selected', 'ready'], true) ? 'hidden' : '' ?>>
                            <?= Csrf::fx_csrf_field() ?><input type="hidden" name="row" value="<?= $rowKey ?>">
                            <button name="action" value="preview_row" class="btn btn-outline btn-sm" <?= $row['state'] !== 'selected' ? 'hidden' : '' ?>>پیش‌نمایش</button>
                            <button name="action" value="confirm_row" class="btn btn-outline btn-sm" <?= $row['state'] !== 'ready' ? 'hidden' : '' ?>>ثبت هدیه</button>
                        </form>
                    <?php endif; ?>
                </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div></main></div></body></html>
