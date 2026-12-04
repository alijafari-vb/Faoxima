<?php

namespace Faoxima\Telegram\Handlers\Gateways;

/**
 * Handler stage. Inherited by value: $dcm, $from_id, $keyboard, $message_id.
 * Inherited or exported by reference: $pdo, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class CancelCrypto
{
    public static function handle(
        $dcm,
        $from_id,
        $keyboard,
        $message_id,
        &$pdo,
        &$stmt
    ) {
        $orderId = $dcm[1];
        $cancelled = false;
        if (\Faoxima\Core\Database\Db::runtimeReady()) {
            $pdo = \Faoxima\Core\Database\Db::getDatabaseConnection();
            if ($pdo instanceof \PDO) {
                try {
                    $report = \Faoxima\Payments\Fulfillment\Store::tx($pdo, static function () use ($pdo, $orderId, $from_id): ?array {
                        $report = \Faoxima\Payments\Fulfillment\Store::lockPayment($pdo, $orderId);
                        if (!$report || (string) $report['id_user'] !== (string) $from_id || $report['Payment_Method'] !== 'arze digital offline'
                            || !in_array($report['payment_Status'], ['Unpaid', 'AwaitingHash'], true) || (int) $report['direct_payment_done'] !== 0) {
                            return null;
                        }
                        $update = $pdo->prepare("UPDATE Payment_report SET payment_Status='expire' WHERE id=?");
                        $update->execute([$report['id']]);
                        return $update->rowCount() === 1 ? $report : null;
                    });
                    $cancelled = $report !== null;
                    if ($report !== null) {
                        $created = \Faoxima\Payments\Fulfillment\PaymentPolicy::paymentCreatedAt((string) $report['time']);
                        \Faoxima\Orders\Discounts\SellDiscounts::releaseUnpaidDiscount($pdo, (string) $from_id, null, $created);
                        \Faoxima\Payments\Fulfillment\Store::clearCache();
                        \Faoxima\Core\Cache\RedisCache::rx_redis_del(\Faoxima\Core\Cache\RedisCache::rx_payment_status_cache_key($orderId, $from_id));
                    }
                } catch (\Throwable $e) {
                    error_log('[crypto] bot invoice cancellation: ' . $e->getMessage());
                }
            }
        }
        if (!$cancelled) {
            sendmessage((string) $from_id, 'لغو انجام نشد. لطفاً آخرین وضعیت پرداخت را بررسی کنید.', $keyboard, 'HTML');
            return true;
        }
        if (!empty($message_id) && function_exists('deletemessage')) {
            @deletemessage((string) $from_id, (int) $message_id);
        }
        sendmessage((string) $from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_invoice_canceled'), $keyboard, 'HTML');

        return true;
    }
}
