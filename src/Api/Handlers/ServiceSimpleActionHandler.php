<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use ManagePanel;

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
                $this->handleToggleStatus($invoice);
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


    private function handleToggleStatus(array $invoice): void
    {
        $desired = \Faoxima\Api\Runtime\Input::string($this->data, 'desired_status');
        if (!in_array($desired, ['active', 'disabled'], true)) {
            \Faoxima\Api\Runtime\Response::fail(409, 'جزئیات اشتراک را دوباره باز و وضعیت موردنظر را تأیید کنید.');
        }
        $result = \Faoxima\Services\Subscriptions\SubscriptionStatus::change(
            \Faoxima\Api\Runtime\Db::pdo(), new ManagePanel(), $invoice, $desired
        );
        if ($result['code'] !== 200) {
            \Faoxima\Api\Runtime\Response::fail($result['code'], $result['message']);
        }
        \Faoxima\Api\Runtime\Response::ok([
            'kind' => 'done',
            'message' => $result['message'],
            'status' => $desired,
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
        $report =
            "⚠️ گزارش اختلال اشتراک (از مینی‌اپ)\n\n" .
            "<blockquote>شناسهٔ تلگرام کاربر: <code>{$userId}</code>" . ($userName !== '' ? ' (@' . htmlspecialchars($userName, ENT_QUOTES) . ')' : '') . "</blockquote>\n" .
            "<blockquote>🌍 پنل: " . htmlspecialchars((string)$invoice['Service_location'], ENT_QUOTES) . "</blockquote>\n" .
            "<blockquote>🛍 نام پلن: " . htmlspecialchars((string)$invoice['name_product'], ENT_QUOTES) . "</blockquote>\n" .
            "<blockquote>👤 نام اشتراک: <code>" . htmlspecialchars((string)$invoice['username'], ENT_QUOTES) . "</code></blockquote>\n" .
            "<blockquote>شماره سفارش: <code>" . htmlspecialchars((string) $invoice['id_invoice'], ENT_QUOTES) . "</code></blockquote>\n" .
            ($userText !== '' ? "\n<blockquote>📝 توضیحات کاربر:\n" . htmlspecialchars($userText, ENT_QUOTES) . "</blockquote>\n" : '');

        if (!\Faoxima\Telegram\Support\DisputeReports::deliver($this->setting, $report)) {
            \Faoxima\Api\Runtime\Response::fail(502, 'ارسال گزارش اختلال تأیید نشد. دوباره تلاش کنید یا از بخش پشتیبانی پیام دهید.');
        }

        \Faoxima\Api\Runtime\Response::ok([
            'kind'    => 'done',
            'message' => '✅ گزارش اختلال شما برای ادمین ارسال شد',
        ]);
    }
}

