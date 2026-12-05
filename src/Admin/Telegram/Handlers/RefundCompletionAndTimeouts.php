<?php

namespace Faoxima\Admin\Telegram\Handlers;

use PDO;
use Throwable;

/**
 * Handler stage. Inherited by value: $ManagePanel, $adminAction, $adminExecution, $backadmin, $callback_query_id, $dataget, $from_id, $keyboardadmin, $message_id, $otherreport, $pdo, $setting, $setting_panel, $text, $textbotlang, $update, $user.
 * Inherited or exported by reference: none.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class RefundCompletionAndTimeouts
{
    public static function handle(
        $ManagePanel,
        $adminAction,
        $adminExecution,
        $backadmin,
        $callback_query_id,
        $dataget,
        $from_id,
        $keyboardadmin,
        $message_id,
        $otherreport,
        $pdo,
        $setting,
        $setting_panel,
        $text,
        $textbotlang,
        $update,
        $user
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 1:
        case 2:
        case 3:
            [$order, $decision] = match ($adminAction) {
                1 => [$dataget[1], 'manual'],
                2 => [(string) ($user['Processing_value'] ?? ''), 'subrf_amount'],
                3 => [$dataget[1], 'reject'],
            };
            SubscriptionRefundReview::legacyNational($pdo, $ManagePanel, $order, $decision, $from_id,
                $callback_query_id, $message_id, (string) $text, $user, $backadmin, $setting, $otherreport);
            break;
        case 4:
            $message = "📌 مهلت حذف پس از نخستین تشخیص اتمام حجم را به روز وارد کنید. این تنظیم برای سهمیه‌های بدون بازنشانی دوره‌ای در ربکا، مرزبان و پاسارگارد اعمال می‌شود.\nمهلت فعلی " . (int) $setting['cronvolumere'] . " روز";
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $message, $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step("getcronvolumere", $from_id);
            break;
        case 5:
            if (!isset($update['message']) && empty($text)) { return; }
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $backadmin, 'HTML');
                return;
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['cronjob']['changeddata'], $setting_panel, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step("home", $from_id);
            \Faoxima\Core\Database\Db::update("setting", "cronvolumere", $text);
            break;
        case 6:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "در این بخش باید تغیین کنید که اگر کاربر بعد از چند روز به کانفیگ خود وصل نشد و در وضعیت on_hold بود به کاربر پیام دهد" . $setting['on_hold_day'] . "روز", $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step("on_hold_day", $from_id);
            break;
        case 7:
            if (!isset($update['message']) && empty($text)) { return; }
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $backadmin, 'HTML');
                return;
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['cronjob']['changeddata'], $setting_panel, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step("home", $from_id);
            \Faoxima\Core\Database\Db::update("setting", "on_hold_day", $text);
            break;
        case 8:
            $curTimeout = method_exists(\Faoxima\Services\Panels\PanelHttp::class, 'faoxima_panel_timeout') ? \Faoxima\Services\Panels\PanelHttp::faoxima_panel_timeout() : (int)($setting['panel_curl_timeout'] ?? 20);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "⏱ <b>تایم‌اوت پنل</b>\n\nحداکثر انتظار برای هر درخواست پنل و دریافت محتوای ساب\n\nمقدار فعلی: <b>{$curTimeout} ثانیه</b>\n\nℹ️ این مقدار برای هر تلاش جداگانه اعمال می‌شود. تلاش مجدد و چند درخواست پشت‌سرهم (ورود به پنل، خواندن کاربر، دریافت ساب) ممکن است کل عملیات را طولانی‌تر از این مقدار کند.\n\nمقدار جدید را (عدد بین 5 تا 120) ارسال کنید:", $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step("get_panel_timeout", $from_id);
            break;
        case 9:
            if (!isset($update['message']) && empty($text)) { return; }
            if (!ctype_digit($text) || (int)$text < 5 || (int)$text > 120) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ مقدار نامعتبر است. عددی بین 5 تا 120 ارسال کنید.", $backadmin, 'HTML');
                return;
            }
            \Faoxima\Core\Database\Db::update("setting", "panel_curl_timeout", $text);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "✅ حداکثر انتظار برای هر درخواست پنل و دریافت محتوای ساب به <b>{$text} ثانیه</b> تغییر یافت.", $setting_panel, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step("home", $from_id);
            break;
        }

        return true;
    }
}
