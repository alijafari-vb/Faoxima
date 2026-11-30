<?php

use Faoxima\Admin\Web\Support\Csrf;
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
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>سلامت موقعیت‌ها</title>
    <link rel="stylesheet" href="css/theme.css">
    <script src="js/theme.js?v=dark62" defer></script>
</head>
<body>
<section id="container">
    <?php require __DIR__ . '/header.php'; ?>
    <main id="main-content" class="fx-page-list">
        <div class="wrapper fx-page-list">
            <header class="page-head">
                <div>
                    <h1 class="page-head__title">سلامت موقعیت‌ها</h1>
                    <p class="page-head__sub">آخرین آزمون دسترسی شبکه، سفارش‌های باز و صف تمدید هر پنل</p>
                </div>
                <a class="btn btn-outline" href="service.php?state=open">عملیات معلق</a>
            </header>
            <div class="card">
                <?php if ($error): ?>
                    <p role="alert">دادهٔ پایش در دسترس نیست. وضعیت نصب پایگاه داده را بررسی کنید.</p>
                <?php elseif ($panels === []): ?>
                    <p>هنوز موقعیتی ثبت نشده است.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="app-table">
                            <thead><tr><th scope="col">موقعیت</th><th scope="col">فروش</th><th scope="col">شبکه</th>
                                <th scope="col">آخرین آزمون</th><th scope="col">آخرین اتصال موفق</th><th scope="col">سفارش باز</th><th scope="col">صف تمدید</th></tr></thead>
                            <tbody>
                            <?php foreach ($panels as $panel): ?>
                                <tr>
                                    <td><?= $escape($panel['name_panel']) ?></td>
                                    <td><?= $panel['status'] === 'active' ? 'باز' : 'غیرفعال' ?></td>
                                    <td><?= $panel['checked_at'] === null ? 'نمونه‌ای ثبت نشده' : ((int) $panel['reachable'] === 1 ? 'در دسترس' : 'آزمون ناموفق') ?></td>
                                    <td><bdi><?= $escape($when($panel['checked_at'])) ?></bdi></td>
                                    <td><bdi><?= $escape($when($panel['successful_at'])) ?></bdi></td>
                                    <td><?= (int) $panel['delivery_waiting'] ?></td>
                                    <td><?= (int) $panel['renewals'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="muted">نتیجه بر اساس آخرین اجرای پایش شبکه است. وضعیت تحویل سفارش را از صف عملیات پیگیری کنید.</p>
                <?php endif; ?>
            </div>
        </div>
    </main>
</section>
</body>
</html>
