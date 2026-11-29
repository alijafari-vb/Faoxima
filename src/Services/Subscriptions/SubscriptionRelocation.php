<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Core\Database\SelectCache;
use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Wallet\Balance\Balances;
use Faoxima\Wallet\Ledger\Ledger;
use PDO;
use RuntimeException;
use Throwable;

final class SubscriptionRelocation
{
    public static function move(PDO $pdo, $provider, array $invoice, array $owner, array $source, array $destination, array $payload, float $price): array
    {
        $invoiceId = (string) $invoice['id_invoice'];
        $userId = (string) $owner['id'];
        $username = (string) $invoice['username'];
        $from = (string) $source['name_panel'];
        $to = (string) $destination['name_panel'];

        if ($from === $to || rtrim((string) ($source['url_panel'] ?? ''), '/') === rtrim((string) ($destination['url_panel'] ?? ''), '/')) {
            return ['error' => 'انتقال خودکار بین دو موقعیت روی یک پنل در دسترس نیست. با پشتیبانی در ارتباط باشید.'];
        }
        if (!SubscriptionInvoice::holdChange($pdo, $invoiceId)) {
            return ['error' => 'عملیات دیگری روی این اشتراک در حال انجام است.'];
        }
        $target = ProviderState::panelSnapshot($provider, $to, $username, (string) ($destination['type'] ?? ''));
        if (empty($target['ok']) || !empty($target['exists'])) {
            return ['error' => 'آزاد بودن نام اشتراک در موقعیت مقصد تأیید نشد.'];
        }

        try {
            $reference = Store::tx($pdo, static function (PDO $pdo) use ($invoiceId, $userId, $username, $from, $to, $price, $owner): int {
                $locked = SubscriptionRefunds::invoice($pdo, $invoiceId, $userId, true);
                if (!$locked || $locked['username'] !== $username || $locked['Service_location'] !== $from
                    || !SubscriptionRefunds::eligible($locked) || SubscriptionInvoice::sharesPanelAccount($pdo, $locked)) {
                    throw new RuntimeException('subscription_changed');
                }
                $pending = $pdo->prepare("SELECT id FROM service_other WHERE id_user = ? AND BINARY username = ?
                    AND type = 'change_location' AND status IN ('pending', 'review') LIMIT 1");
                $pending->execute([$userId, $username]);
                if ($pending->fetchColumn() !== false) {
                    throw new RuntimeException('move_pending');
                }
                if ($price > 0) {
                    $wallet = Checkout::available($pdo, $userId);
                    if ($wallet['available'] < $price
                        && !Balances::allowsResellerCredit($owner, (float) $wallet['balance'], $price)) {
                        throw new RuntimeException('insufficient_balance');
                    }
                    $charge = Balances::charge($pdo, $userId, $price, useResellerPurchaseCredit: true);
                    if (empty($charge['ok'])) {
                        throw new RuntimeException($charge['reason'] === 'db-error' ? 'charge_failed' : 'insufficient_balance');
                    }
                }
                $history = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, output, status)
                    VALUES (?, ?, ?, 'change_location', ?, ?, '', 'pending')");
                $history->execute([$userId, $username, json_encode(['invoice_id' => $invoiceId, 'old_panel' => $from, 'new_panel' => $to], JSON_THROW_ON_ERROR),
                    date('Y/m/d H:i:s'), $price]);
                $reference = (int) $pdo->lastInsertId();
                if ($price > 0 && !Ledger::record($pdo, $userId, 'debit', $price, 'service_action', 'تغییر موقعیت اشتراک', null, 'service_other', (string) $reference)) {
                    throw new RuntimeException('ledger_failed');
                }
                return $reference;
            });
        } catch (Throwable $e) {
            return ['error' => match ($e->getMessage()) {
                'insufficient_balance' => 'موجودی یا اعتبار کیف پول برای تغییر موقعیت کافی نیست.',
                'subscription_changed' => 'اطلاعات اشتراک تغییر کرده است. دوباره از فهرست باز کنید.',
                'move_pending' => 'تغییر موقعیت قبلی این اشتراک هنوز در حال بررسی است.',
                default => 'تغییر موقعیت آماده نشد. وضعیت حساب را بررسی کنید و با پشتیبانی در ارتباط باشید.',
            }];
        }

        try {
            $result = $provider->createUser($to, 'usertest', $username, $payload);
        } catch (Throwable $e) {
            $result = [];
        }
        if (empty($result['username'])) {
            $observed = ProviderState::panelSnapshot($provider, $to, $username, (string) ($destination['type'] ?? ''));
            if (!empty($observed['ok']) && empty($observed['exists'])) {
                try {
                    self::refund($pdo, $reference, $userId, $price);
                    return ['error' => 'ساخت اشتراک در مقصد انجام نشد. اشتراک قبلی در دسترس است.'];
                } catch (Throwable $e) {
                    error_log('Subscription relocation refund ' . $reference . ': ' . $e->getMessage());
                }
            }
            return self::review($pdo, $reference, 'destination_unconfirmed');
        }
        if ($result['username'] !== $username) {
            return self::review($pdo, $reference, 'destination_name_changed');
        }

        try {
            $removed = $provider->RemoveUser($from, $username);
        } catch (Throwable $e) {
            $removed = [];
        }
        if (($removed['status'] ?? '') !== 'successful') {
            $observed = ProviderState::panelSnapshot($provider, $from, $username, (string) ($source['type'] ?? ''));
            if (empty($observed['ok']) || !empty($observed['exists'])) {
                return self::review($pdo, $reference, 'source_removal_unconfirmed');
            }
        }

        try {
            Store::tx($pdo, static function (PDO $pdo) use ($invoiceId, $userId, $from, $to, $result, $destination, $reference): void {
                $write = $pdo->prepare('UPDATE invoice SET Service_location = ?, inboundid = COALESCE(?, inboundid), user_info = ?
                    WHERE id_invoice = ? AND id_user = ? AND Service_location = ?');
                $write->execute([$to, $destination['inboundid'] ?? null, json_encode($result, JSON_THROW_ON_ERROR), $invoiceId, $userId, $from]);
                if ($write->rowCount() !== 1) {
                    throw new RuntimeException('local_subscription_changed');
                }
                $pdo->prepare("UPDATE user SET limitchangeloc = COALESCE(limitchangeloc, 0) + 1 WHERE id = ?")->execute([$userId]);
                $pdo->prepare("UPDATE service_other SET status = 'done' WHERE id = ?")->execute([$reference]);
            });
        } catch (Throwable $e) {
            return self::review($pdo, $reference, 'local_update_unconfirmed');
        }

        SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $invoiceId);
        SelectCache::clearSelectCacheRow('user', 'id', $userId);
        return ['result' => $result];
    }

    private static function refund(PDO $pdo, int $reference, string $owner, float $price): void
    {
        Store::tx($pdo, static function (PDO $pdo) use ($reference, $owner, $price): void {
            $status = $pdo->prepare("UPDATE service_other SET status = 'failed' WHERE id = ? AND status = 'pending'");
            $status->execute([$reference]);
            if ($status->rowCount() !== 1) {
                throw new RuntimeException('relocation_state_changed');
            }
            if ($price > 0 && (!Balances::credit($pdo, $owner, $price)
                || !Ledger::record($pdo, $owner, 'credit', $price, 'refund', 'بازگشت وجه تغییر موقعیت', null, 'service_other', (string) $reference))) {
                throw new RuntimeException('relocation_refund_failed');
            }
        });
    }

    private static function review(PDO $pdo, int $reference, string $reason): array
    {
        try {
            $pdo->prepare("UPDATE service_other SET status = 'review', output = ? WHERE id = ? AND status = 'pending'")
                ->execute([$reason, $reference]);
        } catch (Throwable $e) {
            error_log('Subscription relocation ' . $reference . ': ' . $e->getMessage());
        }
        error_log('Subscription relocation ' . $reference . ': ' . $reason);
        return ['error' => 'نتیجهٔ تغییر موقعیت نیاز به بررسی دارد. شمارهٔ پیگیری ' . $reference . ' را به پشتیبانی بدهید.'];
    }
}
