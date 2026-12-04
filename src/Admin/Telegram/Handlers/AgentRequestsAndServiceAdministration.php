<?php

namespace Faoxima\Admin\Telegram\Handlers;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Handler stage. Inherited by value: $ManagePanel, $adminAction, $adminExecution, $backadmin, $callback_query_id, $dataget, $from_id, $keyboardadmin, $otherreport, $pdo, $setting, $text, $textbotlang, $user.
 * Inherited or exported by reference: $id_invoice, $invoice, $marzban_list_get, $nameloc, $pricelast, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class AgentRequestsAndServiceAdministration
{
    public static function handle(
        $ManagePanel,
        $adminAction,
        $adminExecution,
        $backadmin,
        $callback_query_id,
        $dataget,
        $from_id,
        &$id_invoice,
        &$invoice,
        $keyboardadmin,
        &$marzban_list_get,
        &$nameloc,
        $otherreport,
        $pdo,
        &$pricelast,
        $setting,
        &$stmt,
        $text,
        $textbotlang,
        $user
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 4:
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $backadmin, 'HTML');
                return;
            }
            $invoice = \Faoxima\Core\Database\Db::select("invoice", "*", "id_invoice", $user['Processing_value'], "select");
            if (!is_array($invoice) || empty($invoice['id_user'])) {
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ فاکتور پیدا نشد.", $keyboardadmin, 'HTML');
                return;
            }
            $rxManualRefundAmount = intval($text);
            $rxManualRefundOk = false;
            try {
                $pdo->beginTransaction();
                $rxManualRefundStep = $pdo->prepare("UPDATE user SET step = 'home' WHERE id = :admin AND step = 'getpricebackremove'");
                $rxManualRefundStep->execute([':admin' => $from_id]);
                if ($rxManualRefundStep->rowCount() < 1) {
                    $pdo->rollBack();
                    return;
                }
                if ($rxManualRefundAmount > 0) {
                    if (!\Faoxima\Wallet\Balance\Balances::credit($pdo, $invoice['id_user'], $rxManualRefundAmount)) {
                        throw new RuntimeException('balance_atomic_credit returned false');
                    }
                    if (!\Faoxima\Wallet\Ledger\Ledger::record($pdo, $invoice['id_user'], 'credit', $rxManualRefundAmount, 'refund', 'بازگشت وجه حذف سرویس (مبلغ دستی ادمین)', null, 'invoice', (string) $invoice['id_invoice'])) {
                        throw new RuntimeException('wallet_ledger_record failed');
                    }
                }
                $pdo->commit();
                $rxManualRefundOk = true;
            } catch (Throwable $rxManualRefundErr) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[getpricebackremove] ' . $rxManualRefundErr->getMessage());
                if (function_exists('rx_log_event')) {
                    rx_log_event('ADMIN_REFUND_FAILED', $rxManualRefundErr->getMessage(), ['admin_id' => $from_id, 'id_invoice' => $invoice['id_invoice'], 'id_user' => $invoice['id_user'], 'amount' => $rxManualRefundAmount]);
                }
            }
            if (!$rxManualRefundOk) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ بازگشت وجه انجام نشد. دوباره مبلغ را ارسال کنید.", $backadmin, 'HTML');
                return;
            }
            if (is_callable([\Faoxima\Services\Fulfillment\ServiceReversal::class, 'refundHardDeleteService'])) {
                \Faoxima\Services\Fulfillment\ServiceReversal::refundHardDeleteService($pdo, $invoice['Service_location'] ?? '', $invoice['username'] ?? '', $invoice['id_invoice'] ?? '');
            }
            try {
                $delInvGpb = $pdo->prepare("DELETE FROM invoice WHERE id_invoice = :iid");
                $delInvGpb->bindValue(':iid', $invoice['id_invoice'] ?? '', PDO::PARAM_STR);
                $delInvGpb->execute();
            } catch (Throwable $e) {
                error_log('getpricebackremove invoice delete failed: ' . $e->getMessage());
            }
            sendmessage($invoice['id_user'], "💰کاربر گرامی مبلغ " . \Faoxima\Core\Support\Formatting::rxFormatToman($text) . " تومان به موجودی شما اضافه گردید.", null, 'HTML');
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "✅ مبلغ با موفقیت به حساب کاربر اضافه گردید.", $keyboardadmin, 'HTML');
            $text_report = "⭕️ یک ادمین سرویس کاربر که درخواست حذف داشت را تایید کرد

اطلاعات کاربر تایید کننده  :

<blockquote>🪪 آیدی عددی : <code>$from_id</code></blockquote>
<blockquote>💰 مبلغ بازگشتی : " . \Faoxima\Core\Support\Formatting::rxFormatToman($text) . " تومان</blockquote>
<blockquote>👤 نام کاربری : {$invoice['username']}</blockquote>
<blockquote>آیدی عددی درخواست کننده کنسل کردن : {$invoice['id_user']}</blockquote>";
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $otherreport,
                    'text' => $text_report,
                    'parse_mode' => "HTML"
                ]);
            }
            break;
        }

        return true;
    }
}
