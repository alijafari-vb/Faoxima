<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\ShopsettingsRequestHelpers;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Wallet\Balance\ResellerCredit;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
Csrf::fx_csrf_guard();

$groups = [['fields' => array_map(static fn ($key) => ['name' => $key, 'type' => 'text'], ResellerCredit::SETTINGS)]];
$error = '';
$saved = !empty($_SESSION['reseller_credit_saved']);
unset($_SESSION['reseller_credit_saved']);
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $post = ['revision' => $_POST['revision'] ?? null];
        foreach (ResellerCredit::SETTINGS as $key) {
            $value = $_POST[$key] ?? null;
            if (!is_string($value)) {
                throw new InvalidArgumentException('سقف هر دو سطح را وارد کنید.');
            }
            $post['f_' . $key] = in_array(trim($value), ['unlimited', 'نامحدود'], true) ? 'unlimited' : ResellerCredit::amount($value);
        }
        ShopsettingsRequestHelpers::fx_shop_save_settings($pdo, $groups, $post);
        $_SESSION['reseller_credit_saved'] = true;
        header('Location: reseller_credit.php', true, 303);
        exit;
    }
} catch (InvalidArgumentException | DomainException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    error_log('[reseller credit settings] ' . $exception->getCode());
    $error = 'ذخیرهٔ سقف‌ها انجام نشد.';
}
try {
    $settings = ResellerCredit::settings($pdo);
    $limits = ResellerCredit::defaults($settings);
} catch (Throwable $exception) {
    error_log('[reseller credit settings] ' . $exception->getCode());
    $limits = null;
    $error = 'خواندن تنظیمات اعتبار ممکن نشد.';
}
$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>اعتبار نمایندگی | فاکسیما</title>
<link rel="stylesheet" href="css/theme.css?v=contrast1"><link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
<script src="js/theme.js?v=contrast1" defer></script></head><body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-page-title"><h1>اعتبار نمایندگی</h1>
        <a class="btn btn-outline" href="users.php?ufilter=agent_debt"><?= Icons::icon('wallet') ?> بدهی نمایندگان</a></header>
    <?php if ($error !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p>
    <?php elseif ($saved): ?><p class="aw-notice aw-notice--success" role="status">سقف‌های نمایندگی ذخیره شدند.</p><?php endif; ?>
    <?php if ($limits !== null): ?>
        <form class="aw-card aw-form" method="post">
            <header class="aw-card__head"><div><h2>سقف بدهی هر سطح</h2>
                <p>مبلغ به تومان است. صفر خرید با بدهی را می‌بندد. برای سقف نامحدود، «نامحدود» را وارد کنید. تنظیم اختصاصی در پروفایل کاربر اولویت دارد.</p></div></header>
            <?= Csrf::fx_csrf_field() ?>
            <input type="hidden" name="revision" value="<?= $escape(ShopsettingsRequestHelpers::revision($groups, $settings)) ?>">
            <?php foreach (ResellerCredit::SETTINGS as $role => $key): ?>
                <label class="aw-field"><?= ResellerCredit::LEVELS[$role] ?>
                    <input class="form-control" list="credit-limit-options" name="<?= $key ?>" value="<?= $escape($limits[$role] === 'unlimited' ? 'نامحدود' : $limits[$role]) ?>" maxlength="20" required>
                </label>
            <?php endforeach; ?>
            <datalist id="credit-limit-options"><option value="0">بدون اعتبار بدهی</option><option value="نامحدود"></option></datalist>
            <div class="aw-filter__actions"><button type="submit" class="btn btn-primary">ذخیرهٔ سقف‌ها</button></div>
        </form>
    <?php endif; ?>
</div></main></div></body></html>
