<?php

namespace Faoxima\Admin\Telegram\Handlers;

use PDO;
use Throwable;

/**
 * Handler stage. Inherited by value: $ManagePanel, $adminAction, $adminExecution, $backadmin, $callback_query_id, $dataget, $from_id, $keyboardadmin, $message_id, $otherreport, $pdo, $setting, $text, $textbotlang, $user.
 * Inherited or exported by reference: none.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ServiceRefunds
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
        $text,
        $textbotlang,
        $user
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 4:
            $nmref_inv_id = $dataget[1];
            $nmref_invoice = \Faoxima\Core\Database\Db::select("invoice", "*", "id_invoice", $nmref_inv_id, "select");
            if (!is_array($nmref_invoice)) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'فاکتور پیدا نشد.', 'show_alert' => true, 'cache_time' => 0]);
                return;
            }
            $nmref_status = (string)($nmref_invoice['Status'] ?? '');
            if (in_array($nmref_status, ['removedbyadmin', 'removebyuser', 'refunded'], true)) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'این درخواست قبلاً بررسی شده است.', 'show_alert' => true, 'cache_time' => 0]);
                return;
            }
            $nmref_amount = (int)($nmref_invoice['price_product'] ?? 0);
            $nmref_user_id = (string)($nmref_invoice['id_user'] ?? '');
            $nmref_username_svc = (string)($nmref_invoice['username'] ?? '');
            $nmref_panel_name = (string)($nmref_invoice['Service_location'] ?? '');
            $nmref_refund = \Faoxima\Payments\Settlement\Refunds::invoiceOnce($pdo,
                $nmref_inv_id,
                "UPDATE invoice SET Status = 'removedbyadmin' WHERE id_invoice = :inv AND Status = 'nm_refund_pending'",
                [':inv' => $nmref_inv_id],
                $nmref_user_id,
                $nmref_amount,
                'بازگشت وجه انبار شبکه ملی (پیش‌فرض)'
            );
            if ($nmref_refund !== 'refunded') {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => $nmref_refund === 'claimed' ? 'این درخواست قبلاً پردازش شده است.' : '❌ بازگشت وجه انجام نشد. دوباره تلاش کنید.', 'show_alert' => true, 'cache_time' => 0]);
                return;
            }
            if (isset($ManagePanel) && is_object($ManagePanel) && method_exists($ManagePanel, 'RemoveUser') && $nmref_username_svc !== '') {
                try { @$ManagePanel->RemoveUser($nmref_panel_name, $nmref_username_svc); } catch (\Throwable $_) {}
            }
            if (is_callable([\Faoxima\Services\Fulfillment\ServiceReversal::class, 'refundHardDeleteService'])) {
                \Faoxima\Services\Fulfillment\ServiceReversal::refundHardDeleteService($pdo, $nmref_panel_name, $nmref_username_svc, $nmref_inv_id);
            }
            try {
                $nmref_del_inv = $pdo->prepare("DELETE FROM invoice WHERE id_invoice = :iid");
                $nmref_del_inv->bindValue(':iid', $nmref_inv_id, PDO::PARAM_STR);
                $nmref_del_inv->execute();
            } catch (Throwable $e) {
                error_log('nmrefokdef invoice delete failed: ' . $e->getMessage());
            }
            if (method_exists(\Faoxima\Services\Fulfillment\StockPresentation::class, 'nmStockLog')) {
                try { \Faoxima\Services\Fulfillment\Inventory::nmStockLog($pdo, null, $nmref_user_id, $nmref_inv_id, 'refund_approved_default', ['amount' => $nmref_amount]); } catch (Throwable $e) {}
            }
            sendmessage($nmref_user_id, "✅ درخواست بازگشت وجه شما توسط ادمین تایید شد.\n\n💰 مبلغ " . number_format($nmref_amount) . " تومان به کیف‌پول شما اضافه گردید.\n📛 سرویس <code>" . $nmref_username_svc . "</code> حذف شد.", null, 'HTML');
            $nmref_done = "✅ بازگشت وجه انبار شبکه ملی انجام شد.\n\n💰 مبلغ: " . number_format($nmref_amount) . " تومان\n👤 کاربر: <code>$nmref_user_id</code>\n📛 سرویس: <code>$nmref_username_svc</code>\n🆔 فاکتور: <code>$nmref_inv_id</code>";
            if (!empty($message_id) && function_exists('Editmessagetext')) {
                Editmessagetext($from_id, $message_id, $nmref_done, null, 'HTML');
            } else {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $nmref_done, $keyboardadmin ?? null, 'HTML');
            }
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'text' => 'بازگشت وجه انجام شد', 'show_alert' => false, 'cache_time' => 0]);
            if (!empty($setting['Channel_Report'])) {
                $nmref_rep = ['chat_id' => $setting['Channel_Report'], 'text' => "⭕️ بازگشت وجه انبار شبکه ملی (پیش‌فرض)\n\n🪪 ادمین: <code>$from_id</code>\n💰 مبلغ: " . number_format($nmref_amount) . " تومان\n👤 کاربر: <code>$nmref_user_id</code>\n📛 سرویس: <code>$nmref_username_svc</code>\n🆔 فاکتور: <code>$nmref_inv_id</code>", 'parse_mode' => 'HTML'];
                if (!empty($otherreport)) $nmref_rep['message_thread_id'] = $otherreport;
                telegram('sendmessage', $nmref_rep);
            }
            break;
        }

        return true;
    }
}
