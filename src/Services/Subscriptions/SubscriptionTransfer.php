<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Core\Database\Db;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use PDO;

final class SubscriptionTransfer
{
    public static function toUser(PDO $pdo, $provider, array $invoice, string $owner, string $recipient): string
    {
        $target = ServiceSearch::numericId($recipient);
        if ($target === null || $target === $owner) {
            return 'شناسهٔ تلگرام یک کاربر دیگر را وارد کنید.';
        }
        if ((string) $invoice['id_user'] !== $owner || !SubscriptionRefunds::eligible($invoice)
            || SubscriptionInvoice::sharesPanelAccount($pdo, $invoice)) {
            return 'این اشتراک در وضعیت قابل انتقال نیست.';
        }

        $panel = (string) $invoice['Service_location'];
        $name = (string) $invoice['username'];
        $id = (string) $invoice['id_invoice'];
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return 'عملیات دیگری روی این اشتراک در حال انجام است.';
        }
        $remote = $provider->DataUser($panel, $name, 'links', $id);
        if (!in_array($remote['status'] ?? '', ['active', 'on_hold'], true)) {
            return 'وضعیت اشتراک روی پنل اجازهٔ انتقال نمی‌دهد.';
        }
        $panelRow = Db::select('marzban_panel', '*', 'name_panel', $panel, 'select');
        $rotateAccess = ($panelRow['type'] ?? '') === 'rebecca';
        if ($rotateAccess) {
            $liveId = ServiceSearch::livePanelUserId($pdo, $invoice, $remote['panel_user_id'] ?? null);
            $expected = ServiceSearch::cachedPanelUserId($invoice);
            if ($liveId === null || ($expected !== null && $expected !== $liveId)) {
                return 'هویت اشتراک در ربکا تأیید نشد. از پشتیبانی پیگیری کنید.';
            }
            SubscriptionAccess::ensureTokenColumn($pdo);
        }
        SubscriptionRefunds::ensureSchema($pdo);
        Statistics::rx_stats_ensure_sales_history($pdo);

        $error = Store::tx($pdo, static function (PDO $pdo) use ($id, $owner, $target, $panel, $name, $provider, $rotateAccess): string {
            $current = SubscriptionRefunds::invoice($pdo, $id, $owner, true);
            if ($current === null || !SubscriptionRefunds::eligible($current)
                || $current['Service_location'] !== $panel || $current['username'] !== $name) {
                return 'وضعیت اشتراک تغییر کرده است. دوباره از فهرست اشتراک‌ها باز کنید.';
            }
            $find = $pdo->prepare("SELECT 1 FROM user WHERE id = ? AND COALESCE(User_Status, '') <> 'block'");
            $find->execute([$target]);
            if ($find->fetchColumn() === false) {
                return 'کاربر مقصد پیدا نشد یا امکان دریافت اشتراک ندارد.';
            }

            $find = $pdo->prepare("SELECT 1 FROM cancel_service WHERE id_invoice = ? AND status IN ('waiting', 'processing') LIMIT 1");
            $find->execute([$id]);
            if ($find->fetchColumn() !== false) {
                return 'برای این اشتراک درخواست بازگشت وجه باز است.';
            }
            $find = $pdo->prepare("SELECT 1 FROM service_other WHERE id_user = ? AND BINARY username = ?
                AND status IN ('pending', 'review') AND type IN ('wallet_renewal', 'extra_user', 'extra_time_user', 'change_location') LIMIT 1");
            $find->execute([$owner, $name]);
            if ($find->fetchColumn() !== false) {
                return 'اشتراک در حال تغییر است. بعد از پایان عملیات دوباره تلاش کنید.';
            }
            $find = $pdo->prepare("SELECT 1 FROM Payment_report WHERE id_user = ?
                AND payment_Status IN ('waiting', 'pending', 'processing', 'reconciling', 'manual_review')
                AND SUBSTRING_INDEX(id_invoice, '|', 1) IN ('getextenduser', 'getextravolumeuser', 'getextratimeuser')
                AND BINARY SUBSTRING_INDEX(SUBSTRING_INDEX(id_invoice, '|', -1), '%', 1) = ? LIMIT 1");
            $find->execute([$owner, $name]);
            if ($find->fetchColumn() !== false) {
                return 'پرداخت یکی از سفارش‌های این اشتراک در حال بررسی است.';
            }
            $find = $pdo->prepare("SELECT 1 FROM queued_renewal WHERE id_invoice = ? AND status IN ("
                . \Faoxima\Services\Renewal\ReservationStore::unresolvedSql() . ') LIMIT 1');
            $find->execute([$id]);
            if ($find->fetchColumn() !== false) {
                return 'پیش از انتقال، وضعیت تمدید رزرو شده را مشخص کنید.';
            }

            Statistics::snapshotPurchase($pdo, $id);
            if ($rotateAccess) {
                $revoke = $provider->Revoke_sub($panel, $name);
                if (($revoke['status'] ?? '') !== 'successful') {
                    return 'تعویض لینک قبلی تأیید نشد. اشتراک هنوز در فهرست شماست.';
                }
                $proxyToken = SubscriptionAccess::newToken();
                $write = $pdo->prepare('UPDATE invoice SET id_user = ?, subscription_token = ?, user_info = ?
                    WHERE id_invoice = ? AND id_user = ?');
                // Preserve the panel identity and quota while dropping the previous connection links.
                $info = json_decode((string) ($current['user_info'] ?? ''), true);
                $info = is_array($info) ? array_intersect_key($info, array_flip(['username', 'panel_user_id', 'expire', 'data_limit', 'used_traffic'])) : [];
                $write->execute([$target, $proxyToken, json_encode($info, JSON_THROW_ON_ERROR), $id, $owner]);
            } else {
                $write = $pdo->prepare('UPDATE invoice SET id_user = ? WHERE id_invoice = ? AND id_user = ?');
                $write->execute([$target, $id, $owner]);
            }
            if ($write->rowCount() !== 1) {
                return 'انتقال اشتراک انجام نشد. دوباره تلاش کنید.';
            }
            $history = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, output, status)
                VALUES (?, ?, ?, 'transfertouser', ?, '0', '', 'done')");
            $history->execute([$owner, $name, json_encode(['invoice_id' => $id, 'recipient' => $target], JSON_THROW_ON_ERROR), date('Y/m/d H:i:s')]);
            return '';
        });

        if ($error === '') {
            SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
            SubscriptionStatus::invalidate($panel, $name, $id);
        }
        return $error;
    }
}
