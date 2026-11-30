<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Orders\Catalog\Products;
use Faoxima\Services\Panels\Drivers\JovadPanel;
use PDO;

final class RelocationPolicy
{
    public static function allows(array $source, array $destination, array $user, bool $miniApp): bool
    {
        $sourceUrl = rtrim((string) ($source['url_panel'] ?? ''), '/');
        $destinationUrl = rtrim((string) ($destination['url_panel'] ?? ''), '/');
        $hidden = json_decode((string) ($destination['hide_user'] ?? ''), true);
        return ($source['changeloc'] ?? '') !== 'offchangeloc'
            && ($destination['changeloc'] ?? '') !== 'offchangeloc'
            && ($destination['status'] ?? '') === 'active'
            && in_array($destination['agent'] ?? '', [$user['agent'] ?? 'f', 'all'], true)
            && (!is_array($hidden) || !in_array((string) $user['id'], array_map('strval', $hidden), true))
            && ($source['name_panel'] ?? '') !== ($destination['name_panel'] ?? '')
            && $sourceUrl !== '' && $destinationUrl !== '' && $sourceUrl !== $destinationUrl
            && ($source['type'] ?? '') !== 'Manualsale' && ($destination['type'] ?? '') !== 'Manualsale'
            && ($source['national_net_status'] ?? '') !== 'on_national_net'
            && ($destination['national_net_status'] ?? '') !== 'on_national_net'
            && (!$miniApp || !JovadPanel::jovadMiniAppPanelBlocked($destination));
    }

    /** @return array{price:int, limit_left:?int, free_left:?int, ceiling:?int} */
    public static function quote(array $setting, array $user, array $destination): array
    {
        $limits = json_decode((string) ($setting['limitnumber'] ?? ''), true);
        $enabled = (int) ($setting['statuslimitchangeloc'] ?? 0) === 1;
        $ceiling = $enabled ? max(0, (int) ($limits['all'] ?? 0)) : null;
        $used = max(0, (int) ($user['limitchangeloc'] ?? 0));
        $free = $enabled ? max(0, min($ceiling, (int) ($limits['free'] ?? 0)) - $used) : null;
        $price = max(0, (float) ($destination['priceChangeloc'] ?? 0));
        $discount = min(100, max(0, (int) ($user['pricediscount'] ?? 0)));
        return [
            'price' => $free > 0 ? 0 : (int) round($price * (100 - $discount) / 100),
            'limit_left' => $ceiling === null ? null : max(0, $ceiling - $used),
            'free_left' => $free,
            'ceiling' => $ceiling,
        ];
    }

    public static function destinations(PDO $pdo, array $source, array $user, bool $miniApp): array
    {
        $stmt = $pdo->prepare("SELECT * FROM marzban_panel WHERE status = 'active' AND name_panel <> ?
              AND agent IN (?, 'all') ORDER BY (position = 0), position, id");
        $stmt->execute([$source['name_panel'], $user['agent'] ?? 'f']);
        return array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC),
            static fn (array $row): bool => self::allows($source, $row, $user, $miniApp)));
    }

    public static function provisioning(PDO $pdo, array $invoice, array $user, array $destination, array $remote): array
    {
        $name = (string) $invoice['username'];
        $status = SubscriptionStatus::providerState($remote, time());
        if ($status !== 'active' || ($remote['username'] ?? '') !== $name
            || !array_key_exists('data_limit', $remote) || !array_key_exists('expire', $remote)
            || ($remote['data_limit'] !== null && !is_numeric($remote['data_limit']))
            || ($remote['expire'] !== null && !is_numeric($remote['expire']))
            || ((int) $remote['data_limit'] > 0 && !is_numeric($remote['used_traffic'] ?? null))) {
            return ['error' => $status === 'on_hold'
                ? 'این اشتراک در انتظار اولین اتصال است.'
                : 'وضعیت و ماندهٔ اشتراک برای تغییر موقعیت تأیید نشد.'];
        }
        $limit = (int) $remote['data_limit'];
        $product = Products::nmProductByNameForPanel($pdo, $invoice['name_product'] ?? '', $destination['name_panel'], $user['agent'] ?? 'f');
        return [
            'expire' => (int) $remote['expire'],
            'data_limit' => $limit > 0 ? max(0, $limit - (int) $remote['used_traffic']) : 0,
            'from_id' => (string) $user['id'],
            'username' => $name,
            'type' => 'relocation',
            'ip_limit' => (int) ($invoice['ip_limit'] ?? 0),
            'hwid_limit' => (int) ($invoice['hwid_limit'] ?? 0),
            'inbounds' => is_array($product) ? ($product['inbounds'] ?? null) : null,
        ];
    }
}
