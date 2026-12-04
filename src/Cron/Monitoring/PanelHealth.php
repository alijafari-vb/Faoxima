<?php

declare(strict_types=1);

namespace Faoxima\Cron\Monitoring;

use PDO;
use Throwable;

final class PanelHealth
{
    /** Display horizon for a network sample, in seconds. */
    public const FRESH_SECONDS = 900;

    public static function sampleState(array $sample, int $now): string
    {
        $checked = (int)($sample['checked_at'] ?? 0);
        if ($checked <= 0) return 'waiting';
        if ($checked > $now + 60 || $now - $checked > self::FRESH_SECONDS) return 'stale';
        return (int)$sample['reachable'] === 1 ? 'success' : 'failed';
    }

    public static function record(PDO $pdo, string $panel, bool $reachable): void
    {
        try {
            $now = time();
            $stmt = $pdo->prepare('INSERT INTO panel_health (panel_code, checked_at, successful_at, reachable)
                VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE checked_at = VALUES(checked_at),
                successful_at = IF(VALUES(reachable) = 1, VALUES(successful_at), successful_at), reachable = VALUES(reachable)');
            $stmt->execute([$panel, $now, $reachable ? $now : null, $reachable ? 1 : 0]);
        } catch (Throwable $error) {
            error_log('[panel health] probe could not be recorded: ' . $error::class);
        }
    }

    public static function listing(PDO $pdo): array
    {
        $statuses = \Faoxima\Services\Renewal\ReservationStore::unresolvedSql();
        return $pdo->query("SELECT p.code_panel, p.name_panel, p.type, p.status, h.checked_at, h.successful_at, h.reachable,
            COALESCE(q.renewals, 0) AS renewals, COALESCE(i.delivery_waiting, 0) AS delivery_waiting
            FROM marzban_panel p
            LEFT JOIN panel_health h ON h.panel_code = CONVERT(p.code_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci
            LEFT JOIN (SELECT code_panel, COUNT(*) AS renewals FROM queued_renewal
                WHERE status IN ($statuses) GROUP BY code_panel) q
                ON CONVERT(q.code_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.code_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci
            LEFT JOIN (SELECT Service_location, COUNT(*) AS delivery_waiting FROM invoice
                WHERE Status IN ('unpaid', 'pending') GROUP BY Service_location) i
                ON CONVERT(i.Service_location USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.name_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci
            ORDER BY p.status = 'active' DESC, p.name_panel")->fetchAll(PDO::FETCH_ASSOC);
    }
}
