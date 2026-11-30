<?php

declare(strict_types=1);

namespace Faoxima\Admin\Activity;

use PDO;
use Throwable;

final class ActivityActor
{
    public static function observeSubscription(PDO $pdo, callable $write): void
    {
        $pdo->exec('SET @fx_observing_subscription = 1');
        try {
            $write();
        } finally {
            $pdo->exec('SET @fx_observing_subscription = NULL');
        }
    }

    public static function identify(?PDO $pdo, string $channel, string $role, ?string $id = null, ?\mysqli $legacy = null): void
    {
        if ($role === 'user' && ($id === null || $id === '')) {
            return;
        }
        if ($legacy !== null) {
            try {
                $statement = $legacy->prepare('SET @fx_actor_channel = ?, @fx_actor_kind = ?, @fx_actor_id = ?');
                if ($statement !== false) {
                    $statement->bind_param('sss', $channel, $role, $id);
                    $statement->execute();
                    $statement->close();
                }
                register_shutdown_function(static function () use ($legacy): void {
                    try {
                        $legacy->query('SET @fx_actor_channel = NULL, @fx_actor_kind = NULL, @fx_actor_id = NULL');
                    } catch (Throwable) {
                        // Legacy entrypoints may already have closed the connection.
                    }
                });
            } catch (Throwable $error) {
                error_log('[activity] setting legacy actor identity failed (' . $error::class . ')');
            }
        }
        if ($pdo === null) {
            return;
        }
        try {
            $pdo->prepare('SET @fx_actor_channel = ?, @fx_actor_kind = ?, @fx_actor_id = ?')->execute([$channel, $role, $id]);
            register_shutdown_function(static function () use ($pdo): void {
                try {
                    $pdo->exec('SET @fx_actor_channel = NULL, @fx_actor_kind = NULL, @fx_actor_id = NULL');
                } catch (Throwable $error) {
                    error_log('[activity] resetting actor identity failed (' . $error::class . ')');
                }
            });
        } catch (Throwable $error) {
            error_log('[activity] setting actor identity failed (' . $error::class . ')');
        }
    }
}
