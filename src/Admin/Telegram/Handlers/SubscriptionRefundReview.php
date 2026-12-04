<?php

namespace Faoxima\Admin\Telegram\Handlers;

use Faoxima\Core\Database\Db;
use Faoxima\Core\Support\Formatting;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Telegram\Navigation\Steps;
use Faoxima\Telegram\Support\Replies;
use PDO;
use Throwable;

final class SubscriptionRefundReview
{
    public static function handle(PDO $pdo, $provider, $admin, $messageId, $callbackId, string $data, string $text,
        array $user, array $parts, $back, array $setting, $reportTopic): bool
    {
        if ($callbackId) {
            telegram('answerCallbackQuery', ['callback_query_id' => $callbackId]);
        }
        try {
            self::review($pdo, $provider, $admin, $messageId, $data, $text, $user, $parts, $back, $setting, $reportTopic);
        } catch (Throwable $error) {
            error_log('Subscription refund review failed: ' . $error->getMessage());
            Replies::nm_adminInstantReply($admin, 'بررسی درخواست انجام نشد. دوباره تلاش کنید.', $back, 'HTML');
        }
        return true;
    }

    public static function legacyNational(PDO $pdo, $provider, string $order, string $action, $admin,
        $callbackId, $messageId, string $text, array $user, $back, array $setting, $reportTopic): void
    {
        try {
            $id = SubscriptionRefunds::registerNational($pdo, $order);
            if ($id === null) {
                Replies::nm_adminInstantReply($admin, SubscriptionRefunds::message('closed'), $back, 'HTML');
                if ($callbackId) telegram('answerCallbackQuery', ['callback_query_id' => $callbackId]);
                return;
            }
            $parts = ['subrf', $action, (string) $id];
            $data = implode(':', $parts);
            if ($action === 'subrf_amount') {
                $data = '';
                $user['step'] = $action;
                $user['Processing_value'] = (string) $id;
            }
            self::handle($pdo, $provider, $admin, $messageId, $callbackId, $data, $text, $user, $parts, $back, $setting, $reportTopic);
        } catch (Throwable $error) {
            error_log('[national refund review] ' . $error::class);
            Replies::nm_adminInstantReply($admin, 'دریافت درخواست شبکهٔ ملی ممکن نشد. دوباره تلاش کنید.', $back, 'HTML');
        }
    }

    private static function review(PDO $pdo, $provider, $admin, $messageId, string $data, string $text,
        array $user, array $parts, $back, array $setting, $reportTopic): void
    {
        if ($data === '' && ($user['step'] ?? '') === 'mafurefamount') {
            Steps::step('home', $admin);
            Replies::nm_adminInstantReply($admin, 'برای بررسی این اشتراک، درخواست تازه را از بات یا مینی‌اپ ثبت کنید.', $back, 'HTML');
            return;
        }
        if ($data !== '' && !str_starts_with($data, 'subrf:')) {
            $legacy = SubscriptionRefunds::legacyRequest($pdo, $parts[2]);
            if (!$legacy) {
                Replies::nm_adminInstantReply($admin, 'درخواست قابل بررسی پیدا نشد. در صورت نیاز، درخواست تازه را از جزئیات اشتراک ثبت کنید.', $back, 'HTML');
                return;
            }
            $request = $legacy;
            $action = 'show';
        } else {
            $action = $data !== '' ? $parts[1] : $user['step'];
            $id = (int) ($data !== '' ? ($parts[2] ?? 0) : ($user['Processing_value'] ?? 0));
            $request = SubscriptionRefunds::request($pdo, $id);
        }

        $invoice = $request && !empty($request['id_invoice']) ? SubscriptionRefunds::invoice($pdo, $request['id_invoice'], $request['id_user']) : null;
        if (!$invoice || !in_array($request['status'], ['waiting', 'processing'], true)) {
            if ($data === '') {
                Steps::step('home', $admin);
            }
            Replies::nm_adminInstantReply($admin, SubscriptionRefunds::message('closed'), $back, 'HTML');
            return;
        }
        $id = (int) $request['id'];
        if ($action === 'show') {
            Replies::nm_adminInstantReply($admin, SubscriptionRefunds::summary($request, $invoice),
                SubscriptionRefunds::keyboard($id, $request['status'] === 'processing'), 'HTML');
            return;
        }
        if ($request['status'] === 'processing' && in_array($action, ['manual', 'reject', 'subrf_reject', 'subrf_amount'], true)) {
            Replies::nm_adminInstantReply($admin, SubscriptionRefunds::message('processing'), SubscriptionRefunds::keyboard($id, true), 'HTML');
            return;
        }
        if (in_array($action, ['manual', 'reject'], true)) {
            Db::update('user', 'Processing_value', (string) $id, 'id', $admin);
            Steps::step($action === 'manual' ? 'subrf_amount' : 'subrf_reject', $admin);
            $prompt = $action === 'manual' ? 'مبلغ بازگشت وجه را به تومان بفرستید. برای حذف بدون بازگشت وجه، ۰ بفرستید.'
                : 'دلیل رد درخواست را برای اطلاع کاربر بفرستید.';
            Replies::nm_adminInstantReply($admin, SubscriptionRefunds::summary($request, $invoice) . "\n\n" . $prompt, $back, 'HTML');
            return;
        }
        if ($action === 'subrf_reject') {
            if (trim($text) === '') {
                return;
            }
            Steps::step('home', $admin);
            if (!SubscriptionRefunds::reject($pdo, $id, 'telegram:' . $admin, $text)) {
                Replies::nm_adminInstantReply($admin, 'وضعیت درخواست تغییر کرده است.', $back, 'HTML');
                return;
            }
            $reason = htmlspecialchars(mb_substr(trim($text), 0, 500), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            sendmessage($request['id_user'], "درخواست بازگشت وجه اشتراک <code>" . htmlspecialchars($request['username'], ENT_QUOTES) . "</code> رد شد.\nدلیل: $reason", null, 'HTML');
            Replies::nm_adminInstantReply($admin, 'درخواست رد شد.', $back, 'HTML');
            return;
        }
        // Existing confirmation buttons predate the distinction between manual and automatic amounts.
        if ($action === 'confirm' && $request['status'] === 'waiting') {
            Replies::nm_adminInstantReply($admin, 'مبلغ را دوباره از منوی درخواست تعیین و تأیید کنید.', SubscriptionRefunds::keyboard($id), 'HTML');
            return;
        }
        $automatic = in_array($action, ['auto', 'confirm_auto'], true);
        $confirming = in_array($action, ['confirm_auto', 'confirm_manual'], true);
        $amount = (int) ($request['refund_amount'] ?? 0);
        if ($request['status'] === 'waiting') {
            if ($action === 'auto') {
                $amount = ($request['request_kind'] ?? '') === 'national' ? (int) $invoice['price_product']
                    : SubscriptionRefunds::automaticQuote($pdo, $invoice, SubscriptionRefunds::panelState($pdo, $provider, $invoice));
                if ($amount === null) {
                    Replies::nm_adminInstantReply($admin, 'محاسبهٔ مبلغ از وضعیت فعلی اشتراک ممکن نیست. در صورت بررسی، مبلغ را دستی تعیین کنید.',
                        SubscriptionRefunds::keyboard($id), 'HTML');
                    return;
                }
            } else {
                $raw = ServiceSearch::asciiDigits(trim($confirming ? ($parts[3] ?? '') : $text));
                if (!preg_match('/^[0-9]{1,10}$/D', $raw) || (float) $raw > 2147483647) {
                    Replies::nm_adminInstantReply($admin, 'مبلغ معتبر را به تومان بفرستید.', $back, 'HTML');
                    return;
                }
                $amount = (int) $raw;
            }
        }
        $result = $confirming || $request['status'] === 'processing'
            ? SubscriptionRefunds::approve($pdo, $provider, $id, $amount, $automatic, 'telegram:' . $admin)
            : ['status' => 'quote'];
        if (in_array($result['status'], ['quote', 'quote_changed'], true)) {
            $amount = $result['amount'] ?? $amount;
            $mode = $automatic ? 'confirm_auto' : 'confirm_manual';
            $confirm = json_encode(['inline_keyboard' => [[
                ['text' => 'تأیید حذف و بازگشت وجه', 'callback_data' => "subrf:$mode:$id:$amount"],
                ['text' => 'بازگشت به درخواست', 'callback_data' => "subrf:show:$id"],
            ]]]);
            Steps::step('home', $admin);
            $notice = $result['status'] === 'quote_changed' ? "\n\nمبلغ از آخرین بررسی تغییر کرده است." : '';
            Replies::nm_adminInstantReply($admin, SubscriptionRefunds::summary($request, $invoice) . $notice
                . "\n\nمبلغ بازگشت به کیف پول: <b>" . Formatting::rxFormatToman($amount) . ' تومان</b>', $confirm, 'HTML');
            return;
        }

        if ($result['status'] !== 'refunded') {
            Replies::nm_adminInstantReply($admin, SubscriptionRefunds::message($result['status']),
                (in_array($result['status'], ['processing', 'review_required', 'busy', 'queued_renewal', 'manual_amount_required', 'panel_unavailable'], true)
                    ? SubscriptionRefunds::keyboard($id, $request['status'] === 'processing' || $result['status'] === 'processing') : $back), 'HTML');
            return;
        }
        Steps::step('home', $admin);
        $amountLabel = Formatting::rxFormatToman($result['amount']);
        $name = htmlspecialchars($request['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $order = htmlspecialchars($request['id_invoice'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $done = "✅ درخواست بازگشت وجه اشتراک <code>$name</code> تأیید شد.\nشماره سفارش: <code>$order</code>\nمبلغ بازگشتی: $amountLabel تومان";
        sendmessage($request['id_user'], $done, null, 'HTML');
        if ($data !== '' && $messageId) {
            Editmessagetext($admin, $messageId, $done, null, 'HTML');
        } else {
            Replies::nm_adminInstantReply($admin, $done, $back, 'HTML');
        }
        if (!empty($setting['Channel_Report'])) {
            telegram('sendMessage', [
                'chat_id' => $setting['Channel_Report'], 'message_thread_id' => $reportTopic,
                'text' => $done . "\nمدیر تأییدکننده: <code>$admin</code>", 'parse_mode' => 'HTML',
            ]);
        }
    }
}
