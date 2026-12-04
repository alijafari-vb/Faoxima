<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Core\Cron\Schedules;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
require_once dirname(__DIR__) . '/jdf.php';
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
header('Cache-Control: no-store');

$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$stamp = static fn ($time) => $time ? jdate('Y/m/d H:i', (int) $time) : '—';
$jobs = Schedules::getCronJobDefinitions();
$states = ['pending' => 'در صف', 'claimed' => 'در حال آماده‌سازی', 'running' => 'در حال اجرا',
    'completed' => 'پایان‌یافته', 'uncertain' => 'نیاز به بررسی', 'failed' => 'ناموفق'];
$delivery = ['sent' => 'تحویل‌شده', 'pending' => 'در صف ارسال', 'sending' => 'در حال ارسال',
    'failed' => 'ارسال ناموفق', 'uncertain' => 'نیاز به بررسی'];
$onlyIssues = ($_GET['view'] ?? '') === 'issues';
$where = $onlyIssues ? " WHERE state IN ('uncertain','failed') OR (state IN ('claimed','running') AND lease_expires > 0 AND lease_expires < UNIX_TIMESTAMP())" : '';
$jobRows = $backups = $lastSent = $lastCreated = null;
$lastSuccess = [];
try {
    $jobsPage = Pagination::fx_paginate($pdo, "SELECT COUNT(*) FROM cron_task_state$where", [], 15);
    $jobRows = $pdo->query("SELECT job_key, worker, workers, state, lease_expires, next_attempt_at, UNIX_TIMESTAMP(updated_at) AS changed
        FROM cron_task_state$where ORDER BY updated_at DESC, task_key LIMIT " . $jobsPage['perPage'] . ' OFFSET ' . $jobsPage['offset'])->fetchAll(PDO::FETCH_ASSOC);
    $lastSuccess = $pdo->query("SELECT CONCAT(job_key, '#', worker), UNIX_TIMESTAMP(MAX(updated_at)) FROM cron_task_state
        WHERE state='completed' AND outcome IN ('completed','') GROUP BY job_key, worker")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (PDOException $error) {
    error_log('[maintenance tasks] ' . $error->getCode());
}
try {
    [$lastCreated, $lastSent] = $pdo->query("SELECT UNIX_TIMESTAMP(MAX(created_at)),
        UNIX_TIMESTAMP(MAX(CASE WHEN state='sent' THEN updated_at END)) FROM cron_backup_delivery")->fetch(PDO::FETCH_NUM);
    $backups = $pdo->query('SELECT occurrence, state, attempts, UNIX_TIMESTAMP(updated_at) AS changed
        FROM cron_backup_delivery ORDER BY id DESC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $error) {
    error_log('[maintenance backup] ' . $error->getCode());
}
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>کرون و پشتیبان‌گیری | فاکسیما</title>
<link rel="stylesheet" href="css/theme.css?v=contrast1"><link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
<script src="js/theme.js?v=contrast1" defer></script></head><body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-page-title"><h1>کرون و پشتیبان‌گیری</h1><a class="btn btn-outline" href="service_health.php"><?= Icons::icon('server') ?> سلامت موقعیت‌ها</a></header>
    <section class="aw-card">
        <header class="aw-card__head"><div><h2>تحویل نسخهٔ پشتیبان</h2>
            <?php if ($backups !== null): ?><p>آخرین ساخت نسخهٔ پشتیبان <bdi><?= $lastCreated ? $escape($stamp($lastCreated)) : 'ثبت نشده' ?></bdi></p><p>آخرین تحویل تأییدشده به تلگرام <bdi><?= $lastSent ? $escape($stamp($lastSent)) : 'ثبت نشده' ?></bdi></p><?php endif; ?></div></header>
        <?php if (!$backups): ?><p class="aw-note"><?= $backups === null ? 'سوابق تحویل در دسترس نیست.' : 'هنوز ارسالی ثبت نشده است.' ?></p>
        <?php else: ?><div class="aw-table-wrap"><table class="aw-table aw-records"><thead><tr><th>نوبت پشتیبان‌گیری</th><th>وضعیت ارسال</th><th>تلاش‌ها</th><th>آخرین تغییر</th></tr></thead><tbody>
            <?php foreach ($backups as $row): ?><tr><td data-label="نوبت"><bdi><?= $escape($stamp($row['occurrence'])) ?></bdi></td><td data-label="ارسال"><?= $delivery[$row['state']] ?? 'نامشخص' ?></td>
                <td data-label="تلاش‌ها"><?= Pagination::fx_persian_num($row['attempts']) ?></td><td data-label="آخرین تغییر"><bdi><?= $escape($stamp($row['changed'])) ?></bdi></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
    </section>
    <section class="aw-card">
        <header class="aw-card__head"><h2>وضعیت آخرین اجرای هر کار</h2><a class="text-link" href="settings.php?section=schedule">تنظیمات پایش</a></header>
        <nav class="aw-tabs" aria-label="فیلتر وضعیت اجرا">
            <a href="maintenance.php"<?= !$onlyIssues ? ' aria-current="page"' : '' ?>>همه</a>
            <a href="?view=issues"<?= $onlyIssues ? ' aria-current="page"' : '' ?>>نیازمند پیگیری</a>
        </nav>
        <?php if (!$jobRows): ?><p class="aw-note"><?= $jobRows === null ? 'سوابق اجرا در دسترس نیست.' : 'موردی در این فهرست ثبت نشده است.' ?></p>
        <?php else: ?><div class="aw-table-wrap"><table class="aw-table aw-records"><thead><tr><th>کار</th><th>وضعیت</th><th>آخرین تغییر</th><th>آخرین اجرای موفق</th><th>تلاش بعدی</th></tr></thead><tbody>
            <?php foreach ($jobRows as $row):
                $expired = in_array($row['state'], ['claimed', 'running'], true) && $row['lease_expires'] > 0 && $row['lease_expires'] < time();
            ?><tr><td data-label="کار"><?= $escape($jobs[$row['job_key']]['admin_label'] ?? $row['job_key']) ?>
                <?php if ($row['workers'] > 1): ?><small> · پردازشگر <?= Pagination::fx_persian_num($row['worker']) ?></small><?php endif; ?></td>
                <td data-label="وضعیت"><?= $expired ? 'مهلت اجرا گذشته' : ($states[$row['state']] ?? 'نامشخص') ?></td>
                <td data-label="آخرین تغییر"><bdi><?= $escape($stamp($row['changed'])) ?></bdi></td><td data-label="آخرین اجرای موفق"><bdi><?= $escape(!empty($lastSuccess[$row['job_key'] . '#' . $row['worker']]) ? $stamp($lastSuccess[$row['job_key'] . '#' . $row['worker']]) : 'در سوابق موجود ثبت نشده') ?></bdi></td><td data-label="تلاش بعدی"><bdi><?= $escape($stamp($row['next_attempt_at'])) ?></bdi></td></tr>
            <?php endforeach; ?></tbody></table></div>
            <?= Pagination::fx_pager_html($jobsPage['page'], $jobsPage['pages'], $jobsPage['total'], count($jobRows), 'maintenance.php', $onlyIssues ? ['view'=>'issues'] : [], pageSize: $jobsPage['perPage']) ?>
        <?php endif; ?>
    </section>
</div></main></div></body></html>
