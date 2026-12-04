<?php

declare(strict_types=1);

namespace Faoxima\Admin\Security;

use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class LoginAttempts
{
    private const WINDOW_SECONDS = 600;
    private const MAX_ATTEMPTS = 12;

    public static function admit(PDO $pdo, string $ip, int $now): bool
    {
        $key = hash('sha256', $ip);
        $window = intdiv($now, self::WINDOW_SECONDS) * self::WINDOW_SECONDS;
        return Store::tx($pdo, static function (PDO $pdo) use ($key, $window): bool {
            $stmt = $pdo->prepare('INSERT INTO admin_login_attempt (client_key, window_started, attempts) VALUES (?, ?, 1)
                ON DUPLICATE KEY UPDATE attempts = LEAST(?, attempts + 1)');
            $stmt->execute([$key, $window, self::MAX_ATTEMPTS + 1]);
            $stmt = $pdo->prepare('SELECT attempts FROM admin_login_attempt WHERE client_key = ? AND window_started = ?');
            $stmt->execute([$key, $window]);
            return (int) $stmt->fetchColumn() <= self::MAX_ATTEMPTS;
        });
    }

    public static function purge(PDO $pdo, int $now): void
    {
        $stmt = $pdo->prepare('DELETE FROM admin_login_attempt WHERE window_started < ? LIMIT 500');
        $stmt->execute([$now - 86400]);
    }
}
