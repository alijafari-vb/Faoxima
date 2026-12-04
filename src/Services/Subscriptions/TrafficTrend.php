<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

final class TrafficTrend
{
    private const MIN_WINDOW = 21600;
    private const MAX_WINDOW = 86400;
    private const FRESH_FOR = 129600;

    public static function sample(array $data, array $previous, int $now): ?array
    {
        if (($data['status'] ?? '') !== 'active' || !is_numeric($data['data_limit'] ?? null)
            || !is_numeric($data['used_traffic'] ?? null) || !array_key_exists('expire', $data)) {
            return null;
        }
        $limit = (int) $data['data_limit'];
        $used = (int) $data['used_traffic'];
        $expires = (int) $data['expire'];
        if ($used < 0 || $limit <= $used) {
            return null;
        }
        $trend = $previous['traffic_sample'] ?? [];
        $start = (int) ($trend['start'] ?? 0);
        $base = (int) ($trend['base'] ?? $used);
        if (($trend['limit'] ?? null) !== $limit || ($trend['expires'] ?? null) !== $expires
            || $used < (int) ($trend['last_usage'] ?? 0) || $start <= 0 || $now - $start > self::FRESH_FOR) {
            $start = $now;
            $base = $used;
        }
        $duration = $now - $start;
        $estimatedAt = $duration < self::MIN_WINDOW && $start !== $now
            ? ($trend['estimated_at'] ?? null) : null;
        $delta = $used - $base;
        if ($duration >= self::MIN_WINDOW && $delta > 0) {
            $timeLeft = ($limit - $used) * ($duration / $delta);
            if ($timeLeft <= 2592000) {
                $estimatedAt = $now + max(1, (int) round($timeLeft));
            }
        }
        return [
            'start' => $duration >= self::MAX_WINDOW ? $now : $start,
            'base' => $duration >= self::MAX_WINDOW ? $used : $base,
            'limit' => $limit, 'expires' => $expires, 'last_usage' => $used,
            'checked_at' => $now, 'estimated_at' => $estimatedAt,
        ];
    }

    public static function forecast(array $invoice, int $now): ?array
    {
        $info = json_decode((string) ($invoice['user_info'] ?? ''), true);
        $sample = $info['traffic_sample'] ?? [];
        $estimate = (int) ($sample['estimated_at'] ?? 0);
        $checked = (int) ($sample['checked_at'] ?? 0);
        if ($estimate <= $now || $checked <= 0 || $now - $checked > self::FRESH_FOR
            || !in_array($invoice['Status'] ?? '', ['active', 'sendedwarn'], true)) {
            return null;
        }
        return ['estimated_at' => $estimate, 'checked_at' => $checked];
    }
}
