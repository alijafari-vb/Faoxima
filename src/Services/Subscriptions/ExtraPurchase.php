<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Orders\Pricing\ExchangePricing;

final class ExtraPurchase
{
    public static function bounds(array $panel, string $role, string $kind): array
    {
        if ($kind === 'volume') {
            return ExtraVolumeLimits::forRole($panel, $role);
        }

        $min = $panel['maintime'] ?? [];
        $max = $panel['maxtime'] ?? [];
        $min = is_array($min) ? $min : json_decode((string) $min, true);
        $max = is_array($max) ? $max : json_decode((string) $max, true);
        $upper = (int) ($max[$role] ?? 0);
        return [max(1, (int) ($min[$role] ?? 1)), $upper > 0 ? $upper : 9999];
    }

    public static function timeError(array $panel, string $role, int $days): ?string
    {
        [$min, $max] = self::bounds($panel, $role, 'time');
        if ($max < $min) {
            return 'بازهٔ خرید زمان اضافه برای این گروه درست تنظیم نشده است.';
        }
        return $days >= $min && $days <= $max ? null : "زمان مجاز برای خرید اضافه از $min تا $max روز است.";
    }

    public static function unitPrice(array $panel, string $role, string $kind): float
    {
        $field = $kind === 'time' ? 'priceextratime' : 'priceextravolume';
        $price = ExchangePricing::fxPanelRawUnitPrice($panel, $field, $role) ?? 0.0;
        return (float) ExchangePricing::fxAdjustBaseToman($price, $panel, 'extra_' . $kind);
    }

    public static function finalPrice(float $price, array $panel, string $kind, int $discount): int
    {
        $discounted = ExchangePricing::fxApplyUserDiscount($price, $discount);
        return (int) round(ExchangePricing::fxFinalizeAmount($discounted, $panel, 'extra_' . $kind));
    }

    public static function stateError(string $kind, ?int $dataLimit, string $status, ?int $expire = null): ?string
    {
        if ($kind === 'time' && in_array($status, ['on_hold', 'send_on_hold'], true)) {
            return 'برای خرید زمان اضافه ابتدا اشتراک را با اولین اتصال فعال کنید.';
        }
        if ($kind === 'time' && $expire === 0) {
            return 'مدت اشتراک نامحدود است.';
        }
        if ($kind === 'volume' && $dataLimit === 0) {
            return 'این اشتراک حجم نامحدود دارد.';
        }
        return null;
    }
}
