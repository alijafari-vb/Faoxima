<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use PDO;

final class SubscriptionInvoice
{
    public static function holdChange(PDO $pdo, string $invoiceId): bool
    {
        return \Faoxima\Orders\Checkout\Checkout::holdConfirmation($pdo, 'subscription', 'change', $invoiceId);
    }

    public static function releaseChange(PDO $pdo, string $invoiceId): void
    {
        \Faoxima\Orders\Checkout\Checkout::releaseConfirmation($pdo, 'subscription', 'change', $invoiceId);
    }

    public static function canExtend(array $invoice): bool
    {
        return in_array($invoice['Status'] ?? '', [
            'active', 'sendedwarn', 'end_of_time', 'end_of_volume', 'expired', 'limited', 'send_on_hold', 'on_hold',
        ], true);
    }

    public static function find(PDO $pdo, string $owner, string $username, ?string $invoiceId = null): ?array
    {
        $params = [$owner, $username];
        $scope = 'id_user = ? AND BINARY username = ? AND ' . ServiceSearch::ADMIN_STATUS;
        if ($invoiceId !== null) {
            $scope .= ' AND BINARY id_invoice = ?';
            $params[] = $invoiceId;
        }
        $stmt = $pdo->prepare("SELECT * FROM invoice WHERE $scope LIMIT 2");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 ? $rows[0] : null;
    }

    public static function sharesPanelAccount(PDO $pdo, array $invoice): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM invoice WHERE Service_location = ? AND BINARY username = ?
            AND BINARY id_invoice <> ? AND ' . ServiceSearch::ADMIN_STATUS . ' LIMIT 1');
        $stmt->execute([$invoice['Service_location'], $invoice['username'], $invoice['id_invoice']]);
        return $stmt->fetchColumn() !== false;
    }

    public static function forPayment(
        PDO $pdo, string $owner, string $username, array $reference, ?int $paymentCreatedAt = null
    ): ?array {
        $id = (string) ($reference['invoice_id'] ?? '');
        $panel = (string) ($reference['invoice_panel'] ?? '');
        if ($id !== '') {
            $invoice = self::find($pdo, $owner, $username, $id);
            return $invoice !== null && ($panel === '' || $panel === $invoice['Service_location'])
                && !self::sharesPanelAccount($pdo, $invoice) ? $invoice : null;
        }

        // A legacy name is safe only when no other row (including archived rows) used it.
        $stmt = $pdo->prepare('SELECT * FROM invoice WHERE BINARY username = ? LIMIT 2');
        $stmt->execute([$username]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || (string) $rows[0]['id_user'] !== $owner
            || $paymentCreatedAt === null || (int) $rows[0]['time_sell'] <= 0
            || (int) $rows[0]['time_sell'] > $paymentCreatedAt) {
            return null;
        }

        return self::find($pdo, $owner, $username, (string) $rows[0]['id_invoice']);
    }

    public static function paymentTime(string $raw): ?int
    {
        $raw = ServiceSearch::asciiDigits(trim($raw));
        if (preg_match('/^[0-9]{10}$/D', $raw)) {
            return (int) $raw;
        }
        if (preg_match('~^([0-9]{4})[/-]([0-9]{1,2})[/-]([0-9]{1,2})(.*)$~D', $raw, $date)
            && (int) $date[1] < 1700) {
            if (!function_exists('jalali_to_gregorian')) {
                return null;
            }
            [$year, $month, $day] = jalali_to_gregorian((int) $date[1], (int) $date[2], (int) $date[3]);
            $raw = sprintf('%04d-%02d-%02d%s', $year, $month, $day, $date[4]);
        }
        $parsed = $raw === '' ? false : strtotime(str_replace('/', '-', $raw));
        return $parsed === false ? null : $parsed;
    }

    public static function savePanelSnapshot(PDO $pdo, array $invoice, array $panelData, bool $usageOnly = false): string
    {
        $current = $invoice['Status'];
        if (($panelData['username'] ?? $invoice['username']) !== $invoice['username']
            || !isset($panelData['status']) || $panelData['status'] === 'Unsuccessful') {
            return $current;
        }
        $panelData['status'] = SubscriptionStatus::providerState($panelData, time());
        $status = SubscriptionStatus::observed($current, $panelData['status']);
        $panelData = ServiceSearch::preservePanelUserId($invoice, $panelData);
        if ($usageOnly) {
            $cached = json_decode((string) ($invoice['user_info'] ?? ''), true);
            $panelData = array_intersect_key($panelData, array_flip([
                'status', 'panel_user_id', 'username', 'expire', 'used_traffic', 'data_limit', 'online_at', 'on_hold_expire_duration',
            ])) + (is_array($cached) && ($cached['username'] ?? $invoice['username']) === $invoice['username'] ? $cached : []);
        }
        $json = json_encode($panelData, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > 65535) {
            return $current;
        }
        $clearInvalidation = $status === 'active' && $status !== $current && array_key_exists('invalidated_at', $invoice)
            ? ', invalidated_at = NULL' : '';
        $params = [$json, $status, $invoice['id_invoice'], $invoice['id_user'], $invoice['username'], $invoice['Service_location'], $current];
        $where = 'id_invoice = ? AND id_user = ? AND BINARY username = ? AND Service_location = ? AND Status = ?';
        if (array_key_exists('user_info', $invoice)) {
            $where .= ' AND BINARY user_info <=> ?';
            $params[] = $invoice['user_info'];
        }
        if (array_key_exists('subscription_token', $invoice)) {
            $where .= ' AND subscription_token <=> ?';
            $params[] = $invoice['subscription_token'];
        }
        $stmt = $pdo->prepare("UPDATE invoice SET user_info = ?, Status = ? $clearInvalidation WHERE $where");
        if ($status !== $current) {
            \Faoxima\Admin\Activity\ActivityActor::observeSubscription($pdo, static fn () => $stmt->execute($params));
        } else {
            $stmt->execute($params);
        }
        if ($stmt->rowCount() > 0) {
            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $invoice['id_invoice']);
            return $status;
        }
        return $current;
    }

    public static function paymentReference(array $invoice): array
    {
        return [
            'invoice_id' => (string) $invoice['id_invoice'],
            'invoice_panel' => (string) $invoice['Service_location'],
        ];
    }
}
