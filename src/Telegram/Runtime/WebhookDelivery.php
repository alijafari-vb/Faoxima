<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use PDO;
use RuntimeException;

final class WebhookDelivery
{
    public static function begin(PDO $pdo, string $updateId): ?string
    {
        $lock = 'fx_tg_' . substr(hash('sha256', $pdo->query('SELECT DATABASE()')->fetchColumn() . ':' . $updateId), 0, 48);
        $query = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $query->execute([$lock]);
        if ((int) $query->fetchColumn() !== 1) {
            throw new RuntimeException('telegram_update_in_progress');
        }
        try {
            $seen = $pdo->prepare('SELECT 1 FROM processed_updates WHERE update_id = ?');
            $seen->execute([$updateId]);
            if ($seen->fetchColumn() === false) {
                return $lock;
            }
        } catch (\Throwable $error) {
            self::release($pdo, $lock);
            throw $error;
        }
        self::release($pdo, $lock);
        return null;
    }

    public static function complete(PDO $pdo, string $updateId): void
    {
        $done = $pdo->prepare('INSERT IGNORE INTO processed_updates (update_id, processed_at) VALUES (?, ?)');
        $done->execute([$updateId, time()]);
    }

    public static function release(PDO $pdo, string $lock): void
    {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}
