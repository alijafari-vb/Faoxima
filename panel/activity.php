<?php

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
if (!$pdo instanceof PDO) {
    http_response_code(503);
    exit;
}
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
require_once dirname(__DIR__) . '/jdf.php';

$adminWebPage = 'activity.php';
$activityDirectory = true;
$activityUser = $activityInvoice = '';
$activityPath = 'activity.php';
$activityScope = [];
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>سوابق فعالیت‌ها | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=filterdrawer111">
    <link rel="stylesheet" href="css/activity.css?v=3">
    <script src="js/theme.js?v=appearance1" defer></script>
</head>
<body>
<div id="container">
    <?php require __DIR__ . '/header.php'; ?>
    <main id="main-content">
        <div class="wrapper">
            <nav class="panel-directory__head" aria-label="مسیر صفحه"><a class="text-link" href="workspace.php?area=monitoring"><?= Icons::icon('arrow-right') ?> گزارش و نظارت</a></nav>
            <nav class="fx-ops-tabs" aria-label="نمایش سریع سوابق">
                <a href="activity.php"<?= $_GET === [] ? ' aria-current="page"' : '' ?>>همهٔ رویدادها</a>
                <?php foreach (ActivityHistory::GROUPS as $key => [$label]): ?>
                    <a href="activity.php?activity_group=<?= $key ?>#activity-history"<?= ($_GET['activity_group'] ?? '') === $key ? ' aria-current="page"' : '' ?>><?= $label ?></a>
                <?php endforeach; ?>
                <a href="activity.php?activity_state=review#activity-history"<?= ($_GET['activity_state'] ?? '') === 'review' ? ' aria-current="page"' : '' ?>>نیازمند بررسی</a>
            </nav>
            <?php require __DIR__ . '/lib/activity/timeline.php'; ?>
        </div>
    </main>
</div>
</body>
</html>
