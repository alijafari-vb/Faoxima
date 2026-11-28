<?php

namespace Faoxima\Telegram\Handlers;

use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Panels\PanelFeatures;
use Faoxima\Telegram\Conversation\ConversationData;
use Faoxima\Telegram\Navigation\Steps;

/**
 * Handler stage. Inherited by value: $ManagePanel, $admin_ids, $connect, $dataget, $datatextbot, $from_id, $keyboard, $message_id, $pdo, $telegramRoute, $text, $textbotlang, $user, $username.
 * Inherited or exported by reference: $day, $id_invoice, $marzban_list_get, $nameloc, $output, $status, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class DeleteService
{
    public static function handle(
        $ManagePanel,
        $admin_ids,
        $connect,
        $dataget,
        $datatextbot,
        &$day,
        $from_id,
        &$id_invoice,
        $keyboard,
        &$marzban_list_get,
        $message_id,
        &$nameloc,
        &$output,
        $pdo,
        &$status,
        &$stmt,
        $telegramRoute,
        $text,
        $textbotlang,
        $user,
        $username
    ) {
        switch ($telegramRoute) {
        case 'delete_prompt':
            $id_invoice = $dataget[1];
            $nameloc = \Faoxima\Core\Database\Db::select("invoice", "*", "id_invoice", $id_invoice, "select");
            if (is_array($nameloc) && (string) $nameloc['id_user'] === (string) $from_id) {
                if (method_exists(\Faoxima\Payments\Settlement\PendingInvoices::class, 'deleteInvoiceFromList')) {
                    \Faoxima\Payments\Settlement\PendingInvoices::deleteInvoiceFromList($id_invoice, $from_id);
                } else {
                    $stmtDelete = $pdo->prepare("DELETE FROM invoice WHERE id_invoice = :invoice_id AND id_user = :user_id");
                    $stmtDelete->bindParam(':invoice_id', $id_invoice);
                    $stmtDelete->bindParam(':user_id', $from_id);
                    $stmtDelete->execute();
                }
                sendmessage($from_id, $datatextbot['dyn_errors_service_removed'] ?? "📌 سرویس از لیست شما حذف شد", null, 'html');
            } else {
                sendmessage($from_id, $datatextbot['dyn_errors_service_removal_unavailable'] ?? "❌ امکان حذف سرویس وجود ندارد.", null, 'html');
            }
            break;
        case 'delete_start':
            $id_invoice = $dataget[1];
            $nameloc = SubscriptionRefunds::invoice($pdo, $id_invoice, (string) $from_id);
            if (!$nameloc || !SubscriptionRefunds::eligible($nameloc)
                || !PanelFeatures::panel_feature_enabled($nameloc['Service_location'], 'refund')) {
                sendmessage($from_id, SubscriptionRefunds::message('unavailable'), null, 'HTML');
                return;
            }
            ConversationData::savedata("clear", "id_invoice", $id_invoice);
            $back = json_encode(['inline_keyboard' => [[
                ['text' => $textbotlang['users']['stateus']['backinfo'], 'callback_data' => 'product_' . $id_invoice],
            ]]]);
            Editmessagetext($from_id, $message_id, '📌 دلیل درخواست بازگشت وجه این اشتراک را بفرستید.', $back);
            Steps::step('getdisdeleteconfig', $from_id);
            break;
        case 'delete_description':
            $draft = json_decode((string) $user['Processing_value'], true);
            $id_invoice = (string) ($draft['id_invoice'] ?? '');
            if ($id_invoice === '' || !SubscriptionRefunds::invoice($pdo, $id_invoice, (string) $from_id)) {
                Steps::step('home', $from_id);
                sendmessage($from_id, SubscriptionRefunds::message('unavailable'), null, 'HTML');
                return;
            }
            ConversationData::savedata('save', 'descritionsremove', mb_substr(trim((string) $text), 0, 500));
            $confirm = json_encode(['inline_keyboard' => [[
                ['text' => 'تأیید درخواست بازگشت وجه', 'callback_data' => 'confirmremoveservices-' . $id_invoice],
            ]]]);
            sendmessage($from_id, 'با تأیید مدیر، اشتراک حذف و مبلغ تعیین‌شده به کیف پول شما اضافه می‌شود.', $confirm, 'HTML');
            Steps::step('home', $from_id);
            break;
        case 'delete_confirm':
            $id_invoice = $dataget[1];
            $draft = json_decode((string) $user['Processing_value'], true);
            $nameloc = SubscriptionRefunds::invoice($pdo, $id_invoice, (string) $from_id);
            if (!$nameloc || ($draft['id_invoice'] ?? '') !== $id_invoice) {
                sendmessage($from_id, 'درخواست بازگشت وجه را از جزئیات همان اشتراک دوباره شروع کنید.', null, 'HTML');
                return;
            }
            try {
                $outcome = SubscriptionRefunds::submit($pdo, $ManagePanel, $nameloc, (string) $from_id, (string) ($draft['descritionsremove'] ?? ''));
            } catch (\Throwable $error) {
                error_log('Subscription refund request failed: ' . $error->getMessage());
                sendmessage($from_id, 'ثبت درخواست انجام نشد. دوباره تلاش کنید.', null, 'HTML');
                return;
            }
            if (in_array($outcome['status'], ['submitted', 'duplicate'], true)) {
                deletemessage($from_id, $message_id);
                Steps::step('home', $from_id);
            }
            sendmessage($from_id, SubscriptionRefunds::message($outcome['status']), $keyboard, 'HTML');
            break;
        }

        return true;
    }
}
