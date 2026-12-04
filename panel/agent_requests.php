<?php

declare(strict_types=1);

use Faoxima\Admin\Agents\AgentRequests;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Subscriptions\ServiceSearch;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
require_once dirname(__DIR__) . '/jdf.php';

$actor = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Csrf::fx_csrf_guard();
    $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
    $decision = $_POST['decision'] ?? '';
    try {
        $rawAmount = $_POST['legacy_amount'] ?? '';
        $amount = $rawAmount === '' ? null : filter_var($rawAmount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        if (!ctype_digit($id) || !is_string($decision) || $amount === false) throw new DomainException('اطلاعات درخواست معتبر نیست.');
        AgentRequests::decide($pdo, $id, (string)($_POST['token'] ?? ''), $decision, 'web:' . $actor['username'], $amount, trim((string)($_POST['evidence'] ?? '')),
            is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '');
        $message = 'تصمیم ثبت شد.';
        try {
            require_once dirname(__DIR__) . '/botapi.php';
            $notice = sendmessage($id, $decision === 'accept' ? '✅ درخواست نمایندگی شما پذیرفته شد.' : 'درخواست نمایندگی شما رد شد. هزینهٔ ثبت‌شده به کیف پول برگشت.', null, 'HTML');
            if (empty($notice['ok'])) $message .= ' تحویل اعلان تلگرام تأیید نشد.';
        } catch (Throwable $error) {
            $message .= ' ارسال اعلان تلگرام ناموفق بود.';
        }
        $_SESSION['agent_feedback'] = [$message, true];
    } catch (DomainException $error) {
        $_SESSION['agent_feedback'] = [$error->getMessage(), false];
    } catch (Throwable $error) {
        error_log('[agent decision] ' . $error::class . ' ' . $error->getCode());
        $_SESSION['agent_feedback'] = ['ثبت تصمیم ناموفق بود. وضعیت درخواست را بررسی کنید.', false];
    }
    header('Location: agent_requests.php?status=all&q=' . rawurlencode($id), true, 303);
    exit;
}
$feedback = $_SESSION['agent_feedback'] ?? null;
unset($_SESSION['agent_feedback']);

$statuses = [
    'waiting' => ['در انتظار بررسی', 'pending'],
    'accept' => ['پذیرفته‌شده', 'ok'],
    'reject' => ['ردشده', 'fail'],
];
$status = $_GET['status'] ?? 'waiting';
$status = is_string($status) && ($status === 'all' || isset($statuses[$status])) ? $status : 'waiting';
$search = is_string($_GET['q'] ?? null) && strlen($_GET['q']) <= 150 ? ltrim(trim($_GET['q']), '@') : '';
$page = is_scalar($_GET['p'] ?? null) ? min(100000, (int) $_GET['p']) : 1;
$parts = [];
$args = [];
if ($status !== 'all') {
    $parts[] = 'status = ?';
    $args[] = $status;
}
if ($search !== '') {
    $numeric = ServiceSearch::numericId($search);
    if ($numeric !== null) {
        $parts[] = 'id = ?';
        $args[] = $numeric;
    } else {
        $parts[] = "username LIKE ? ESCAPE '!'";
        $args[] = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }
}
$where = $parts === [] ? '' : ' WHERE ' . implode(' AND ', $parts);
$listing = null;
$rows = [];
$billing = [];
try {
    $listing = Pagination::fx_paginate($pdo, 'SELECT COUNT(*) FROM Requestagent' . $where, $args, 12, query: ['p' => $page]);
    $query = $pdo->prepare('SELECT id, username, time, Description, status, type FROM Requestagent' . $where
        . ' ORDER BY CAST(time AS UNSIGNED) DESC, id DESC LIMIT ' . $listing['perPage'] . ' OFFSET ' . $listing['offset']);
    $query->execute($args);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {
        $placeholders = implode(',', array_fill(0, count($rows), '?'));
        try {
            $proofs = $pdo->prepare("SELECT f.* FROM agent_request_finance f JOIN Requestagent r ON r.id=CONVERT(f.user_id USING utf8mb4) COLLATE utf8mb4_unicode_ci
                AND BINARY r.time=BINARY CAST(f.requested_at AS CHAR) WHERE r.id IN ($placeholders)");
            $proofs->execute(array_column($rows, 'id'));
            foreach ($proofs->fetchAll(PDO::FETCH_ASSOC) as $proof) $billing[$proof['user_id'] . ':' . $proof['requested_at']] = $proof;
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
        }
    }
} catch (Throwable $exception) {
    $listing = null;
    error_log('[web representative requests] ' . $exception::class);
    http_response_code(503);
}
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>درخواست‌های نمایندگی | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-page-title">
        <h1>درخواست‌های نمایندگی</h1>
        <a class="btn btn-outline" href="workspace.php?area=customers"><?= Icons::icon('arrow-right') ?> کاربران و پشتیبانی</a>
    </header>
    <p class="aw-note">هزینهٔ ثبت‌شده، وضعیت بررسی و نتیجهٔ هر درخواست را اینجا ببینید.</p>
    <form method="get" class="aw-card aw-filter">
        <label>جست‌وجوی متقاضی<input type="search" name="q" maxlength="150" value="<?= $escape($search) ?>" placeholder="شناسهٔ تلگرام یا نام کاربری"></label>
        <label>وضعیت درخواست<select name="status" data-native-select>
            <?php foreach (['all' => ['همهٔ وضعیت‌ها']] + $statuses as $value => [$label]): ?>
                <option value="<?= $value ?>"<?= $status === $value ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select></label>
        <button type="submit" class="btn btn-outline"><?= Icons::icon('search') ?> اعمال فیلتر</button>
    </form>
    <?php if ($feedback): ?><p role="status" class="aw-notice <?= $feedback[1] ? 'aw-notice--success' : 'aw-notice--error' ?>"><?= $escape($feedback[0]) ?></p><?php endif; ?>
    <?php if ($listing === null): ?>
        <p class="aw-notice aw-notice--error" role="alert">دریافت درخواست‌ها ممکن نشد.</p>
    <?php elseif ($rows === []): ?>
        <p class="aw-card">درخواستی با این فیلترها پیدا نشد.</p>
    <?php else: ?>
        <div class="panel-directory__grid">
            <?php foreach ($rows as $item):
                [$label, $state] = $statuses[$item['status']] ?? ['نامشخص', 'unknown'];
                $type = ['n' => 'نماینده عادی', 'n2' => 'نماینده پیشرفته'][$item['type']] ?? '';
                $proof = $billing[$item['id'] . ':' . $item['time']] ?? null;
                $timestamp = preg_match('/^[0-9]{9,10}$/D', (string) $item['time']) ? (int) $item['time'] : 0;
            ?>
                <article class="aw-card aw-guide-card aw-agent-card">
                    <div class="aw-agent-card__heading">
                        <h2><bdi><?= $escape(empty($item['username']) || $item['username'] === 'none' ? $item['id'] : '@' . ltrim($item['username'], '@')) ?></bdi></h2>
                        <span class="aw-status" data-state="<?= $state ?>"><?= $label ?></span>
                    </div>
                    <p class="aw-note">شناسهٔ تلگرام <bdi><?= $escape($item['id']) ?></bdi>
                        <?php if ($timestamp > 0): ?> · <bdi><?= $escape(jdate('Y/m/d H:i', $timestamp)) ?></bdi><?php endif; ?>
                        <?php if ($type !== ''): ?> · <?= $type ?><?php endif; ?>
                    </p>
                    <?php if (trim((string) $item['Description']) !== ''): ?>
                        <details class="aw-detail"><summary>متن درخواست</summary><p dir="auto"><?= nl2br($escape($item['Description'])) ?></p></details>
                    <?php endif; ?>
                    <p class="aw-note">هزینهٔ درخواست <strong><?= isset($proof['paid_amount']) ? Pagination::fx_persian_num(number_format((int)$proof['paid_amount'])) . ' تومان' : 'ثبت تاریخی ندارد' ?></strong></p>
                    <?php if (!empty($proof['decided_by'])): ?>
                        <p class="aw-note">بررسی‌کننده <bdi><?= $escape($proof['decided_by']) ?></bdi> · <?= $escape(jdate('Y/m/d H:i', $proof['decided_at'])) ?></p>
                        <?php if (!empty($proof['decision_reason'])): ?><p>دلیل تصمیم · <?= $escape($proof['decision_reason']) ?></p><?php endif; ?>
                        <?php if (!empty($proof['evidence'])): ?><p>مرجع مبلغ اولیه · <?= $escape($proof['evidence']) ?></p><?php endif; ?>
                    <?php endif; ?>
                    <?php if ($item['status'] === 'waiting'): ?>
                    <details class="aw-detail"><summary>بررسی و ثبت تصمیم</summary>
                    <form method="post" class="aw-form" onsubmit="return confirm('تصمیم نهایی برای همین درخواست ثبت شود؟');">
                        <?= Csrf::fx_csrf_field() ?>
                        <input type="hidden" name="id" value="<?= $escape($item['id']) ?>">
                        <input type="hidden" name="token" value="<?= $escape($proof['token'] ?? AgentRequests::legacyToken((string)$item['id'], (string)$item['time'])) ?>">
                        <label class="aw-field">دلیل تصمیم (اختیاری)<textarea name="reason" maxlength="500" rows="2"></textarea></label>
                        <?php if (!$proof): ?>
                            <p>برای رد درخواست قدیمی، مبلغ برداشت اولیه را از سند مالی بررسی کنید.</p>
                            <label class="aw-field">مبلغ مستند برای استرداد (تومان)<input type="number" min="0" step="1" name="legacy_amount"></label>
                            <label class="aw-field">مرجع سند<input name="evidence" maxlength="500"></label>
                        <?php endif; ?>
                        <div class="aw-filter__actions">
                            <button class="btn btn-primary" name="decision" value="accept">پذیرش نمایندگی</button>
                            <button class="btn btn-soft-danger" name="decision" value="reject">رد و بازگشت هزینه</button>
                        </div>
                    </form></details>
                    <?php endif; ?>
                    <a class="btn btn-outline" href="user.php?id=<?= rawurlencode((string) $item['id']) ?>">پروندهٔ کاربر</a>
                </article>
            <?php endforeach; ?>
        </div>
        <?= Pagination::fx_pager_html($listing['page'], $listing['pages'], $listing['total'], count($rows), 'agent_requests.php', ['status' => $status, 'q' => $search], pageSize: $listing['perPage']) ?>
    <?php endif; ?>
</div></main></div></body></html>
