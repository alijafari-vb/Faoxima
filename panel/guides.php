<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\ConnectionGuides;
use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Services\Subscriptions\ServiceSearch;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

$search = is_string($_GET['q'] ?? null) && strlen($_GET['q']) <= 150 ? trim($_GET['q']) : '';
$id = ServiceSearch::numericId($_GET['id'] ?? null);
$page = is_scalar($_GET['p'] ?? null) ? min(100000, (int) $_GET['p']) : 1;
$adding = !empty($_GET['new']);
$base = 'guides.php' . ($search === '' ? '' : '?q=' . rawurlencode($search));
$url = static fn (string $suffix): string => $base . ($search === '' ? '?' : '&') . $suffix;
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$key = $_SESSION['panel_guides_key'] ??= bin2hex(random_bytes(32));
$notice = $_SESSION['panel_guides_notice'] ?? '';
unset($_SESSION['panel_guides_notice']);
$error = '';
$guide = null;
$listing = null;
$posted = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
try {
    if ($posted) {
        ConnectionGuides::save($pdo, $_POST, $key, (string) PanelAccess::current()['id_admin']);
        $_SESSION['panel_guides_notice'] = ($_POST['action'] ?? '') === 'remove' ? 'راهنما حذف شد.' : 'راهنما ذخیره شد.';
        header('Location: ' . $base, true, 303);
        exit;
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
    http_response_code(422);
} catch (Throwable $exception) {
    error_log('[web connection guides change] ' . $exception::class);
    $error = 'ذخیرهٔ تغییر امکان‌پذیر نبود.';
    http_response_code(503);
}
try {
    $guide = $id === null ? null : ConnectionGuides::find($pdo, $id);
    if ($id !== null && $guide === null && $error === '') {
        $error = 'راهنمای انتخاب‌شده پیدا نشد.';
        http_response_code(404);
    }
    if ($guide === null && !$adding) {
        $listing = ConnectionGuides::listing($pdo, $search, $page);
    }
} catch (Throwable $exception) {
    error_log('[web connection guides view] ' . $exception::class);
    $error = 'دریافت راهنماها ممکن نشد.';
    http_response_code(503);
}

$editing = $guide !== null || $adding;
$values = $guide ?? [];
if ($posted && ($_POST['action'] ?? '') === 'save') {
    foreach (['name_os', 'category', 'Description_os', 'Media_os', 'type_Media_os', 'app_title', 'app_link'] as $field) {
        if (is_string($_POST[$field] ?? null)) {
            $values[$field] = $_POST[$field];
        }
    }
}
$revision = $posted && is_string($_POST['revision'] ?? null) ? $_POST['revision'] : PanelSettings::revision($guide ?? [], $key);
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>راهنماهای اتصال | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-page-title">
        <h1><?= $guide !== null ? 'ویرایش راهنما' : ($adding ? 'افزودن راهنما' : 'راهنماهای اتصال') ?></h1>
        <?php if ($editing): ?>
            <a href="<?= $escape($base) ?>" class="btn btn-outline"><?= Icons::icon('arrow-right') ?> فهرست راهنماها</a>
        <?php else: ?>
            <a href="<?= $escape($url('new=1')) ?>" class="btn btn-primary"><?= Icons::icon('plus') ?> افزودن راهنما</a>
        <?php endif; ?>
    </header>
    <?php if ($notice !== ''): ?><p class="aw-notice aw-notice--success" role="status"><?= $escape($notice) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($editing): ?>
        <div class="aw-workbench">
            <aside class="aw-card">
                <h2>نمایش در بات</h2>
                <p class="aw-note">در حالت دسته‌بندی، دسته در منوی راهنما و نام در فهرست همان دسته دیده می‌شود.</p>
                <a class="text-link" href="settings.php?section=app">تنظیم دسته‌بندی بات</a>
            </aside>
            <div class="aw-guide-editor">
                <form method="post" class="aw-card aw-form">
                    <?= Csrf::fx_csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $escape($guide['id'] ?? '') ?>">
                    <input type="hidden" name="revision" value="<?= $escape($revision) ?>">
                    <div class="aw-field-grid">
                        <label class="aw-field">نام راهنما<input name="name_os" required maxlength="149" value="<?= $escape($values['name_os'] ?? '') ?>"></label>
                        <label class="aw-field">دسته<input name="category" required maxlength="149" value="<?= $escape($values['category'] ?? '') ?>"></label>
                    </div>
                    <label class="aw-field">متن راهنما<textarea name="Description_os" rows="8" maxlength="16000"><?= $escape($values['Description_os'] ?? '') ?></textarea></label>
                    <div class="aw-field-grid">
                        <label class="aw-field">نوع رسانه<select name="type_Media_os" data-native-select>
                            <?php foreach (ConnectionGuides::MEDIA as $value => $label): ?>
                                <option value="<?= $value ?>"<?= ($values['type_Media_os'] ?? '') === $value ? ' selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select></label>
                        <label class="aw-field">شناسهٔ فایل تلگرام<input name="Media_os" maxlength="5000" dir="ltr" value="<?= $escape($values['Media_os'] ?? '') ?>"></label>
                        <label class="aw-field">عنوان دکمهٔ دانلود<input name="app_title" maxlength="200" value="<?= $escape($values['app_title'] ?? '') ?>"></label>
                        <label class="aw-field">لینک دانلود<input name="app_link" type="url" maxlength="2048" dir="ltr" value="<?= $escape($values['app_link'] ?? '') ?>"></label>
                    </div>
                    <footer><button type="submit" class="btn btn-primary" name="action" value="save">ذخیرهٔ راهنما</button></footer>
                </form>
                <?php if ($guide !== null): ?>
                    <details class="aw-card aw-detail">
                        <summary>حذف راهنما</summary>
                        <form method="post" class="aw-form">
                            <?= Csrf::fx_csrf_field() ?>
                            <input type="hidden" name="id" value="<?= $escape($guide['id']) ?>">
                            <input type="hidden" name="revision" value="<?= $escape($revision) ?>">
                            <label><input type="checkbox" name="confirm_remove" value="1" required> حذف «<?= $escape($guide['name_os']) ?>» از منوی راهنما</label>
                            <footer><button type="submit" class="btn btn-soft-danger" name="action" value="remove">حذف راهنما</button></footer>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
        </div>
    <?php elseif ($listing !== null): ?>
        <form method="get" class="aw-card aw-filter">
            <label>جست‌وجو در راهنماها<input type="search" name="q" maxlength="150" value="<?= $escape($search) ?>" placeholder="نام راهنما یا دسته"></label>
            <button type="submit" class="btn btn-outline"><?= Icons::icon('search') ?> جست‌وجو</button>
            <?php if ($search !== ''): ?><a href="guides.php" class="btn btn-outline">پاک‌کردن</a><?php endif; ?>
        </form>
        <?php if ($listing['rows'] === []): ?>
            <p class="aw-card"><?= $search === '' ? 'راهنمای اتصالی ثبت نشده است.' : 'راهنمایی پیدا نشد.' ?></p>
        <?php else: ?>
            <div class="panel-directory__grid">
                <?php foreach ($listing['rows'] as $item): ?>
                    <article class="aw-card aw-guide-card">
                        <p class="aw-note"><?= $escape($item['category']) ?></p>
                        <h2><?= $escape($item['name_os']) ?></h2>
                        <?php if (!empty($item['Media_os']) || !empty($item['app_link'])): ?>
                            <p><?= $escape(!empty($item['Media_os']) ? ConnectionGuides::MEDIA[$item['type_Media_os']] ?? 'رسانه' : '') ?>
                                <?= !empty($item['Media_os']) && !empty($item['app_link']) ? ' · ' : '' ?>
                                <?= !empty($item['app_link']) ? 'لینک دانلود' : '' ?></p>
                        <?php endif; ?>
                        <a href="<?= $escape($url('id=' . rawurlencode((string) $item['id']))) ?>" class="btn btn-outline">ویرایش راهنما</a>
                    </article>
                <?php endforeach; ?>
            </div>
            <?= Pagination::fx_pager_html($listing['page'], $listing['pages'], $listing['count'], count($listing['rows']), 'guides.php', ['q' => $search], pageSize: ConnectionGuides::PAGE_SIZE) ?>
        <?php endif; ?>
    <?php endif; ?>
</div></main></div></body></html>
