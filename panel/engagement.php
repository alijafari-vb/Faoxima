<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\PanelEngagement;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelConfirmation;
use Faoxima\Services\Subscriptions\ServiceSearch;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}
require_once dirname(__DIR__) . '/botapi.php';

$section = ($_GET['section'] ?? '') === 'departments' ? 'departments' : 'channels';
$isChannel = $section === 'channels';
$link = 'engagement.php?section=' . $section;
$title = $isChannel ? 'کانال‌های عضویت' : 'بخش‌های پشتیبانی';
$targetLabel = $isChannel ? 'نام کاربری یا شناسهٔ کانال' : 'شناسهٔ عددی مسئول';
$_SESSION['panel_engagement_key'] ??= bin2hex(random_bytes(32));
$key = $_SESSION['panel_engagement_key'];
$flash = $_SESSION['panel_engagement_flash'] ?? null;
unset($_SESSION['panel_engagement_flash']);
$error = '';
$edit = ServiceSearch::numericId($_GET['id'] ?? null);
$editing = null;
$rows = [];
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $admin = PanelAccess::current();
        PanelConfirmation::verify($pdo, $admin, $_POST['confirm_password'] ?? null);
        PanelEngagement::save($pdo, $section, $_POST, $admin, $key, (string) (ServiceSearch::numericId(explode(':', (string) ($APIKEY ?? ''))[0]) ?? ''));
        $_SESSION['panel_engagement_flash'] = ($_POST['action'] ?? '') === 'remove' ? 'مورد انتخاب‌شده حذف شد.' : 'تغییرات ذخیره شد.';
        header('Location: ' . $link, true, 303);
        exit;
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
    http_response_code(422);
} catch (Throwable $exception) {
    error_log('[panel engagement change] ' . $exception::class);
    $error = 'ذخیرهٔ تغییر امکان‌پذیر نبود.';
    http_response_code(503);
}
try {
    $rows = PanelEngagement::rows($pdo, $section);
    $editing = $edit === null ? null : (array_column($rows, null, 'id')[$edit] ?? null);
    if ($edit !== null && $editing === null && $error === '') {
        http_response_code(404);
        $error = 'مورد انتخاب‌شده پیدا نشد.';
    }
} catch (Throwable $exception) {
    error_log('[panel engagement list] ' . $exception::class);
    $error = 'دریافت فهرست ممکن نشد.';
    http_response_code(503);
}
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($title) ?> | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=workspace1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=1">
    <script src="js/theme.js?v=workspace1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-hero">
        <div class="aw-hero__identity"><span class="aw-hero__mark"><?= Icons::icon('users') ?></span>
            <div><h1>عضویت و پشتیبانی</h1><p>الزام عضویت در کانال‌ها و مسیر رسیدگی به تیکت‌ها</p></div></div>
        <a class="btn btn-outline" href="tickets.php"><?= Icons::icon('comment-dots') ?> تیکت‌ها</a>
    </header>
    <nav class="aw-tabs" aria-label="تنظیمات عضویت و پشتیبانی">
        <a href="engagement.php?section=channels"<?= $isChannel ? ' aria-current="page"' : '' ?>>کانال‌های عضویت</a>
        <a href="engagement.php?section=departments"<?= !$isChannel ? ' aria-current="page"' : '' ?>>بخش‌های پشتیبانی</a>
    </nav>
    <?php if ($flash !== null): ?><p class="aw-notice aw-notice--success" role="status"><?= $escape($flash) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <section class="aw-card">
        <header class="aw-card__head"><div><h2><?= $escape($title) ?></h2>
            <p><?= $isChannel ? 'عضویت در این کانال‌ها طبق قواعد ربات بررسی می‌شود.' : 'تیکت‌های جدید طبق بخش انتخابی به مسئول همان بخش ارجاع می‌شوند.' ?></p></div>
            <?php if ($editing !== null): ?><a href="<?= $escape($link) ?>" class="btn btn-outline">افزودن مورد جدید</a><?php endif; ?>
        </header>
        <?php if ($rows === []): ?><p class="aw-note">موردی برای نمایش وجود ندارد.</p><?php else: ?>
        <div class="aw-table-wrap"><table class="aw-table">
            <thead><tr><th>عنوان</th><th><?= $escape($targetLabel) ?></th><th>مدیریت</th></tr></thead>
            <tbody><?php foreach ($rows as $row): ?>
                <tr><td><?= $escape($row['title']) ?></td><td><bdi><?= $escape($row['target']) ?></bdi></td>
                    <td><a href="<?= $escape($link . '&id=' . $row['id']) ?>" aria-label="<?= $escape('ویرایش ' . $row['title']) ?>">ویرایش</a></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </section>
    <form method="post" class="aw-card aw-form">
        <header class="aw-card__head"><h2><?= $editing === null ? ($isChannel ? 'افزودن کانال' : 'افزودن بخش') : $escape('ویرایش ' . $editing['title']) ?></h2></header>
        <?= Csrf::fx_csrf_field() ?>
        <input type="hidden" name="id" value="<?= $escape($editing['id'] ?? '') ?>">
        <input type="hidden" name="revision" value="<?= $escape(PanelEngagement::revision($editing, $key)) ?>">
        <div class="aw-field-grid">
            <label class="aw-field">عنوان <input name="title" maxlength="160" value="<?= $escape($editing['title'] ?? '') ?>" required></label>
            <label class="aw-field"><?= $escape($targetLabel) ?> <input name="target" maxlength="180" dir="ltr" value="<?= $escape($editing['target'] ?? '') ?>" required>
                <small><?= $isChannel ? 'پیش از افزودن کانال، ربات را در آن مدیر کنید.' : 'شناسهٔ یکی از حساب‌های مدیریتی ثبت‌شده را وارد کنید.' ?></small></label>
            <?php if ($isChannel): ?>
                <label class="aw-field">لینک عضویت <input name="invite" type="url" dir="ltr" maxlength="200" placeholder="https://t.me/…" <?= $editing === null ? 'required' : '' ?>>
                    <?php if ($editing !== null): ?><small>برای حفظ لینک فعلی، این فیلد را خالی بگذارید.</small><?php endif; ?></label>
            <?php endif; ?>
        </div>
        <footer>
            <label class="aw-field">رمز عبور فعلی پنل <input name="confirm_password" type="password" dir="ltr" maxlength="1024" autocomplete="current-password" required></label>
            <button type="submit" name="action" value="save" class="btn btn-primary"><?= Icons::icon('save') ?> ذخیره</button>
        </footer>
    </form>
    <?php if ($editing !== null): ?>
        <details class="aw-card aw-detail"><summary><?= $isChannel ? 'لغو الزام عضویت' : 'حذف بخش پشتیبانی' ?></summary>
            <form method="post" class="aw-form">
                <?= Csrf::fx_csrf_field() ?>
                <input type="hidden" name="id" value="<?= $escape($editing['id']) ?>">
                <input type="hidden" name="revision" value="<?= $escape(PanelEngagement::revision($editing, $key)) ?>">
                <p class="aw-note"><?= $isChannel ? 'با حذف این کانال، عضویت در آن دیگر الزامی نیست.' : 'این بخش از تیکت‌های جدید حذف می‌شود. سوابق تیکت‌های قبلی در دسترس می‌ماند.' ?></p>
                <footer><label class="aw-field">رمز عبور فعلی پنل <input name="confirm_password" type="password" dir="ltr" maxlength="1024" autocomplete="current-password" required></label>
                    <button class="btn btn-outline" type="submit" name="action" value="remove"><?= Icons::icon('trash') ?> حذف</button></footer>
            </form>
        </details>
    <?php endif; ?>
</div></main>
</div></body></html>
