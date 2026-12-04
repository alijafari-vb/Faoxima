<?php

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Cron\Monitoring\PanelHealth;

require_once __DIR__ . '/../src/bootstrap.php';
Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/lib/ad_boot.php';
if (!$pdo instanceof PDO) {
    http_response_code(503);
    exit;
}
require_once __DIR__ . '/../jdf.php';
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
header('Cache-Control: no-store');
$adminWebPage = 'service_health.php';

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$when = static fn (mixed $value): string => empty($value) ? '—' : jdate('Y/m/d H:i', (int) $value);
$error = false;
try {
    $panels = PanelHealth::listing($pdo);
} catch (Throwable $exception) {
    $panels = [];
    $error = true;
    error_log('[panel health] listing failed: ' . $exception::class);
}
$checks = ['success' => 0, 'failed' => 0, 'stale' => 0, 'waiting' => 0];
foreach ($panels as &$panel) {
    $panel['network_state'] = PanelHealth::sampleState($panel, time());
    $checks[$panel['network_state']]++;
}
unset($panel);
$networkLabels = ['success' => 'آزمون موفق', 'stale' => 'نیاز به بررسی', 'failed' => 'آزمون ناموفق', 'waiting' => 'بدون نمونه'];
$num = static fn (mixed $value): string => Pagination::fx_persian_num(number_format((int) $value));
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>سلامت موقعیت‌ها</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/activity.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body>
<section id="container">
    <?php require __DIR__ . '/header.php'; ?>
    <main id="main-content" class="fx-page-list">
        <div class="wrapper fx-page-list">
            <header class="fx-ops-heading">
                <div class="fx-activity__heading">
                    <span class="fx-activity__symbol"><?= Icons::icon('chart-bar') ?></span>
                    <div><h1>سلامت موقعیت‌ها</h1><p>نتیجهٔ آزمون اتصال و صف عملیات هر موقعیت. نمونه‌های قدیمی‌تر از <?= (int)(PanelHealth::FRESH_SECONDS / 60) ?> دقیقه نیاز به بررسی دارند.</p></div>
                </div>
                <a class="btn btn-outline" href="service.php?state=open"><?= Icons::icon('list') ?> عملیات معلق</a>
            </header>
            <?php if ($error): ?>
                <p class="fx-activity__empty" role="alert">دادهٔ پایش در دسترس نیست. وضعیت اتصال پایگاه داده را بررسی کنید.</p>
            <?php elseif ($panels === []): ?>
                <p class="fx-activity__empty" role="status">هنوز موقعیتی ثبت نشده است.</p>
            <?php else: ?>
                <dl class="fx-health-totals">
                    <?php foreach ($networkLabels as $state => $label): ?>
                        <div><dt><span class="fx-ops-badge" data-result="<?= $state ?>"><?= $label ?></span></dt><dd><?= $num($checks[$state]) ?></dd></div>
                    <?php endforeach; ?>
                </dl>
                <div class="fx-health-grid">
                    <?php foreach ($panels as $panel): ?>
                        <article class="fx-health-panel">
                            <header>
                                <div><h2><?= $escape($panel['name_panel']) ?></h2><span><bdi><?= $escape($panel['type']) ?></bdi> · <?= $panel['status'] === 'active' ? 'فروش فعال' : 'فروش غیرفعال' ?></span></div>
                                <span class="fx-ops-badge" data-result="<?= $panel['network_state'] ?>"><?= $networkLabels[$panel['network_state']] ?></span>
                            </header>
                            <dl>
                                <div><dt>آخرین آزمون</dt><dd><bdi><?= $escape($when($panel['checked_at'])) ?></bdi></dd></div>
                                <div><dt>آخرین اتصال موفق</dt><dd><bdi><?= $escape($when($panel['successful_at'])) ?></bdi></dd></div>
                                <div><dt>سفارش باز</dt><dd><?= $num($panel['delivery_waiting']) ?></dd></div>
                                <div><dt>صف تمدید</dt><dd><?= $num($panel['renewals']) ?></dd></div>
                            </dl>
                            <a class="btn btn-outline btn-sm" href="subscriptions.php?panel=<?= rawurlencode($panel['name_panel']) ?>">اشتراک‌های این موقعیت <?= Icons::icon('chevron-left') ?></a>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </main>
</section>
</body>
</html>
