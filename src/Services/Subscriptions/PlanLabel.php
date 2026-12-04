<?php

namespace Faoxima\Services\Subscriptions;

final class PlanLabel
{
    public static function escapedDisplay(array $row): string
    {
        return htmlspecialchars(self::display($row) ?? (string) ($row['name_product'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function terms(array $row): array
    {
        $volume = $row['Volume_constraint'] ?? $row['Volume'] ?? null;
        $duration = $row['Service_time'] ?? null;
        $unit = \Faoxima\Core\Support\Formatting::rxInvoiceVolumeUnit($row) === 'MB' ? 'مگ' : 'گیگ';
        $size = is_numeric($volume) ? rtrim(rtrim(number_format((float) $volume, 2, '.', ''), '0'), '.') : '';
        $timeUnit = ($row['name_product'] ?? '') === 'سرویس تست' ? 'ساعت' : 'روز';
        return [
            !is_numeric($volume) || $volume < 0 ? '—' : ($volume > 0 ? "$size $unit" : 'نامحدود'),
            !is_numeric($duration) || $duration < 0 ? '—' : ($duration > 0 ? (int) $duration . " $timeUnit" : 'نامحدود'),
        ];
    }

    public static function offer(array $row): string
    {
        [$traffic, $time] = self::terms($row);
        return ($traffic === 'نامحدود' ? 'حجم نامحدود' : $traffic) . ' · '
            . ($time === 'نامحدود' ? 'زمان نامحدود' : $time);
    }

    public static function generatedProductName(array $row): ?string
    {
        $terms = self::readableTerms($row);
        return $terms === null ? null : 'پیش‌فرض ' . $terms;
    }

    public static function display(array $row): ?string
    {
        $name = trim((string) ($row['name_product'] ?? ''));
        if ($name === 'سرویس تست') {
            $terms = self::readableTerms($row);
            return $terms === null ? 'تست' : 'تست ' . $terms;
        }

        if (self::isCustom($row)) {
            [$traffic, $time] = self::terms($row);
            $traffic = $traffic === 'نامحدود' ? 'حجم نامحدود' : str_replace([' گیگ', ' مگ'], ['گ', 'م'], $traffic);
            $time = $time === 'نامحدود' ? 'زمان نامحدود' : str_replace(' روز', 'ر', $time);
            return $traffic === '—' && $time === '—' ? 'دلخواه' : "دلخواه ($traffic - $time)";
        }

        if ($name === '') {
            $name = self::readableTerms($row);
        }
        return $name === null ? null : 'پیش‌فرض (' . $name . ')';
    }

    public static function isCustom(array $row): bool
    {
        $code = trim((string) ($row['code_product'] ?? ''));
        if ($code !== '') {
            return in_array($code, ['customvolume', 'custom_volume'], true);
        }
        $snapshot = json_decode((string) ($row['pricing_snapshot'] ?? ''), true);
        return in_array($snapshot['product'] ?? '', ['customvolume', 'custom_volume'], true)
            || (empty($snapshot['catalog_product_id'])
                && in_array(trim((string) ($row['name_product'] ?? '')), ['⚙️ سرویس دلخواه', '🛍 حجم دلخواه', 'سرویس سفارشی'], true));
    }

    private static function readableTerms(array $row): ?string
    {
        [$traffic, $time] = self::terms($row);
        if ($traffic === '—' || $time === '—') {
            return null;
        }
        return $traffic === $time ? $traffic : "$traffic $time";
    }
}
