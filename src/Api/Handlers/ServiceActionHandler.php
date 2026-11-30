<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Subscriptions\RelocationPolicy;
use Faoxima\Services\Subscriptions\SubscriptionRelocation;
use ManagePanel;
use Throwable;

final class ServiceActionHandler extends \Faoxima\Api\Handlers\BaseHandler
{


    private const ACTION_LABELS = [
        'changelink'      => '🔄 درخواست تغییر لینک',
        'refund'          => '💎 درخواست بازگشت وجه',
        'transfer'        => '↪️ درخواست انتقال به کاربر دیگر',
        'change_location' => '📍 درخواست تغییر موقعیت',
    ];


    private const LEGACY_ACTIONS = [
        'renew', 'extra_time', 'extra_volume',
        'toggle_status', 'note', 'report_problem',
        'update_info', 'config', 'subscription',
    ];

    public function handle(): void
    {
        $this->requireMethod('POST');

        $action   = \Faoxima\Api\Runtime\Input::string($this->data, 'action');
        $username = \Faoxima\Api\Runtime\Input::string($this->data, 'username');

        if ($action === '' || !isset(self::ACTION_LABELS[$action])) {


            if (in_array($action, self::LEGACY_ACTIONS, true)) {
                \Faoxima\Api\Runtime\Response::fail(409, \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_miniapp_outdated', '⚠️ نسخهٔ مینی‌اپ شما قدیمی است. لطفاً صفحه را بازنشانی کنید (Pull-to-refresh یا بستن و باز کردن مینی‌اپ).'));
            }
            \Faoxima\Api\Runtime\Response::badRequest('Invalid action');
        }
        if ($username === '') {
            \Faoxima\Api\Runtime\Response::badRequest('username is required');
        }


        if ($action === 'refund') {
            $this->submitSubscriptionRefund($username);
            return;
        }

        $invoice = $this->subscriptionInvoice($username);


        if ($action === 'changelink') {
            $this->performChangeLink($invoice);
            return;
        }

        if ($action === 'change_location') {
            $payload = \Faoxima\Api\Runtime\Input::array($this->data, 'payload');
            $targetPanel = trim((string)($payload['target_panel'] ?? ''));
            if ($targetPanel === '') {
                \Faoxima\Api\Runtime\Response::fail(422, \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_select_new_location', '❌ موقعیت جدید را انتخاب کنید.'));
            }
            $this->performChangeLocation($invoice, $targetPanel, $payload['expected_price'] ?? null, $payload['expected_source'] ?? null);
            return;
        }


        $this->transferSubscription($invoice);
    }

    private function transferSubscription(array $invoice): void
    {
        $payload = \Faoxima\Api\Runtime\Input::array($this->data, 'payload');
        $target = (string) ($payload['target_user_id'] ?? '');
        try {
            $error = \Faoxima\Services\Subscriptions\SubscriptionTransfer::toUser(
                \Faoxima\Api\Runtime\Db::pdo(), new ManagePanel(), $invoice, (string) $this->user['id'], $target
            );
        } catch (Throwable $error) {
            \Faoxima\Api\Runtime\Logger::error('Subscription transfer outcome unknown', ['order_id' => $invoice['id_invoice']]);
            \Faoxima\Api\Runtime\Response::fail(503, 'وضعیت انتقال قابل تأیید نیست. فهرست اشتراک‌ها را بررسی کنید.');
        }
        if ($error !== '') {
            \Faoxima\Api\Runtime\Response::fail(409, $error);
        }

        try {
            telegram('sendmessage', [
                'chat_id' => \Faoxima\Services\Subscriptions\ServiceSearch::numericId($target),
                'text' => \Faoxima\Telegram\Support\MessageTemplates::get('service_transfer_received_notice', [
                    'username' => htmlspecialchars($invoice['username'], ENT_QUOTES),
                    'from_id' => $this->user['id'],
                ]),
                'parse_mode' => 'HTML',
            ]);
        } catch (Throwable $e) {
            \Faoxima\Api\Runtime\Logger::warn('Subscription transfer notification failed', ['order_id' => $invoice['id_invoice']]);
        }
        \Faoxima\Api\Runtime\Response::ok(['kind' => 'transfer_done', 'message' => 'اشتراک به کاربر مقصد منتقل شد.']);
    }

    private function submitSubscriptionRefund(string $username): void
    {
        $pdo = \Faoxima\Api\Runtime\Db::pdo();
        $owner = (string) $this->user['id'];
        $order = \Faoxima\Api\Runtime\Input::nullableString($this->data, 'order_id');
        if ($order === null) {
            $stmt = $pdo->prepare("SELECT id_invoice FROM invoice WHERE id_user = ? AND BINARY username = ?
                AND Status IN ('active', 'sendedwarn', 'send_on_hold', 'on_hold') LIMIT 2");
            $stmt->execute([$owner, $username]);
            $orders = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            if (count($orders) !== 1) {
                \Faoxima\Api\Runtime\Response::fail(409, 'اشتراک را دوباره از فهرست اشتراک‌های من باز کنید.');
            }
            $order = $orders[0];
        }
        $invoice = SubscriptionRefunds::invoice($pdo, $order, $owner);
        if ($invoice === null || $invoice['username'] !== $username) {
            \Faoxima\Api\Runtime\Response::notFound('اشتراک پیدا نشد.');
        }

        $payload = \Faoxima\Api\Runtime\Input::array($this->data, 'payload');
        $reason = is_string($payload['reason'] ?? null) ? $payload['reason'] : '';
        try {
            $result = SubscriptionRefunds::submit($pdo, new ManagePanel(), $invoice, $owner, $reason);
        } catch (Throwable $error) {
            \Faoxima\Api\Runtime\Logger::exception($error, 'Subscription refund submission failed', ['invoice' => $order]);
            \Faoxima\Api\Runtime\Response::fail(500, 'ثبت درخواست بازگشت وجه انجام نشد. دوباره تلاش کنید.');
            return;
        }
        $status = $result['status'];
        if ($status !== 'submitted') {
            $code = match ($status) {
                'delivery_failed', 'panel_unavailable' => 503,
                'duplicate' => 409,
                default => 422,
            };
            \Faoxima\Api\Runtime\Response::fail($code, SubscriptionRefunds::message($status));
        }
        \Faoxima\Api\Runtime\Response::ok(['kind' => 'request_sent', 'action' => 'refund', 'message' => SubscriptionRefunds::message($status)]);
    }

    private function performChangeLink(array $invoice): void
    {
        $panelName = (string)($invoice['Service_location'] ?? '');
        $svcUsername = (string)($invoice['username'] ?? '');
        if ($panelName === '' || $svcUsername === '') {
            \Faoxima\Api\Runtime\Response::fail(422, \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_incomplete_service_info', '❌ اطلاعات اشتراک ناقص است.'));
        }

        $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $panelName, 'select');
        if (!is_array($panel) || empty($panel)) {
            \Faoxima\Api\Runtime\Response::fail(404, \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_service_panel_not_found', '❌ پنل سرویس پیدا نشد.'));
        }


        try {
            $managePanel = new ManagePanel();
            if (!method_exists($managePanel, 'Revoke_sub')) {
                \Faoxima\Api\Runtime\Response::fail(503, \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_changelink_unavailable', '❌ امکان تغییر لینک روی این سرور فعال نیست.'));
            }
            $result = \Faoxima\Services\Subscriptions\SubscriptionAccess::rotate(
                \Faoxima\Api\Runtime\Db::pdo(), $managePanel, $invoice, $panel
            );
        } catch (Throwable $e) {
            \Faoxima\Api\Runtime\Logger::exception($e, 'changelink Revoke_sub threw', [
                'user'    => $this->user['id'],
                'invoice' => $invoice['id_invoice'] ?? null,
            ]);
            \Faoxima\Api\Runtime\Response::fail(502, \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_changelink_error_retry', '❌ خطایی در تغییر لینک رخ داد. لطفاً دوباره تلاش کنید.'));
        }

        if (!is_array($result) || (isset($result['status']) && $result['status'] === 'Unsuccessful')) {
            $msg = is_array($result) && isset($result['msg']) ? (string)$result['msg'] : \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_changelink_error_short', '❌ خطایی در تغییر لینک رخ داد.');
            \Faoxima\Api\Runtime\Logger::warn('changelink Revoke_sub failed', [
                'user'    => $this->user['id'],
                'invoice' => $invoice['id_invoice'] ?? null,
                'result'  => $result,
            ]);
            \Faoxima\Api\Runtime\Response::fail(502, $msg);
        }


        \Faoxima\Services\Fulfillment\Purchase::persistProvisionedUserInfo(
            \Faoxima\Api\Runtime\Db::pdo(), (string) $invoice['id_invoice'], ['username' => $svcUsername] + $result, true
        );
        ServiceHandler::invalidatePanelCache($panelName, $svcUsername, (string) $invoice['id_invoice']);
        $panel = \Faoxima\Services\Delivery\ServiceDelivery::rxPurchaseDeliveryPanel($panel, $result['subscription_url'] ?? '');
        $newSubLink = '';
        if (($panel['sublink'] ?? '') === 'onsublink') {
            $newSubLink = (string)($result['subscription_url'] ?? '');
        }
        $newConfigs = is_array($result['configs'] ?? null)
            ? array_values(array_filter(array_map('strval', $result['configs']), static function ($c) { return trim($c) !== ''; }))
            : [];


        $timejalali = function_exists('jdate') ? jdate('Y/m/d H:i:s') : date('Y/m/d H:i:s');
        $channel = $this->setting['Channel_Report'] ?? '';
        if ((string)$channel !== '' && function_exists('telegram')) {
            $userName = (string)($this->user['username'] ?? '');
            $userFirst = (string)($this->user['first_name'] ?? '');
            $agent    = (string)($this->user['agent'] ?? '');
            $text = \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_changelink_report_tpl', "📣 جزئیات تغییر لینک از مینی‌اپ ثبت شد .\n<blockquote>▫️آیدی عددی کاربر : <code>{user_id}</code></blockquote>\n<blockquote>▫️نام کاربری کاربر :@{username}</blockquote>\n<blockquote>▫️نام اشتراک :{config_username}</blockquote>\n<blockquote>▫️نام کاربر : {first_name}</blockquote>\n<blockquote>▫️موقعیت اشتراک : {panel_name}</blockquote>\n<blockquote>▫️نوع کاربر : {agent}</blockquote>\n<blockquote>▫️زمان تغییر لینک : {when}</blockquote>"), [
                'user_id' => $this->user['id'],
                'username' => $userName,
                'config_username' => \Faoxima\Services\Panels\Drivers\Guard::guardDisplayUsername($svcUsername, $panel),
                'first_name' => $userFirst,
                'panel_name' => $panelName,
                'agent' => $agent,
                'when' => $timejalali,
            ]);

            $otherservice = (string)(\Faoxima\Core\Database\Db::select('topicid', 'idreport', 'report', 'otherservice', 'select')['idreport'] ?? '');
            try {
                telegram('sendmessage', [
                    'chat_id'           => $channel,
                    'message_thread_id' => $otherservice,
                    'text'              => $text,
                    'parse_mode'        => 'HTML',
                ]);
            } catch (Throwable $_) {  }
        }

        \Faoxima\Api\Runtime\Logger::debug('Service changelink completed', [
            'user'    => $this->user['id'],
            'invoice' => $invoice['id_invoice'] ?? null,
        ]);

        \Faoxima\Api\Runtime\Response::ok([
            'kind'             => 'changelink_done',
            'message'          => \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_changelink_success', '✅ لینک سرویس شما با موفقیت تغییر کرد.'),
            'username'         => $svcUsername,
            'subscription_url' => $newSubLink,
            'configs'          => $newConfigs,
        ]);
    }

    private function performChangeLocation(array $invoice, string $targetPanelCode, mixed $expectedPrice, mixed $expectedSource): void
    {
        $db = \Faoxima\Api\Runtime\Db::pdo();
        $svcUsername = (string) $invoice['username'];
        $oldPanelName = (string) $invoice['Service_location'];
        $oldPanel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $oldPanelName, 'select', ['cache' => false]);
        $newPanel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'code_panel', $targetPanelCode, 'select', ['cache' => false]);
        if (!is_array($oldPanel) || !is_array($newPanel) || !RelocationPolicy::allows($oldPanel, $newPanel, $this->user, true)) {
            \Faoxima\Api\Runtime\Response::fail(409, 'این موقعیت برای جابه‌جایی اشتراک در دسترس نیست.');
        }
        if ($expectedSource !== null && $expectedSource !== $oldPanelName) {
            \Faoxima\Api\Runtime\Response::fail(409, 'موقعیت فعلی تغییر کرده است. دوباره پیش‌نمایش بگیرید.');
        }
        $quote = RelocationPolicy::quote($this->setting, $this->user, $newPanel);
        if ($quote['limit_left'] === 0) {
            \Faoxima\Api\Runtime\Response::fail(409, 'سهمیهٔ تغییر موقعیت شما تمام شده است.');
        }
        if ($expectedPrice !== $quote['price'] && !($expectedPrice === null && $quote['price'] === 0)) {
            \Faoxima\Api\Runtime\Response::fail(409, 'هزینه تغییر کرده است. موقعیت و مبلغ را دوباره بررسی کنید.');
        }
        $managePanel = new ManagePanel();
        $remote = $managePanel->DataUser($oldPanelName, $svcUsername, 'links', (string) $invoice['id_invoice']);
        $payload = RelocationPolicy::provisioning($db, $invoice, $this->user, $newPanel, is_array($remote) ? $remote : []);
        if (isset($payload['error'])) {
            \Faoxima\Api\Runtime\Response::fail(409, $payload['error']);
        }
        $move = SubscriptionRelocation::move($db, $managePanel, $invoice, $this->user, $oldPanel, $newPanel, $payload,
            $quote['price'], $this->setting);
        if (isset($move['error'])) {
            \Faoxima\Api\Runtime\Response::fail(409, $move['error'], ['operation_id' => $move['operation_id'] ?? null]);
        }
        $remoteOut = $move['result'];
        ServiceHandler::invalidatePanelCache($oldPanelName, $svcUsername, $invoice['id_invoice']);
        ServiceHandler::invalidatePanelCache($newPanel['name_panel'], $svcUsername, $invoice['id_invoice']);

        $subLink = ($newPanel['sublink'] ?? '') === 'onsublink' ? (string)($remoteOut['subscription_url'] ?? '') : '';
        $newConfigs = ($newPanel['config'] ?? '') === 'onconfig' && is_array($remoteOut['configs'] ?? null)
            ? array_values(array_filter(array_map('strval', $remoteOut['configs']), static function ($c) { return trim($c) !== ''; }))
            : [];

        $channel = (string)($this->setting['Channel_Report'] ?? '');
        if ($channel !== '' && function_exists('telegram')) {
            $userName = (string)($this->user['username'] ?? '');
            $balanceAfter = number_format((float) \Faoxima\Api\Runtime\Db::fetchScalar('SELECT Balance FROM user WHERE id = :id', [':id' => $this->user['id']]));
            $timejalali = function_exists('jdate') ? jdate('Y/m/d H:i:s') : date('Y/m/d H:i:s');
            $text = \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_changeloc_report_tpl', "📍 تغییر موقعیت اشتراک (از مینی‌اپ)\n\n<blockquote>▫️آیدی عددی کاربر : <code>{user_id}</code></blockquote>\n<blockquote>▫️نام کاربری کاربر : @{username}</blockquote>\n<blockquote>▫️نام اشتراک : {config_username}</blockquote>\n<blockquote>▫️پنل قدیم : {old_panel}</blockquote>\n<blockquote>▫️پنل جدید : {new_panel}</blockquote>\n<blockquote>▫️موجودی کاربر : {balance} تومان</blockquote>\n<blockquote>▫️زمان : {when}</blockquote>"), [
                'user_id' => $this->user['id'],
                'username' => $userName,
                'config_username' => \Faoxima\Services\Panels\Drivers\Guard::guardDisplayUsername($svcUsername, $newPanel),
                'old_panel' => $oldPanelName,
                'new_panel' => $newPanel['name_panel'],
                'balance' => $balanceAfter,
                'when' => $timejalali,
            ]);
            $otherservice = (string)(\Faoxima\Core\Database\Db::select('topicid', 'idreport', 'report', 'otherservice', 'select')['idreport'] ?? '');
            try {
                telegram('sendmessage', [
                    'chat_id'           => $channel,
                    'message_thread_id' => $otherservice,
                    'text'              => $text,
                    'parse_mode'        => 'HTML',
                ]);
            } catch (Throwable $_) {  }
        }

        \Faoxima\Api\Runtime\Logger::debug('Service change_location completed', [
            'user'      => $this->user['id'],
            'invoice'   => $invoice['id_invoice'] ?? null,
            'old_panel' => $oldPanelName,
            'new_panel' => $newPanel['name_panel'],
        ]);

        \Faoxima\Api\Runtime\Response::ok([
            'kind'             => 'change_location_done',
            'operation_id'     => $move['operation_id'],
            'message'          => \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_serviceaction_changeloc_success_tpl', '✅ موقعیت اشتراک شما با موفقیت به «{panel_name}» تغییر کرد.'), ['panel_name' => $newPanel['name_panel']]),
            'username'         => $svcUsername,
            'panel_name'       => (string)$newPanel['name_panel'],
            'subscription_url' => $subLink,
            'configs'          => $newConfigs,
        ]);
    }


}

