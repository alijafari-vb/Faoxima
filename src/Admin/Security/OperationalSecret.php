<?php

declare(strict_types=1);

namespace Faoxima\Admin\Security;

final class OperationalSecret
{
    public static function matches(string $environmentKey, mixed $provided): bool
    {
        $expected = getenv($environmentKey);
        return is_string($expected) && strlen($expected) >= 32
            && is_string($provided) && hash_equals($expected, $provided);
    }
}
