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

    public static function identify(?PDO $pdo, string $channel, string $role, ?string $id = null): void
    {
        if ($pdo === null || ($role === 'user' && ($id === null || $id === ''))) {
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
