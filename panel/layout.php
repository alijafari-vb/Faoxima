<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);

$editors = [
    ['keyboard.php', 'keyboard', 'کیبورد اصلی', 'ترتیب، نمایش و رنگ دکمه‌های منوی اصلی تلگرام'],
    ['account_layout.php', 'wallet', 'چیدمان حساب', 'دکمه‌های حساب کاربری و کیف پول'],
    ['service_keyboard.php', 'sliders', 'دکمه‌های بخش‌های ربات', 'دکمه‌های اشتراک، پشتیبانی و پرداخت'],
];
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>چیدمان ربات | فاکسیما</title>
<link rel="stylesheet" href="css/theme.css?v=contrast1"><link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
<script src="js/theme.js?v=contrast1" defer></script></head><body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-page-title"><h1>چیدمان ربات</h1>
        <a class="btn btn-outline" href="textbot.php"><?= Icons::icon('text') ?> متن‌های ربات</a></header>
    <div class="aw-report-grid">
        <?php foreach ($editors as [$url, $icon, $label, $description]): ?>
            <a class="aw-card aw-metric" href="<?= $url ?>">
                <span class="aw-metric__icon"><?= Icons::icon($icon) ?></span>
                <span><strong><?= $label ?></strong><span class="aw-metric__label"><?= $description ?></span></span>
            </a>
        <?php endforeach; ?>
    </div>
</div></main></div></body></html>
