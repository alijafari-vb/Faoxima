<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelConfirmation;
use Faoxima\Core\Cron\Crontab;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

$admin = PanelAccess::current();
$sections = PanelSettings::sections();
$selected = is_string($_GET['section'] ?? null) && isset($sections[$_GET['section']]) ? $_GET['section'] : 'bot';
$section = $sections[$selected];
[$title, $description, $store, $sensitive, $fields] = $section;
$_SESSION['panel_settings_key'] ??= bin2hex(random_bytes(32));
$sessionKey = $_SESSION['panel_settings_key'];
$flash = $_SESSION['panel_settings_flash'] ?? null;
unset($_SESSION['panel_settings_flash']);
$error = '';
$values = [];
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_array($_POST['settings'] ?? null) || !is_string($_POST['revision'] ?? null)) {
            throw new InvalidArgumentException('فرم ارسال‌شده معتبر نیست.');
        }
        if ($sensitive) {
            PanelConfirmation::verify($pdo, $admin, $_POST['confirm_password'] ?? null);
        }
        $count = PanelSettings::save($pdo, $selected, $section, $_POST['settings'], $_POST['revision'], $sessionKey, $admin);
        if ($count > 0) {
            try {
                PanelSettings::clearCache($store);
            } catch (Throwable $exception) {
                error_log('[panel settings cache] ' . $exception::class);
            }
        }
        $_SESSION['panel_settings_flash'] = $count === 0 ? 'مقدار جدیدی برای ذخیره ثبت نشد.' : 'تنظیمات ذخیره شد.';
        header('Location: settings.php?section=' . rawurlencode($selected), true, 303);
        exit;
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
    http_response_code(422);
} catch (Throwable $exception) {
    error_log('[panel settings save] ' . $exception::class . ' ' . $exception->getCode());
    $error = 'ذخیرهٔ تنظیمات ممکن نشد. جزئیات در سوابق خطای سرور ثبت شده است.';
    http_response_code(503);
}
try {
    $values = PanelSettings::values($pdo, $section);
} catch (Throwable $exception) {
    error_log('[panel settings read] ' . $exception::class . ' ' . $exception->getCode());
    $error = 'دریافت تنظیمات ممکن نشد.';
}
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>مرکز تنظیمات | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=workspace1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=1">
    <script src="js/theme.js?v=workspace1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-hero">
        <div class="aw-hero__identity"><span class="aw-hero__mark"><?= Icons::icon('gear') ?></span>
            <div><h1>مرکز تنظیمات</h1><p>پیکربندی ربات، مینی‌اپ، پرداخت و کارهای دوره‌ای</p></div></div>
        <a class="btn btn-outline" href="activity.php?activity_source=panel_settings"><?= Icons::icon('clock') ?> سوابق تغییر تنظیمات</a>
    </header>
    <nav class="aw-tabs" aria-label="دسته‌بندی تنظیمات">
        <?php foreach ($sections as $key => [$label]): ?>
            <a href="settings.php?section=<?= $escape($key) ?>"<?= $key === $selected ? ' aria-current="page"' : '' ?>><?= $escape($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($flash !== null): ?><p class="aw-notice aw-notice--success" role="status"><?= $escape($flash) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($values !== []): ?>
    <form class="aw-card aw-form" method="post" autocomplete="off">
        <header class="aw-card__head"><div><h2><?= $escape($title) ?></h2><p><?= $escape($description) ?></p></div></header>
        <?= Csrf::fx_csrf_field() ?>
        <input type="hidden" name="revision" value="<?= $escape(PanelSettings::revision($values, $sessionKey)) ?>">
        <?php if ($selected === 'reporting'): ?>
            <p class="aw-note">تغییر گروه، شناسهٔ تاپیک‌های قبلی را پاک می‌کند. بعد از ذخیره، شناسهٔ تاپیک‌های گروه تازه را وارد کنید.</p>
        <?php elseif ($selected === 'keys'): ?>
            <p class="aw-note">مقدار کلیدهای فعلی نمایش داده نمی‌شود. فیلدهای خالی کلیدهای موجود را حفظ می‌کنند.</p>
        <?php elseif ($selected === 'schedule'): ?>
            <p class="aw-note">روشن‌کردن پاک‌سازی به Cron اجازه می‌دهد اشتراک‌های واجد شرایط را طبق مهلت تنظیم‌شده حذف کند.</p>
        <?php endif; ?>
        <div class="aw-field-grid">
        <?php foreach (array_intersect_key($fields, $values) as $field => [$type, $label, $limits]):
            $name = 'settings[' . $field . ']';
            $value = $values[$field];
            if ($type === 'flags' || $type === 'role_money'):
        ?>
            <fieldset class="aw-card aw-field"><legend><?= $escape($label) ?></legend><div class="aw-field-grid">
            <?php
                $subFields = $type === 'flags' ? $limits : PanelSettings::ROLES;
                $subValues = $type === 'flags' ? Crontab::normalizeCronStatus($value) : PanelSettings::roleAmounts($value);
                foreach ($subFields as $sub => $item):
                    $subName = $name . '[' . $sub . ']';
            ?>
                <label class="aw-field"><?= $escape($item) ?>
                <?php if ($type === 'flags'): ?>
                    <select name="<?= $escape($subName) ?>" data-native-select>
                        <option value="1" <?= !empty($subValues[$sub]) ? 'selected' : '' ?>>فعال</option>
                        <option value="0" <?= empty($subValues[$sub]) ? 'selected' : '' ?>>غیرفعال</option>
                    </select>
                <?php else: ?>
                    <input name="<?= $escape($subName) ?>" value="<?= $escape($subValues[$sub]) ?>" dir="ltr" inputmode="numeric" maxlength="10" required>
                <?php endif; ?>
                </label>
            <?php endforeach; ?>
            </div></fieldset>
        <?php else: ?>
            <label class="aw-field"><span><?= $escape($label) ?></span>
            <?php if ($type === 'select'): ?>
                <select name="<?= $escape($name) ?>" data-native-select>
                    <?php if (!array_key_exists((string) $value, $limits)): ?><option value="">بدون تغییر</option><?php endif; ?>
                    <?php foreach ($limits as $option => $item): ?>
                        <option value="<?= $escape($option) ?>"<?= (string) $value === (string) $option ? ' selected' : '' ?>><?= $escape($item) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php elseif ($type === 'secret'): ?>
                <input type="password" dir="ltr" name="<?= $escape($name) ?>" autocomplete="new-password" maxlength="<?= (int) $limits ?>">
                <small><?= $value !== null && $value !== '' && $value !== '0' ? 'کلید ثبت شده است' : 'کلیدی ثبت نشده است' ?></small>
            <?php else: ?>
                <input type="text" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>" dir="ltr" maxlength="<?= $type === 'number' ? 10 : (int) $limits ?>"<?= $type === 'number' ? ' inputmode="numeric"' : '' ?>>
                <?php if ($type === 'number'): ?><small><bdi><?= $escape($limits[0]) ?> – <?= $escape($limits[1]) ?></bdi></small><?php endif; ?>
            <?php endif; ?>
            </label>
        <?php endif; endforeach; ?>
        </div>
        <?php if (array_diff_key($fields, $values) !== []): ?>
            <p class="aw-note">برخی گزینه‌ها در ساختار فعلی پایگاه داده موجود نیستند.</p>
        <?php endif; ?>
        <footer>
            <?php if ($sensitive): ?><label class="aw-field">رمز عبور فعلی پنل
                <input type="password" name="confirm_password" autocomplete="current-password" maxlength="1024" required dir="ltr">
            </label><?php endif; ?>
            <button type="submit" class="btn btn-primary"><?= Icons::icon('save') ?> ذخیرهٔ تنظیمات</button>
        </footer>
    </form>
    <?php endif; ?>
</div></main></div></body></html>
