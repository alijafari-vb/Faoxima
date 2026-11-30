<?php

namespace Faoxima\Cron\Services;

use Faoxima\Core\Database\SelectCache;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Cron\Runtime\CronRuntime;
use Faoxima\Cron\Runtime\TaskState;
use Faoxima\Services\Panels\Drivers\Marzban;
use Faoxima\Services\Panels\Drivers\PasarGuard;
use Faoxima\Services\Panels\Drivers\Rebecca;
use PDO;

final class OnHoldNotifier
{
    private PDO $pdo;
    private $setting;

    public function __construct(PDO $pdo, $setting)
    {
        $this->pdo = $pdo;
        $this->setting = $setting;
    }

    public function run(): void
    {
        $this->scanMarzban();
        if (method_exists(PasarGuard::class, 'pasarguardGetUsersByStatus')) {
            $this->scan('pasarguard', static function (string $panel): array {
                $result = PasarGuard::pasarguardGetUsersByStatus($panel, 'on_hold');
                return (!empty($result['status']) && is_array($result['users'] ?? null)) ? $result['users'] : [];
            });
        }
        if (method_exists(Rebecca::class, 'rebeccaGetOnHoldUsers')) {
            $this->scan('rebecca', static function (string $panel): array {
                $result = Rebecca::rebeccaGetOnHoldUsers($panel);
                return (!empty($result['status']) && is_array($result['users'] ?? null)) ? $result['users'] : [];
            });
        }
        if (CronRuntime::rx_cron_time_up()) {
            TaskState::rx_cron_task_defer('time_budget', 60);
        } else {
            TaskState::rx_cron_task_complete('on_hold_finished');
        }
    }

    private function panels(string $type): \PDOStatement
    {
        $stmt = $this->pdo->prepare("SELECT * FROM marzban_panel WHERE type = '" . $type . "' ORDER BY RAND() LIMIT 25");
        $stmt->execute();
        return $stmt;
    }

    private function scanMarzban(): void
    {
        $panels = $this->panels('marzban');
        while ($panel = $panels->fetch(PDO::FETCH_ASSOC)) {
            if (CronRuntime::rx_cron_time_up()) {
                TaskState::rx_cron_task_defer('time_budget', 60);
                break;
            }
            $users = Marzban::getusers($panel['name_panel'], "on_hold")['users'] ?? null;
            if (!is_array($users)) {
                continue;
            }
            foreach ($users as $user) {
                if (CronRuntime::rx_cron_time_up()) {
                    break 2;
                }
                if (($user['status'] ?? '') === "Unsuccessful") {
                    continue;
                }
                $this->notify($panel['name_panel'], $user['username'], $user['status'] ?? '');
            }
        }
    }

    private function scan(string $type, callable $fetchUsers): void
    {
        $panels = $this->panels($type);
        while ($panel = $panels->fetch(PDO::FETCH_ASSOC)) {
            if (CronRuntime::rx_cron_time_up()) {
                break;
            }
            foreach ($fetchUsers($panel['name_panel']) as $user) {
                if (CronRuntime::rx_cron_time_up()) {
                    break 2;
                }
                $this->notify($panel['name_panel'], $user['username'] ?? '', $user['status'] ?? '');
            }
        }
    }

    private function notify(string $panel, string $username, string $status): void
    {
        if ($status !== 'on_hold' || $username === '') {
            return;
        }
        $stmt = $this->pdo->prepare("SELECT * FROM invoice WHERE Service_location = ? AND BINARY username = ?
            AND Status IN ('active', 'on_hold', 'send_on_hold') LIMIT 2");
        $stmt->execute([$panel, $username]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            return;
        }
        $invoice = $rows[0];
        $id = (string) $invoice['id_invoice'];
        $days = max(0, (int) $this->setting['on_hold_day']);
        if (!SubscriptionInvoice::holdChange($this->pdo, $id)) {
            return;
        }
        try {
            $current = SubscriptionInvoice::find($this->pdo, (string) $invoice['id_user'], $username, $id);
            if (!$current || $current['Service_location'] !== $panel || (int) $current['time_sell'] <= 0
                || !in_array($current['Status'], ['active', 'on_hold', 'send_on_hold'], true)
                || time() - (int) $current['time_sell'] < $days * 86400) {
                return;
            }
            $notices = json_decode((string) ($current['notifctions'] ?? ''), true);
            $notices = is_array($notices) ? $notices : [];
            if (!empty($notices['on_hold_reminded'])
                || ($current['Status'] === 'send_on_hold' && !array_key_exists('on_hold_reminded', $notices))) {
                return;
            }
            $text = \Faoxima\Telegram\Support\MessageTemplates::get('notify_on_hold_reminder', [
                'username' => $username, 'days' => $days, 'support' => $this->setting['id_support'],
            ]);
            $delivery = sendmessage($current['id_user'], $text, null, 'HTML');
            if (!empty($delivery['ok'])) {
                $notice = $this->pdo->prepare("UPDATE invoice SET notifctions = JSON_SET(
                    IF(JSON_VALID(notifctions), notifctions, '{}'), '$.on_hold_reminded', 1), Status = 'send_on_hold'
                    WHERE id_invoice = ? AND id_user = ? AND Service_location = ? AND BINARY username = ? AND Status = ?");
                $notice->execute([$id, $current['id_user'], $panel, $username, $current['Status']]);
                SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
            }
        } finally {
            SubscriptionInvoice::releaseChange($this->pdo, $id);
        }
    }
}
