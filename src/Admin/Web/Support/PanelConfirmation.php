<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Support;

use Faoxima\Admin\Security\LoginAttempts;
use InvalidArgumentException;
use PDO;

final class PanelConfirmation
{
    public static function verify(PDO $pdo, array $admin, mixed $password): void
    {
        if (!is_string($password) || $password === '' || strlen($password) > 1024) {
            throw new InvalidArgumentException('رمز عبور فعلی پنل را وارد کنید.');
        }

        $key = 'confirm:' . $admin['id_admin'] . ':' . ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!LoginAttempts::admit($pdo, $key, time())) {
            throw new InvalidArgumentException('تعداد تلاش‌های تأیید زیاد است. چند دقیقهٔ دیگر دوباره تلاش کنید.');
        }
        if (!password_verify($password, (string) ($admin['password_hash'] ?? ''))) {
            throw new InvalidArgumentException('رمز عبور فعلی درست نیست.');
        }
    }

    public static function requireCurrent(PDO $pdo, array $admin): void
    {
        $statement = $pdo->prepare('SELECT username, password_hash, rule, iplogin FROM admin WHERE id_admin = ? FOR UPDATE');
        $statement->execute([$admin['id_admin']]);
        $current = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$current || $current['password_hash'] !== $admin['password_hash'] || $current['rule'] !== $admin['rule']
            || $current['username'] !== $admin['username'] || !Csrf::fx_admin_ip_allowed($current['iplogin'])) {
            throw new InvalidArgumentException('دسترسی حساب تغییر کرده است. دوباره وارد پنل شوید.');
        }
    }
}
