<?php

namespace Faoxima\Services\Subscriptions;

final class ExtraVolumeLimits
{
    public static function forRole(array $panel, string $role): array
    {
        $minimums = $panel['mainvolume'] ?? [];
        $maximums = $panel['maxvolume'] ?? [];
        $minimums = is_array($minimums) ? $minimums : json_decode((string) $minimums, true);
        $maximums = is_array($maximums) ? $maximums : json_decode((string) $maximums, true);
        $min = max(1, (int) ($minimums[$role] ?? 1));
        $max = (int) ($maximums[$role] ?? 0);
        return [$min, $max > 0 ? $max : 9999];
    }

    public static function hint(array $panel, string $role): string
    {
        [$min, $max] = self::forRole($panel, $role);
        return $max < $min ? 'بازهٔ خرید حجم اضافه برای این گروه درست تنظیم نشده است.'
            : "حجم مجاز برای خرید اضافه: $min تا $max گیگابایت.";
    }

    public static function error(array $panel, string $role, int $amount): ?string
    {
        [$min, $max] = self::forRole($panel, $role);
        return $amount >= $min && $amount <= $max ? null : self::hint($panel, $role);
    }
}
