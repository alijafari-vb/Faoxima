<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Subscriptions\ServiceSearch;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
$actor = 'web:' . $admin['id_admin'];
require_once dirname(__DIR__) . '/jdf.php';
Csrf::fx_csrf_guard();
header('Cache-Control: no-store');
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$request = $id ? SubscriptionRefunds::request($pdo, $id) : null;
$invoice = empty($request['id_invoice']) ? null : SubscriptionRefunds::invoice($pdo, $request['id_invoice'], $request['id_user']);
$nationalOrder = is_string($_GET['national'] ?? null) && strlen($_GET['national']) <= 200 ? $_GET['national'] : '';
$legacyNational = !$id && $nationalOrder !== '' ? SubscriptionRefunds::invoice($pdo, $nationalOrder) : null;
$legacyNational = ($legacyNational['Status'] ?? null) === 'nm_refund_pending' ? $legacyNational : null;
$national = $legacyNational !== null || ($request['request_kind'] ?? '') === 'national';
$path = $legacyNational ? 'refund_review.php?national=' . rawurlencode($nationalOrder) : 'refund_review.php?id=' . (int) $id;
if ($legacyNational && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'open_national') {
    $registered = SubscriptionRefunds::registerNational($pdo, $nationalOrder);
    header('Location: ' . ($registered === null ? 'cancelService.php?type=national' : 'refund_review.php?id=' . $registered), true, 303);
    exit;
}
$escape = static fn ($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$money = static fn ($value): string => Pagination::fx_persian_num(number_format((int)$value)) . ' تومان';
$notice = $_SESSION['refund_review_notice'][$id] ?? '';
unset($_SESSION['refund_review_notice'][$id]);
$draft = $_SESSION['refund_preview'] ?? null;
if (!$request && !$legacyNational) http_response_code(404);
if ($request && $invoice && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = $_POST['action'] ?? '';
        if (!in_array($request['status'], ['waiting', 'processing'], true)) throw new DomainException('تصمیم این درخواست قبلاً ثبت شده است.');
        if ($action === 'preview') {
            $mode = $request['status'] === 'processing' ? 'resume' : ($_POST['mode'] ?? '');
            $reason = trim((string)($_POST['reason'] ?? ''));
            $amount = null;
            if ($mode === 'reject') {
                if ($reason === '' || mb_strlen($reason) > 500) throw new DomainException('دلیل رد را برای کاربر در حداکثر ۵۰۰ نویسه بنویسید.');
            } elseif ($mode === 'manual') {
                $input = ServiceSearch::asciiDigits(trim((string)($_POST['amount'] ?? '')));
                if (!preg_match('/^\d{1,10}$/D', $input) || (int)$input > 2147483647) throw new DomainException('مبلغ صحیح را به تومان وارد کنید.');
                $amount = (int)$input;
            } elseif ($mode === 'auto') {
                require_once dirname(__DIR__) . '/panels.php';
                $amount = $national ? (int) $invoice['price_product']
                    : SubscriptionRefunds::automaticQuote($pdo, $invoice, SubscriptionRefunds::panelState($pdo, new ManagePanel(), $invoice));
                if ($amount === null) throw new DomainException(SubscriptionRefunds::message('manual_amount_required'));
            } elseif ($mode === 'resume' && $request['status'] === 'processing') {
                $amount = (int)$request['refund_amount'];
            } else {
                throw new DomainException('روش بررسی معتبر نیست.');
            }
            $_SESSION['refund_preview'] = ['id' => $id, 'token' => bin2hex(random_bytes(16)), 'expires' => time()+600,
                'status' => $request['status'], 'invoice' => $request['id_invoice'], 'owner' => $request['id_user'],
                'mode' => $mode, 'amount' => $amount, 'reason' => $reason];
        } elseif ($action === 'confirm') {
            if (!$draft || $draft['id'] !== $id || $draft['expires'] < time() || $draft['status'] !== $request['status']
                || $draft['invoice'] !== $request['id_invoice'] || $draft['owner'] !== $request['id_user']
                || !hash_equals($draft['token'], (string)($_POST['token'] ?? ''))) throw new DomainException('درخواست را دوباره پیش‌نمایش بگیرید.');
            unset($_SESSION['refund_preview']);
            if ($draft['mode'] === 'reject') {
                if (!SubscriptionRefunds::reject($pdo, $id, $actor, $draft['reason'])) throw new DomainException('وضعیت درخواست تغییر کرده است.');
                $message = 'درخواست بازگشت وجه اشتراک ' . $request['username'] . ' رد شد. دلیل · ' . $draft['reason'];
            } else {
                require_once dirname(__DIR__) . '/panels.php';
                $done = SubscriptionRefunds::approve($pdo, new ManagePanel(), $id, $draft['amount'], $draft['mode'] === 'auto', $actor);
                if ($done['status'] !== 'refunded') {
                    throw new DomainException($done['status'] === 'quote_changed' ? 'مبلغ محاسبه‌شده تغییر کرد. پیش‌نمایش تازه بگیرید.' : SubscriptionRefunds::message($done['status']));
                }
                $message = 'استرداد اشتراک ' . $request['username'] . ' ثبت شد. مبلغ بازگشت به کیف پول · ' . $money($done['amount']);
            }
            $notice = $message;
            try {
                require_once dirname(__DIR__) . '/botapi.php';
                $sent = sendmessage($request['id_user'], $escape($message), null, 'HTML');
                if (empty($sent['ok'])) $notice .= ' تحویل اعلان تلگرام تأیید نشد.';
            } catch (Throwable $error) {
                $notice .= ' ارسال اعلان تلگرام ناموفق بود.';
            }
        } elseif ($action === 'cancel_preview') {
            if (($draft['id'] ?? null) === $id) unset($_SESSION['refund_preview']);
        } else {
            throw new DomainException('عملیات معتبر نیست.');
        }
    } catch (DomainException $error) {
        $notice = $error->getMessage();
    } catch (Throwable $error) {
        error_log('[web refund review] ' . $error::class . ' ' . $error->getCode());
        $notice = 'بررسی کامل نشد. وضعیت ثبت‌شدهٔ درخواست را پیش از ادامه ببینید.';
    }
    $_SESSION['refund_review_notice'][$id] = $notice;
    header('Location: ' . $path, true, 303);
    exit;
}
$labels = ['waiting' => 'در انتظار بررسی','processing' => 'در حال انجام','accept' => 'تأییدشده','reject' => 'ردشده'];
$preview = $draft && $draft['id'] === $id && $draft['expires'] >= time() && $draft['status'] === ($request['status'] ?? '');
?>
<!doctype html><html dir="rtl" lang="fa" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>بررسی استرداد اشتراک</title>
<link rel="stylesheet" href="css/theme.css?v=contrast1"><link rel="stylesheet" href="css/admin-workspace.css?v=contrast1"><script defer src="js/theme.js?v=contrast1"></script>
</head><body><div id="container"><?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
<header class="aw-page-title"><h1><?= $national ? 'بررسی استرداد شبکهٔ ملی' : 'بررسی استرداد اشتراک' ?></h1><a href="cancelService.php?type=<?= $national ? 'national' : 'refund' ?>" class="text-link">بازگشت به درخواست‌های استرداد</a></header>
<?php if ($notice !== ''): ?><p class="aw-notice" role="status"><?= $escape($notice) ?></p><?php endif; ?>
<?php if ($legacyNational): ?>
<section class="aw-card">
    <header class="aw-card__head"><h2><bdi><?= $escape($legacyNational['username']) ?></bdi></h2><span>در انتظار بررسی</span></header>
    <p>سفارش <bdi><?= $escape($nationalOrder) ?></bdi> · <?= $money($legacyNational['price_product']) ?></p>
    <form method="post" action="<?= $escape($path) ?>"><?= Csrf::fx_csrf_field() ?><button class="btn btn-primary" name="action" value="open_national">باز کردن پروندهٔ درخواست</button></form>
</section>
<?php elseif (!$request): ?><p>درخواست مرتبط پیدا نشد.</p>
<?php else: ?>
<section class="aw-card">
<header class="aw-card__head"><h2><bdi><?= $escape($request['username']) ?></bdi></h2><span><?= $escape($labels[$request['status']] ?? $request['status']) ?></span></header>
<dl class="ux-facts">
<div><dt>سفارش</dt><dd><a class="text-link" href="invoice.php?q=<?= rawurlencode('order:' . $request['id_invoice']) ?>"><bdi><?= $escape($request['id_invoice']) ?></bdi></a></dd></div>
<div><dt>کاربر</dt><dd><a class="text-link" href="user.php?id=<?= rawurlencode($request['id_user']) ?>"><bdi><?= $escape($request['id_user']) ?></bdi></a> · <a class="text-link" href="user.php?id=<?= rawurlencode($request['id_user']) ?>&amp;activity_source=wallet_ledger#activity-history">گردش کیف پول</a></dd></div>
<?php if ($invoice): ?><div><dt>مبلغ سفارش</dt><dd><?= $money($invoice['price_product']) ?></dd></div><?php endif; ?>
<?php if (!empty($request['requested_at'])): ?><div><dt>ثبت درخواست</dt><dd><bdi><?= $escape(jdate('Y/m/d H:i', (int) $request['requested_at'])) ?></bdi></dd></div><?php endif; ?>
<?php if (!empty($request['resolved_at'])): ?><div><dt>زمان تصمیم</dt><dd><bdi><?= $escape(jdate('Y/m/d H:i', (int) $request['resolved_at'])) ?></bdi></dd></div><?php endif; ?>
<?php if (!empty($request['decided_by'])): ?><div><dt>بررسی‌کننده</dt><dd><bdi><?= $escape($request['decided_by']) ?></bdi></dd></div><?php endif; ?>
<?php if (isset($request['refund_amount'])): ?><div><dt>مبلغ استرداد</dt><dd><?= $money($request['refund_amount']) ?></dd></div><?php endif; ?>
</dl>
<?php if (!empty($request['decision_reason'])): ?><p>دلیل تصمیم · <?= $escape($request['decision_reason']) ?></p><?php endif; ?>
<?php if ($request['description'] !== ''): ?><p>توضیح کاربر · <?= $escape($request['description']) ?></p><?php endif; ?>
</section>
<?php if ($invoice && in_array($request['status'], ['waiting', 'processing'], true)): ?>
<section class="aw-card"><header class="aw-card__head"><h2><?= $preview ? 'تأیید تصمیم' : 'بررسی مالی' ?></h2></header>
<form method="post" class="aw-form" action="<?= $path ?>"><?= Csrf::fx_csrf_field() ?>
<?php if ($preview): ?>
    <p><?= $draft['mode'] === 'reject' ? 'درخواست رد و دلیل برای کاربر ارسال می‌شود. ' . $escape($draft['reason']) : 'اشتراک حذف می‌شود و ' . $money($draft['amount']) . ' به کیف پول کاربر برمی‌گردد.' ?></p>
    <input type="hidden" name="token" value="<?= $draft['token'] ?>">
    <button class="btn btn-soft-danger" name="action" value="confirm">ثبت تصمیم نهایی</button>
    <button class="btn btn-outline" name="action" value="cancel_preview">بازگشت به بررسی</button>
<?php elseif ($request['status'] === 'processing'): ?>
    <button class="btn btn-outline" name="action" value="preview">بررسی ادامهٔ استرداد ثبت‌شده</button>
<?php else: ?>
    <label class="aw-field">روش بررسی<select name="mode"><option value="auto"><?= $national ? 'استرداد مبلغ خرید' : 'محاسبه با اطلاعات اشتراک' ?></option><option value="manual">استرداد با مبلغ دستی</option><option value="reject">رد درخواست</option></select></label>
    <label class="aw-field">مبلغ برای استرداد دستی (تومان)<input name="amount" inputmode="numeric"></label>
    <label class="aw-field">دلیل برای رد درخواست<textarea name="reason" maxlength="500"></textarea></label>
    <button class="btn btn-primary" name="action" value="preview">پیش‌نمایش تصمیم</button>
<?php endif; ?></form></section><?php endif; endif; ?>
</div></main></div></body></html>
