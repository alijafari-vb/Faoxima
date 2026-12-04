<?php

declare(strict_types=1);

namespace Faoxima\Services\Panels;

final class ConnectionPolicy
{
    public const NOTICE_MODES = ['off' => 'خاموش', 'summary' => 'روشن، بدون نشانی IP', 'details' => 'روشن، با نشانی IP قبلی'];
    public const DEFAULT_COOLDOWN = 15;
    public const MAX_COOLDOWN = 1440;
    public const MAX_CUSTOM_LIMIT = 100;

    public static function supported(array $panel): bool
    {
        return in_array($panel['type'] ?? '', ['rebecca', 'x-ui_single'], true);
    }

    public static function supportsCustomLimit(array $panel): bool
    {
        return self::supported($panel) && ($panel['national_net_status'] ?? '') !== 'on_national_net';
    }

    public static function customIpLimit(array $panel): int
    {
        $settings = self::settings($panel);
        $limit = self::readInt($settings['custom_ip_limit'] ?? null, self::MAX_CUSTOM_LIMIT);
        return self::supportsCustomLimit($panel) ? ($limit ?? 0) : 0;
    }

    public static function notification(array $panel): array
    {
        $settings = self::settings($panel);
        $mode = $settings['ip_notice_mode'] ?? 'details';
        return [
            'mode' => is_string($mode) && isset(self::NOTICE_MODES[$mode]) ? $mode : 'details',
            'cooldown' => self::readInt($settings['ip_notice_cooldown'] ?? null, self::MAX_COOLDOWN) ?? self::DEFAULT_COOLDOWN,
            'revision' => is_string($settings['ip_notice_revision'] ?? null) ? $settings['ip_notice_revision'] : '',
        ];
    }

    private static function settings(array $panel): array
    {
        $settings = json_decode((string) ($panel['shop_features'] ?? ''), true);
        return is_array($settings) ? $settings : [];
    }

    private static function readInt(mixed $value, int $max): ?int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[0-9]{1,4}\z/', (string) $value)) {
            return null;
        }
        return (int) $value <= $max ? (int) $value : null;
    }
}
