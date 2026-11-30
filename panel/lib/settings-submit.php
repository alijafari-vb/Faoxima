<?php

use Faoxima\Admin\Web\Pages\PanelSettings;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['save_card'])
    && !isset($_POST['save_crypto_wallet']) && !isset($_POST['review_bep20_transfer'])) {
    try {
        if (!is_array($_POST['settings'] ?? null) || !is_string($_POST['revision'] ?? null)) {
            throw new InvalidArgumentException('فرم ارسال‌شده معتبر نیست.');
        }
        $count = PanelSettings::save($pdo, $selected, $section, $_POST['settings'], $_POST['revision'], $sessionKey, $admin);
        if ($count > 0) {
            try {
                PanelSettings::clearCache($section[2]);
            } catch (Throwable $exception) {
                error_log('[panel settings cache] ' . $exception::class);
            }
        }
        $_SESSION[$flashKey] = $count > 0 ? 'تنظیمات ذخیره شد.' : 'مقادیر فعلی از قبل ذخیره شده‌اند.';
        header('Location: ' . $sectionUrl, true, 303);
        exit;
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
        http_response_code(422);
    } catch (Throwable $exception) {
        error_log('[panel settings save] ' . $exception::class . ' ' . $exception->getCode());
        $error = 'ذخیرهٔ تنظیمات ممکن نشد.';
        http_response_code(503);
    }
}
try {
    $values = PanelSettings::values($pdo, $section);
} catch (Throwable $exception) {
    error_log('[panel settings read] ' . $exception::class . ' ' . $exception->getCode());
    $error = 'دریافت تنظیمات ممکن نشد.';
    http_response_code(503);
    $values = [];
}
