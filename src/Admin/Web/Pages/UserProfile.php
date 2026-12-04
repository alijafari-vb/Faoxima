<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

final class UserProfile
{
    public const VIEWS = [
        'overview' => ['نمای کلی', 'grid'],
        'wallet' => ['کیف پول', 'wallet'],
        'history' => ['سوابق', 'clock'],
        'settings' => ['تنظیمات', 'shield'],
    ];

    public static function listContext(array $input): array
    {
        return array_filter(array_intersect_key($input, array_flip(['q', 'role', 'ufilter', 'p'])), 'is_string');
    }

    public static function view(array $input, bool $canManage): string
    {
        if (!$canManage) return 'overview';
        $requested = $input['profile_view'] ?? null;
        if (is_string($requested) && isset(self::VIEWS[$requested])) return $requested;
        if (($input['activity_source'] ?? '') === 'wallet_ledger') return 'wallet';
        foreach (array_keys($input) as $key) {
            if (str_starts_with((string) $key, 'activity_')) return 'history';
        }
        return 'overview';
    }

    public static function url(string $id, array $listContext, string $view = 'overview', string $fragment = ''): string
    {
        $query = ['id' => $id] + ($view === 'overview' ? [] : ['profile_view' => $view]) + $listContext;
        return 'user.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . $fragment;
    }
}
