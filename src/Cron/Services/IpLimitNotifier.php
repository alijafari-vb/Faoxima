<?php

namespace Faoxima\Cron\Services;

use Faoxima\Cron\Runtime\CronRuntime;
use Faoxima\Cron\Runtime\TaskState;
use Faoxima\Services\Panels\ConnectionPolicy;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\Drivers\XuiSingle;
use Faoxima\Telegram\Support\MessageTemplates;
use PDO;

final class IpLimitNotifier
{
    private PDO $pdo;
    private string $cursorFile;
    private string $cursor = '';
    private array $panels = [];
    private array $rebeccaInsights = [];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->cursorFile = CronRuntime::rx_cron_runtime_dir() . DIRECTORY_SEPARATOR . 'ip_block_notify.cursor';
    }

    public function run(): void
    {
        $this->loadCursor();
        $this->loadPanels();
        $this->rebeccaInsights = [];

        if ($this->panels !== []) {
            $invoices = $this->batchAfter($this->cursor);
            if ($invoices === [] && $this->cursor !== '') {
                $invoices = $this->batchAfter('');
            }
            $last = '';
            foreach ($invoices as $invoice) {
                if (CronRuntime::rx_cron_time_up()) {
                    break;
                }
                $this->inspect($invoice);
                $last = (string) $invoice['id_invoice'];
            }
            $this->saveCursor($last);
        }
        TaskState::rx_cron_task_complete('ip_block_notify_finished');
    }

    private function loadCursor(): void
    {
        if (is_file($this->cursorFile)) {
            $raw = trim((string) @file_get_contents($this->cursorFile));
            if ($raw !== '' && strlen($raw) <= 200) {
                $this->cursor = $raw;
            }
        }
    }

    private function loadPanels(): void
    {
        $this->panels = [];
        $stmt = $this->pdo->query("SELECT * FROM marzban_panel WHERE type IN ('x-ui_single', 'rebecca') AND ip_limit_guard = 'onipguard'");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $panel) {
            $notice = ConnectionPolicy::notification($panel);
            if ($notice['mode'] !== 'off') {
                $this->panels[$panel['id']] = ['panel' => $panel, 'notice' => $notice];
            }
        }
    }

    private function batchAfter(string $bound): array
    {
        $placeholders = implode(', ', array_fill(0, count($this->panels), '?'));
        $stmt = $this->pdo->prepare("
            SELECT i.id_invoice, i.id_user, i.username, i.Service_location, i.ip_limit, i.ip_last_seen, p.id AS provider_id
            FROM invoice i
            INNER JOIN marzban_panel p ON p.name_panel = CONVERT(i.Service_location USING utf8mb4) COLLATE utf8mb4_unicode_ci
            WHERE p.id IN ($placeholders)
              AND i.Status = 'active'
              AND i.ip_limit IS NOT NULL AND i.ip_limit <> '0'
              AND i.id_invoice > ?
            ORDER BY i.id_invoice ASC
            LIMIT 25
        ");
        $stmt->execute([...array_keys($this->panels), $bound]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function inspect(array $invoice): void
    {
        ['panel' => $panel, 'notice' => $notice] = $this->panels[$invoice['provider_id']];
        $limit = (int) $invoice['ip_limit'];
        if ($limit <= 0) {
            return;
        }
        $username = (string) $invoice['username'];
        if ($panel['type'] === 'rebecca') {
            $insights = $this->rebeccaInsights[$panel['id']] ??= Rebecca::rebeccaClientIpIndex($panel['name_panel']);
            $ips = !empty($insights['status']) ? ($insights['users'][$username] ?? []) : null;
        } else {
            $summary = XuiSingle::xui_client_ip_summary($panel, $username);
            $ips = !empty($summary['status']) ? ($summary['raw'] ?? []) : null;
        }
        if ($ips === null) {
            return;
        }

        $old = json_decode((string) $invoice['ip_last_seen'], true);
        $current = self::normalizeIps($ips);
        // Keep an empty observation as a baseline, so a reconnect after inactivity does not look like a replacement.
        $samePolicy = is_array($old) && ($old['revision'] ?? null) === $notice['revision']
            && ($old['limit'] ?? null) === $limit && ($old['provider'] ?? null) === (string) $panel['code_panel'];
        $previous = $samePolicy ? self::normalizeIps($old['ips'] ?? []) : [];
        if ($samePolicy && $current === $previous) {
            return;
        }
        $now = time();
        $lastNotice = $samePolicy ? (int) ($old['notified_at'] ?? 0) : 0;
        $dropped = array_diff($previous, $current);
        $replaced = count($previous) >= $limit && $dropped !== [] && array_diff($current, $previous) !== [];
        $notify = $replaced && $lastNotice <= $now - $notice['cooldown'] * 60;
        $state = [
            'ips' => $current,
            'notified_at' => $notify ? $now : $lastNotice,
            'revision' => $notice['revision'],
            'limit' => $limit,
            'provider' => (string) $panel['code_panel'],
        ];
        $save = $this->pdo->prepare("UPDATE invoice i JOIN marzban_panel p ON p.id=?
            SET i.ip_last_seen=?
            WHERE i.id_invoice=? AND i.id_user=? AND i.username=? AND i.Service_location=? AND i.ip_limit=?
                AND i.Status='active' AND BINARY i.ip_last_seen <=> ?
                AND p.ip_limit_guard='onipguard' AND BINARY p.shop_features <=> ?");
        $save->execute([
            $panel['id'], json_encode($state, JSON_THROW_ON_ERROR), $invoice['id_invoice'], $invoice['id_user'], $username,
            $invoice['Service_location'], $invoice['ip_limit'], $invoice['ip_last_seen'], $panel['shop_features'] ?? null,
        ]);
        if ($notify && $save->rowCount() === 1) {
            $vars = ['order_id' => $invoice['id_invoice']];
            $text = $notice['mode'] === 'summary'
                ? MessageTemplates::get('notify_ip_changed_summary', $vars)
                : MessageTemplates::get('notify_ip_dropped', $vars + ['ips' => implode(', ', $dropped)]);
            sendmessage($invoice['id_user'], $text, null, 'HTML');
        }
    }

    private static function normalizeIps(array $ips): array
    {
        $normalized = [];
        foreach ($ips as $value) {
            if (is_string($value) && filter_var(trim($value), FILTER_VALIDATE_IP) !== false) {
                $ip = inet_ntop(inet_pton(trim($value)));
                $normalized[$ip] = $ip;
            }
        }
        sort($normalized, SORT_STRING);
        return $normalized;
    }

    private function saveCursor(string $next): void
    {
        if ($next !== '' && $next !== $this->cursor) {
            $tmp = $this->cursorFile . '.tmp';
            if (@file_put_contents($tmp, $next, LOCK_EX) !== false) {
                @rename($tmp, $this->cursorFile);
                $this->cursor = $next;
            }
        }
    }
}
