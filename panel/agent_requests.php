<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Subscriptions\ServiceSearch;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
require_once dirname(__DIR__) . '/jdf.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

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
try {
    $listing = Pagination::fx_paginate($pdo, 'SELECT COUNT(*) FROM Requestagent' . $where, $args, 12, query: ['p' => $page]);
    $query = $pdo->prepare('SELECT id, username, time, Description, status, type FROM Requestagent' . $where
        . ' ORDER BY CAST(time AS UNSIGNED) DESC, id DESC LIMIT ' . $listing['perPage'] . ' OFFSET ' . $listing['offset']);
    $query->execute($args);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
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
    <link rel="stylesheet" href="css/theme.css?v=workspace1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=2">
    <script src="js/theme.js?v=workspace1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-page-title">
        <h1>درخواست‌های نمایندگی</h1>
        <a class="btn btn-outline" href="workspace.php?area=customers"><?= Icons::icon('arrow-right') ?> کاربران و پشتیبانی</a>
    </header>
    <p class="aw-note">تأیید یا رد درخواست از پیام مدیریتی همان درخواست در بات انجام می‌شود.</p>
    <form method="get" class="aw-card aw-filter">
        <label>جست‌وجوی متقاضی<input type="search" name="q" maxlength="150" value="<?= $escape($search) ?>" placeholder="شناسهٔ تلگرام یا نام کاربری"></label>
        <label>وضعیت درخواست<select name="status" data-native-select>
            <?php foreach (['all' => ['همهٔ وضعیت‌ها']] + $statuses as $value => [$label]): ?>
                <option value="<?= $value ?>"<?= $status === $value ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select></label>
        <button type="submit" class="btn btn-outline"><?= Icons::icon('search') ?> اعمال فیلتر</button>
    </form>
    <?php if ($listing === null): ?>
        <p class="aw-notice aw-notice--error" role="alert">دریافت درخواست‌ها ممکن نشد.</p>
    <?php elseif ($rows === []): ?>
        <p class="aw-card">درخواستی با این فیلترها پیدا نشد.</p>
    <?php else: ?>
        <div class="panel-directory__grid">
            <?php foreach ($rows as $item):
                [$label, $state] = $statuses[$item['status']] ?? ['نامشخص', 'unknown'];
                $type = ['n' => 'نماینده عادی', 'n2' => 'نماینده پیشرفته'][$item['type']] ?? '';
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
                    <a class="btn btn-outline" href="user.php?id=<?= rawurlencode((string) $item['id']) ?>">پروندهٔ کاربر</a>
                </article>
            <?php endforeach; ?>
        </div>
        <?= Pagination::fx_pager_html($listing['page'], $listing['pages'], $listing['total'], count($rows), 'agent_requests.php', ['status' => $status, 'q' => $search], pageSize: $listing['perPage']) ?>
    <?php endif; ?>
</div></main></div></body></html>
