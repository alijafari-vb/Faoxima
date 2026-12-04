<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Support;

use Faoxima\Core\Database\Db;
use Throwable;

final class DisputeReports
{
    public static function deliver(array $setting, string $summary, ?string $details = null, ?string $keyboard = null): bool
    {
        $channel = trim((string) ($setting['Channel_Report'] ?? ''));
        if ($channel !== '') {
            $topic = Db::select('topicid', 'idreport', 'report', 'otherservice', 'select');
            $topic = is_array($topic) ? ($topic['idreport'] ?? '') : $topic;
            $payload = ['chat_id' => $channel, 'text' => $summary, 'parse_mode' => 'HTML'];
            if (ctype_digit((string) $topic) && (int) $topic > 0) {
                $payload['message_thread_id'] = (int) $topic;
            }
            try {
                $response = telegram('sendmessage', $payload);
                if (!empty(is_object($response) ? $response->ok : $response['ok'])) {
                    return true;
                }
            } catch (Throwable $error) {
                error_log('Subscription dispute channel delivery failed: ' . get_class($error));
            }
        }

        $admins = Db::select('admin', '*', null, null, 'fetchAll');
        $sent = false;
        foreach (is_array($admins) ? $admins : [] as $admin) {
            if (empty($admin['id_admin']) || ($admin['rule'] ?? 'Seller') === 'Seller') {
                continue;
            }
            try {
                $response = sendmessage($admin['id_admin'], $details ?? $summary, $keyboard, 'HTML');
                $sent = $sent || !empty(is_object($response) ? $response->ok : $response['ok']);
            } catch (Throwable $error) {
                error_log('Subscription dispute administrator delivery failed: ' . get_class($error));
            }
        }
        return $sent;
    }
}
