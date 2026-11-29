<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use ManagePanel;
use Throwable;

final class ServiceSimpleActionHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    public function handle(): void
    {
        $this->requireMethod('POST');

        $action = \Faoxima\Api\Runtime\Input::string($this->data, 'action');
        $username = \Faoxima\Api\Runtime\Input::string($this->data, 'username');

        if ($action === '' || $username === '') {
            \Faoxima\Api\Runtime\Response::badRequest('action and username are required');
        }

        $invoice = $this->subscriptionInvoice($username, !in_array($action, ['note', 'report_problem'], true));

        $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
        if (empty($panel)) {
            \Faoxima\Api\Runtime\Response::notFound('Panel not found');
        }

        switch ($action) {
            case 'note':
                $this->handleNote($invoice);
                return;
            case 'toggle_status':
                $this->handleToggleStatus($invoice, $panel);
                return;
            case 'report_problem':
                $this->handleReportProblem($invoice, $panel);
                return;
            case 'update_info':
                ServiceHandler::invalidatePanelCache($invoice['Service_location'], $invoice['username'], $invoice['id_invoice']);
                \Faoxima\Api\Runtime\Response::ok([
                    'kind'    => 'done',
                    'message' => '✅ اطلاعات بروزرسانی شد',
                ]);
                return;
        }

        \Faoxima\Api\Runtime\Response::badRequest('Unknown simple action: ' . $action);
    }


    private function handleNote(array $invoice): void
    {
        $row = \Faoxima\Core\Database\Db::select('setting', '*', null, null, 'select');
        $statusNameCustom = is_array($row) ? (string)($row['statusnamecustom'] ?? '') : '';
        if ($statusNameCustom === 'offnamecustom') {
            \Faoxima\Api\Runtime\Response::fail(409, '❌ این قابلیت درحال حاضر در دسترس نیست');
        }

        $text = trim(\Faoxima\Api\Runtime\Input::string($this->data, 'text'));

        if (mb_strlen($text) > 200) {
            $text = mb_substr($text, 0, 200);
        }

        \Faoxima\Core\Database\Db::update('invoice', 'note', $text, 'id_invoice', $invoice['id_invoice']);

        \Faoxima\Api\Runtime\Response::ok([
            'kind'    => 'done',
            'message' => $text === '' ? '✅ یادداشت حذف شد' : '✅ یادداشت ذخیره شد',
            'note'    => $text,
        ]);
    }


    private function handleToggleStatus(array $invoice, array $panel): void
    {
        if (!\Faoxima\Services\Panels\PanelFeatures::panel_feature_enabled($panel, 'changeservice')) {
            \Faoxima\Api\Runtime\Response::fail(409, '❌ این قابلیت درحال حاضر در دسترس نیست');
        }
        if (($invoice['Status'] ?? '') === 'disablebyadmin') {
            \Faoxima\Api\Runtime\Response::fail(409, '❌ این قابلیت درحال حاضر در دسترس نیست');
        }

        $managePanel = new ManagePanel();


        $remote = $managePanel->DataUser($invoice['Service_location'], $invoice['username'], 'links', (string) $invoice['id_invoice']);
        if (!is_array($remote)) {
            \Faoxima\Api\Runtime\Response::fail(502, '❌ ارتباط با پنل برقرار نشد');
        }
        $remoteStatus = (string)($remote['status'] ?? '');
        if ($remoteStatus === 'active' && !$managePanel->HasLiveConnectionHistory($panel, $remote)) {
            \Faoxima\Api\Runtime\Response::fail(409, 'ابتدا به کانفیگ متصل شوید و سپس مجدداً تلاش کنید.');
        }
        if ($remoteStatus === 'on_hold') {
            \Faoxima\Api\Runtime\Response::fail(409, 'ابتدا به کانفیگ متصل شوید و سپس مجدداً تلاش کنید.');
        }
        if ($remoteStatus === 'Unsuccessful') {
            \Faoxima\Api\Runtime\Response::fail(502, '❌ خطایی در دریافت وضعیت اشتراک از پنل رخ داده است');
        }

        $output = $managePanel->Change_status((string)$invoice['username'], (string)$invoice['Service_location']);
        if (!is_array($output) || (string)($output['status'] ?? '') === 'Unsuccessful') {
            if (($output['code'] ?? '') === 'not_connected') {
                \Faoxima\Api\Runtime\Response::fail(409, (string)$output['msg']);
            }
            \Faoxima\Api\Runtime\Response::fail(502, '❌ تغییر وضعیت اشتراک انجام نشد. لطفاً دوباره تلاش کنید.');
        }


        $remoteAfter = $managePanel->DataUser($invoice['Service_location'], $invoice['username'], 'links', (string) $invoice['id_invoice']);
        $newStatus = is_array($remoteAfter) ? (string)($remoteAfter['status'] ?? '') : '';

        ServiceHandler::invalidatePanelCache($invoice['Service_location'], $invoice['username'], $invoice['id_invoice']);
        if (!in_array($newStatus, ['active', 'disabled'], true) || $newStatus === $remoteStatus) {
            \Faoxima\Api\Runtime\Response::fail(502, 'وضعیت جدید اشتراک تأیید نشد. پیش از اقدام دوباره، اطلاعات اشتراک را به‌روز کنید.');
        }
        \Faoxima\Core\Database\Db::update('invoice', 'Status', $newStatus, 'id_invoice', $invoice['id_invoice']);

        $msg = $newStatus === 'active'
            ? '✅ اشتراک فعال شد'
            : '✅ اشتراک غیرفعال شد';

        \Faoxima\Api\Runtime\Response::ok([
            'kind'    => 'done',
            'message' => $msg,
            'status'  => $newStatus,
        ]);
    }


    private function handleReportProblem(array $invoice, array $panel): void
    {
        if (!\Faoxima\Services\Panels\PanelFeatures::panel_feature_enabled($panel, 'disorder')) {
            \Faoxima\Api\Runtime\Response::fail(409, '❌ این قابلیت درحال حاضر در دسترس نیست');
        }

        $userText = trim(\Faoxima\Api\Runtime\Input::string($this->data, 'text'));
        if (mb_strlen($userText) > 500) {
            $userText = mb_substr($userText, 0, 500);
        }

        $userId = (string)$this->user['id'];
        $userName = (string)($this->user['username'] ?? '');
        $channel = (string)($this->setting['Channel_Report'] ?? '');
        $topicRow = \Faoxima\Core\Database\Db::select('topicid', 'idreport', 'report', 'otherservice', 'select');
        $topic = is_array($topicRow) ? (string)($topicRow['idreport'] ?? '') : '';

        $report =
            "⚠️ گزارش اختلال اشتراک (از مینی‌اپ)\n\n" .
            "<blockquote>👤 کاربر: <code>{$userId}</code>" . ($userName !== '' ? ' (@' . htmlspecialchars($userName, ENT_QUOTES) . ')' : '') . "</blockquote>\n" .
            "<blockquote>🌍 پنل: " . htmlspecialchars((string)$invoice['Service_location'], ENT_QUOTES) . "</blockquote>\n" .
            "<blockquote>🛍 محصول: " . htmlspecialchars((string)$invoice['name_product'], ENT_QUOTES) . "</blockquote>\n" .
            "<blockquote>👤 نام اشتراک: <code>" . htmlspecialchars((string)$invoice['username'], ENT_QUOTES) . "</code></blockquote>\n" .
            ($userText !== '' ? "\n<blockquote>📝 توضیحات کاربر:\n" . htmlspecialchars($userText, ENT_QUOTES) . "</blockquote>\n" : '');

        if ($channel === '') {
            \Faoxima\Api\Runtime\Response::fail(503, 'ارسال گزارش اختلال در حال حاضر در دسترس نیست. از بخش پشتیبانی استفاده کنید.');
        }
        try {
            $sent = telegram('sendmessage', [
                'chat_id'           => $channel,
                'message_thread_id' => $topic,
                'text'              => $report,
                'parse_mode'        => 'HTML',
            ]);
        } catch (Throwable $e) {
            \Faoxima\Api\Runtime\Logger::warn('Disorder report send failed', ['err' => $e->getMessage()]);
            $sent = null;
        }
        if (empty(is_object($sent) ? $sent->ok : $sent['ok'])) {
            \Faoxima\Api\Runtime\Response::fail(502, 'ارسال گزارش اختلال تأیید نشد. دوباره تلاش کنید یا از بخش پشتیبانی پیام دهید.');
        }

        \Faoxima\Api\Runtime\Response::ok([
            'kind'    => 'done',
            'message' => '✅ گزارش اختلال شما برای ادمین ارسال شد',
        ]);
    }
}

