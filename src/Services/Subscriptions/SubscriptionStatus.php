<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Core\Cache\RedisCache;
use Faoxima\Core\Database\Db;
use Faoxima\Services\Panels\PanelFeatures;
use PDO;

final class SubscriptionStatus
{
    public static function change(PDO $pdo, object $provider, array $invoice, string $desired, bool $asAdmin = false): array
    {
        $id = (string) $invoice['id_invoice'];
        if (!in_array($desired, ['active', 'disabled'], true)) {
            return ['code' => 409, 'message' => 'وضعیت موردنظر معتبر نیست.'];
        }
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return ['code' => 409, 'message' => 'تغییر دیگری برای این اشتراک در حال انجام است. چند لحظه بعد دوباره تلاش کنید.'];
        }

        $previousPanel = $invoice['Service_location'];
        $invoice = SubscriptionInvoice::find($pdo, (string) $invoice['id_user'], (string) $invoice['username'], $id);
        if ($invoice === null || $invoice['Service_location'] !== $previousPanel || SubscriptionInvoice::sharesPanelAccount($pdo, $invoice)) {
            return ['code' => 409, 'message' => 'هویت اشتراک قابل تأیید نیست.'];
        }
        $panel = Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
        if (!is_array($panel) || (!$asAdmin && (($invoice['Status'] ?? '') === 'disablebyadmin'
            || !PanelFeatures::panel_feature_enabled($panel, 'changeservice')))) {
            return ['code' => 409, 'message' => 'تغییر وضعیت این اشتراک در دسترس نیست.'];
        }

        $location = (string) $invoice['Service_location'];
        $name = (string) $invoice['username'];
        $live = $provider->DataUser($location, $name, 'links', $id);
        if (($live['username'] ?? $name) !== $name) {
            return ['code' => 502, 'message' => 'هویت اشتراک در پاسخ پنل تأیید نشد.'];
        }
        $current = $live['status'] ?? '';
        if ($current === 'on_hold' || (!$asAdmin && $desired === 'disabled' && $current === 'active'
            && !$provider->HasLiveConnectionHistory($panel, $live))) {
            return ['code' => 409, 'message' => 'ابتدا یک‌بار به اشتراک متصل شوید و سپس دوباره تلاش کنید.'];
        }
        if (!in_array($current, ['active', 'disabled', 'limited', 'expired'], true)) {
            return ['code' => 502, 'message' => 'دریافت وضعیت اشتراک از پنل ممکن نشد.'];
        }
        if ($current !== $desired) {
            $change = $provider->Change_status($name, $location, $desired === 'active');
            if (($change['code'] ?? '') === 'not_connected') {
                return ['code' => 409, 'message' => 'ابتدا یک‌بار به اشتراک متصل شوید و سپس دوباره تلاش کنید.'];
            }
            self::invalidate($location, $name, $id);
            $after = $provider->DataUser($location, $name, 'links', $id);
            if (($after['status'] ?? '') !== $desired || ($after['username'] ?? $name) !== $name) {
                return ['code' => 502, 'message' => 'وضعیت جدید اشتراک تأیید نشد. جزئیات اشتراک را دوباره باز کنید.'];
            }
        }

        $localStatus = $asAdmin && $desired === 'disabled' ? 'disablebyadmin' : $desired;
        if ($invoice['Status'] !== $localStatus) {
            Db::update('invoice', 'Status', $localStatus, 'id_invoice', $id);
        }
        return ['code' => 200, 'message' => $desired === 'active' ? '✅ اشتراک فعال شد' : '✅ اشتراک غیرفعال شد'];
    }

    public static function syncObserved(PDO $pdo, array $invoice, string $status): bool
    {
        if ($status === $invoice['Status'] || $invoice['Status'] === 'disablebyadmin') {
            return false;
        }
        $clearInvalidation = $status === 'active' && array_key_exists('invalidated_at', $invoice) ? ', invalidated_at = NULL' : '';
        $stmt = $pdo->prepare("UPDATE invoice SET Status = ? $clearInvalidation
            WHERE id_invoice = ? AND id_user = ? AND BINARY username = ? AND Service_location = ? AND Status = ?");
        $stmt->execute([$status, $invoice['id_invoice'], $invoice['id_user'], $invoice['username'], $invoice['Service_location'], $invoice['Status']]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $invoice['id_invoice']);
        return true;
    }

    public static function invalidate(string $panel, string $username, string $invoice): void
    {
        $prefix = 'faoxima:panelcache:' . $panel . ':' . $username;
        $specific = $prefix . ':order:' . $invoice;
        RedisCache::rx_redis_del([$prefix, $specific, $specific . ':fmt:xray', $specific . ':fmt:sing_box', $specific . ':fmt:clash_meta']);
    }

}
