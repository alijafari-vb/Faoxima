<?php

declare(strict_types=1);

namespace Faoxima\Payments\Crypto;

final class ChainAmount
{
    public static function units(string $amount, int $decimals): ?string
    {
        if (!preg_match('/\A([0-9]+)(?:\.([0-9]+))?\z/', trim($amount), $matches)) {
            return null;
        }
        $fraction = rtrim($matches[2] ?? '', '0');
        if (strlen($fraction) > $decimals) {
            return null;
        }
        return ltrim($matches[1] . str_pad($fraction, $decimals, '0'), '0') ?: '0';
    }

    public static function fromHex(string $hex): string
    {
        $decimal = '0';
        foreach (str_split($hex) as $digit) {
            $carry = hexdec($digit);
            for ($offset = strlen($decimal) - 1; $offset >= 0; --$offset) {
                $carry += ((int) $decimal[$offset]) * 16;
                $decimal[$offset] = (string) ($carry % 10);
                $carry = intdiv($carry, 10);
            }
            if ($carry !== 0) {
                $decimal = $carry . $decimal;
            }
        }
        return $decimal;
    }
}
