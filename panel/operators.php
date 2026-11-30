<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\PanelOperators;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelConfirmation;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

$admin = PanelAccess::current();
$actor = (string) $admin['id_admin'];
$owner = (string) ($adminnumber ?? '');
$isOwner = $actor === $owner;
$flash = $_SESSION['panel_operator_flash'] ?? null;
unset($_SESSION['panel_operator_flash']);
$error = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        PanelConfirmation::verify($pdo, $admin, $_POST['confirm_password'] ?? null);
        $changedOwnCredentials = PanelOperators::update($pdo, $_POST, $admin, $owner);
        Store::clearCache(['admin']);
        SelectCache::faoxima_bust_bot_selectcache('admin');
        if ($changedOwnCredentials) {
            PanelAccess::endSession();
            header('Location: login.php', true, 303);
            exit;
        }
        $_SESSION['panel_operator_flash'] = 'تغییر حساب مدیریتی ثبت شد.';
        header('Location: operators.php', true, 303);
        exit;
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
    http_response_code(422);
} catch (Throwable $exception) {
    error_log('[panel operators] ' . $exception::class . ' ' . $exception->getCode());
    $error = 'ذخیرهٔ تغییر حساب مدیریتی ممکن نشد.';
    http_response_code(503);
}
$rows = [];
try {
    $rows = PanelOperators::list($pdo, $actor, $isOwner);
} catch (Throwable $exception) {
    $isOwner = false;
    $error = 'دریافت حساب‌های مدیریتی ممکن نشد.';
    error_log('[panel operators list] ' . $exception::class . ' ' . $exception->getCode());
    http_response_code(503);
}
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>حساب‌های مدیریتی | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=workspace1"><link rel="stylesheet" href="css/admin-workspace.css?v=1">
    <script src="js/theme.js?v=workspace1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-hero"><div class="aw-hero__identity"><span class="aw-hero__mark"><?= Icons::icon('user-shield') ?></span>
        <div><h1>حساب‌های مدیریتی</h1><p>نقش‌ها، محدودیت IP و ورود به پنل</p></div></div></header>
    <?php if ($flash !== null): ?><p role="status" class="aw-notice aw-notice--success"><?= $escape($flash) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p role="alert" class="aw-notice aw-notice--error"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($isOwner): $rows[] = ['id_admin' => '', 'username' => '', 'rule' => 'support', 'web_enabled' => 0, 'iplogin' => '']; endif; ?>
    <?php foreach ($rows as $item):
        $existing = $item['id_admin'] !== '';
        $self = $item['id_admin'] === $actor;
        $roleValues = PanelOperators::ROLES;
        $roleValue = strtolower((string) $item['rule']) === 'seller' ? 'Seller' : $item['rule'];
        $ips = json_decode((string) $item['iplogin'], true);
        $ipText = is_array($ips) ? implode(', ', array_filter($ips, 'is_string')) : (string) $item['iplogin'];
    ?>
    <details class="aw-card aw-detail"<?= $self ? ' open' : '' ?>>
        <summary><?= $existing ? '<bdi>' . $escape($item['username'] ?: $item['id_admin']) . '</bdi> · ' . $escape($roleValues[$roleValue] ?? 'مدیر کل') : 'افزودن حساب مدیریتی' ?>
        <?php if ($existing): ?> · <?= $item['web_enabled'] ? 'ورود وب فعال' : 'ورود وب بسته' ?><?php endif; ?></summary>
        <form class="aw-form" action="operators.php" method="post" autocomplete="off">
            <?= Csrf::fx_csrf_field() ?>
            <div class="aw-field-grid">
                <?php if ($existing): ?><input type="hidden" name="id" value="<?= $escape($item['id_admin']) ?>">
                <?php else: ?><label class="aw-field">شناسهٔ تلگرام <input name="id" dir="ltr" inputmode="numeric" maxlength="20" required></label><?php endif; ?>
                <label class="aw-field">نام ورود <input name="username" value="<?= $escape($item['username']) ?>" dir="ltr" maxlength="48" autocomplete="off" required></label>
                <label class="aw-field">رمز جدید <input name="new_password" type="password" dir="ltr" minlength="12" maxlength="72" autocomplete="new-password"<?= $existing ? '' : ' required' ?>>
                    <small><?= $existing ? 'فیلد خالی رمز فعلی را حفظ می‌کند.' : 'حداقل ۱۲ نویسهٔ انگلیسی یا معادل آن.' ?></small></label>
                <?php if (!$self): ?>
                    <label class="aw-field">نقش <select name="role" data-native-select>
                        <?php foreach ($roleValues as $key => $label): ?>
                            <option value="<?= $escape($key) ?>"<?= $key === $roleValue ? ' selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endforeach; ?>
                    </select><small>این نقش دسترسی‌های مدیریتی ربات را هم تعیین می‌کند.</small></label>
                    <label class="aw-field">نشانی‌های مجاز ورود <textarea name="ip" dir="ltr" rows="2" maxlength="850"><?= $escape($ipText) ?></textarea><small>IPها را با ویرگول جدا کنید. فیلد خالی محدودیت IP را برمی‌دارد.</small></label>
                <?php endif; ?>
            </div>
            <footer>
                <label class="aw-field">رمز عبور فعلی پنل <input name="confirm_password" type="password" dir="ltr" maxlength="1024" autocomplete="current-password" required></label>
                <button class="btn btn-primary" type="submit" name="action" value="save"><?= Icons::icon('save') ?> ذخیره</button>
                <?php if (!$self && $existing && $item['web_enabled']): ?>
                    <button class="btn btn-outline" type="submit" name="action" value="disable"><?= Icons::icon('lock') ?> بستن ورود وب</button>
                <?php endif; ?>
            </footer>
        </form>
    </details>
    <?php endforeach; ?>
</div></main></div></body></html>
