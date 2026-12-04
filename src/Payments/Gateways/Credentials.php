<?php

declare(strict_types=1);

namespace Faoxima\Payments\Gateways;

final class Credentials
{
    public static function configured(mixed $value): bool
    {
        return is_string($value) && !in_array(strtolower(trim($value)), [
            '', '0', 'null', 'none', 'not_configured', '-', '—', 'تنظیم نشده', 'ثبت نشده',
        ], true);
    }
}
