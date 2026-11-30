<?php

declare(strict_types=1);

namespace Faoxima\Payments\Crypto;

use Faoxima\Core\Cache\RedisCache;
use Faoxima\Orders\Checkout\Settlement;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Settlement\Confirmation;
use Faoxima\Payments\Settlement\PendingInvoices;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class Bep20Watcher
{
    private const SCAN_LOCK = 'faoxima_bep20_scan';
    private const MAX_BLOCKS = 1000;

    public function __construct(private PDO $pdo, private array $providers)
    {
    }

    public function run(): void
    {
        if (!PendingInvoices::acquireCreationLock($this->pdo, self::SCAN_LOCK)) {
            return;
        }
        try {
            $wallets = $this->wallets();
            $this->deliver();
            if ($wallets === [] || !Schema::ensureSchema($this->pdo)) {
                return;
            }
            if (count($this->providers) !== 2) {
                $this->pdo->exec("UPDATE fx_bep20_stream SET last_error='rpc_not_configured'");
                return;
            }
            [$first, $second] = $this->providers;
            foreach ($this->providers as $rpc) {
                $rpc->checkNetwork();
            }
            $final = min($first->block('finalized')['number'], $second->block('finalized')['number']);
            foreach ($wallets as $wallet) {
                try {
                    $this->scan($wallet, $final);
                    $this->expire($wallet);
                } catch (Throwable $error) {
                    $this->recordFailure($wallet, $error);
                    return;
                }
            }
            $this->deliver();
        } catch (Throwable $error) {
            foreach ($wallets ?? [] as $wallet) {
                $this->recordFailure($wallet, $error);
            }
        } finally {
            PendingInvoices::releaseCreationLock($this->pdo, self::SCAN_LOCK);
        }
    }

    private function wallets(): array
    {
        try {
            $rows = $this->pdo->query("SELECT wallet FROM fx_bep20_stream s
                WHERE EXISTS (SELECT 1 FROM fx_bep20_invoice i WHERE i.wallet=s.wallet AND i.closed_at=0)
                UNION SELECT LOWER(TRIM(w.wallet_address)) FROM crypto_wallets w WHERE w.currency='USDT_BEP20' AND w.enabled=1")
                ->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return [];
            }
            throw $error;
        }
        return array_values(array_filter($rows, static fn (string $wallet): bool => ManualCrypto::crypto_validate_address($wallet, 'BEP20')));
    }

    private function scan(string $wallet, int $final): void
    {
        [$first, $second] = $this->providers;
        $cursor = Bep20::stream($this->pdo, $wallet);
        if ($cursor === null || (int) $cursor['block_number'] === 0) {
            $block = $this->agreedBlock($final);
            $from = max(0, $final - self::MAX_BLOCKS + 1);
            if ($first->logs($wallet, $from, $final) !== $second->logs($wallet, $from, $final)) {
                throw new RuntimeException('log_disagreement');
            }
            $this->pdo->prepare("INSERT INTO fx_bep20_stream (wallet,block_number,block_hash,block_time,checked_at)
                VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE block_number=VALUES(block_number), block_hash=VALUES(block_hash),
                block_time=VALUES(block_time), checked_at=VALUES(checked_at), last_error=''")
                ->execute([$wallet, $block['number'], $block['hash'], $block['time'], time()]);
            return;
        }

        $last = (int) $cursor['block_number'];
        if ($final < $last || $this->agreedBlock($last)['hash'] !== $cursor['block_hash']) {
            throw new RuntimeException('finality_disagreement');
        }
        if ($final === $last) {
            $this->advance($wallet, ['number' => $last, 'hash' => $cursor['block_hash'], 'time' => (int) $cursor['block_time']]);
            return;
        }

        $to = min($final, $last + self::MAX_BLOCKS);
        $events = $first->logs($wallet, $last + 1, $to);
        if ($events !== $second->logs($wallet, $last + 1, $to)) {
            throw new RuntimeException('log_disagreement');
        }
        $blocks = array_values(array_unique(array_column($events, 'block')));
        sort($blocks);
        if (count($blocks) > 10) {
            $to = $blocks[10] - 1;
            $events = array_filter($events, static fn (array $event): bool => $event['block'] <= $to);
        }
        $end = $this->agreedBlock($to);
        $headers = [$to => $end];
        foreach ($events as &$event) {
            $block = $headers[$event['block']] ??= $first->block($event['block']);
            if ($block['hash'] !== $event['block_hash'] || $block['time'] < (int) $cursor['block_time'] || $block['time'] > $end['time']) {
                throw new RuntimeException('event_block_mismatch');
            }
            $event['time'] = $block['time'];
        }
        unset($event);
        // Both finalized log sets agree. A reverted EVM execution leaves no Transfer log in either set.
        $this->storeBatch($wallet, $end, $events);
    }

    private function agreedBlock(int $number): array
    {
        $block = $this->providers[0]->block($number);
        if ($block !== $this->providers[1]->block($number)) {
            throw new RuntimeException('block_disagreement');
        }
        return $block;
    }

    private function advance(string $wallet, array $block): void
    {
        $this->pdo->prepare("UPDATE fx_bep20_stream SET block_number=?,block_hash=?,block_time=?,checked_at=?,last_error='' WHERE wallet=?")
            ->execute([$block['number'], $block['hash'], $block['time'], time(), $wallet]);
    }

    private function storeBatch(string $wallet, array $end, array $events): void
    {
        if (!PendingInvoices::acquireCreationLock($this->pdo, Bep20::LOCK)) {
            throw new RuntimeException('intake_busy');
        }
        try {
            Store::tx($this->pdo, function () use ($wallet, $end, $events): void {
                $amountCounts = array_count_values(array_column($events, 'units'));
                foreach ($events as $event) {
                    $this->record($event, $amountCounts[$event['units']] > 1);
                }
                $this->advance($wallet, $end);
            });
        } finally {
            PendingInvoices::releaseCreationLock($this->pdo, Bep20::LOCK);
        }
    }

    private function record(array $event, bool $ambiguous): void
    {
        $seen = $this->pdo->prepare('SELECT 1 FROM fx_bep20_transfer WHERE tx_hash=? AND log_index=?');
        $seen->execute([$event['tx'], $event['index']]);
        if ($seen->fetchColumn() !== false) {
            return;
        }
        $find = $this->pdo->prepare('SELECT * FROM fx_bep20_invoice WHERE wallet=? AND amount_units=? LIMIT 1');
        $find->execute([$event['wallet'], $event['units']]);
        $invoice = $find->fetch(PDO::FETCH_ASSOC) ?: null;
        $order = $invoice['order_id'] ?? null;
        $state = 'unmatched_amount';
        if ($event['sender'] === $event['wallet'] || $event['sender'] === '0x' . str_repeat('0', 40)) {
            $state = 'internal_transfer';
        } elseif ($invoice !== null) {
            $state = $this->matchState($invoice, $event, $ambiguous);
        }
        $nextDelivery = $state === 'accepted' ? time() : null;
        $this->pdo->prepare('INSERT INTO fx_bep20_transfer (tx_hash,log_index,wallet,sender,amount_units,block_number,block_time,order_id,state,delivery_next,recorded_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$event['tx'], $event['index'], $event['wallet'], $event['sender'], $event['units'], $event['block'], $event['time'], $order, $state, $nextDelivery, time()]);
    }

    private function matchState(array $invoice, array $event, bool $ambiguous): string
    {
        if ($ambiguous) {
            return 'ambiguous';
        }
        if ($event['time'] <= (int) $invoice['created_at'] || $event['time'] > (int) $invoice['expires_at']) {
            return 'outside_window';
        }
        $order = $invoice['order_id'];
        $payment = Store::lockPayment($this->pdo, $order);
        if (!$payment || $payment['Payment_Method'] !== Bep20::METHOD || $payment['payment_Status'] !== 'Unpaid'
            || $payment['crypto_currency'] !== Bep20::CURRENCY || $payment['crypto_wallet_to'] !== $event['wallet']
            || (int) $invoice['closed_at'] !== 0 || !empty($payment['crypto_tx_hash'])
            || (int) ($payment['direct_payment_done'] ?? 0) !== 0) {
            return 'invoice_closed';
        }
        // The existing payment report has a transaction-level unique hash. A batched payout's
        // subsequent transfers stay visible for review instead of bypassing legacy deduplication.
        $duplicate = $this->pdo->prepare('SELECT 1 FROM Payment_report WHERE crypto_tx_hash IN (?,?) LIMIT 1');
        $duplicate->execute([$event['tx'], substr($event['tx'], 2)]);
        if ($duplicate->fetchColumn() !== false) {
            return 'used_hash';
        }
        $this->pdo->prepare('UPDATE Payment_report SET crypto_tx_hash=?,crypto_hash_at=? WHERE id_order=?')
            ->execute([$event['tx'], $event['time'], $order]);
        $result = Confirmation::recordPaid($this->pdo, $this->pdo, $order);
        if (empty($result['ok'])) {
            throw new RuntimeException('payment_claim');
        }
        $this->pdo->prepare('UPDATE fx_bep20_invoice SET closed_at=? WHERE order_id=?')->execute([time(), $order]);
        return 'accepted';
    }

    private function expire(string $wallet): void
    {
        $cursor = Bep20::stream($this->pdo, $wallet);
        if ($cursor === null) {
            return;
        }
        $find = $this->pdo->prepare("SELECT i.order_id FROM fx_bep20_invoice i WHERE i.wallet=? AND i.closed_at=0 AND i.expires_at < ?
            ORDER BY i.expires_at LIMIT 30");
        $find->execute([$wallet, (int) $cursor['block_time']]);
        foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $order) {
            $payment = Store::tx($this->pdo, function () use ($order): ?array {
                $report = Store::lockPayment($this->pdo, $order);
                if (($report['payment_Status'] ?? '') === 'Unpaid' && ($report['Payment_Method'] ?? '') === Bep20::METHOD) {
                    $this->pdo->prepare("UPDATE Payment_report SET payment_Status='expire' WHERE id_order=?")->execute([$order]);
                    if (Settlement::releaseForOrder($this->pdo, $order, 'expired', 'bep20_expired') === 'error') {
                        throw new RuntimeException('checkout_release');
                    }
                }
                $this->pdo->prepare('UPDATE fx_bep20_invoice SET closed_at=? WHERE order_id=?')->execute([time(), $order]);
                return $report;
            });
            if ($payment && $payment['payment_Status'] === 'Unpaid') {
                $this->invalidate($payment);
            }
        }
    }

    private function deliver(): void
    {
        try {
            $find = $this->pdo->prepare('SELECT tx_hash,log_index,order_id,delivery_attempts FROM fx_bep20_transfer
                WHERE delivery_next <= ? ORDER BY delivery_next LIMIT 3');
            $find->execute([time()]);
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return;
            }
            throw $error;
        }
        foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $transfer) {
            $order = $transfer['order_id'];
            $report = Store::tx($this->pdo, fn (): ?array => Store::lockPayment($this->pdo, $order));
            $next = time() + 180;
            $state = 'accepted';
            $attempts = (int) $transfer['delivery_attempts'] + 1;
            if (!$report || $report['Payment_Method'] !== Bep20::METHOD || $report['crypto_tx_hash'] !== $transfer['tx_hash']
                || !in_array($report['payment_Status'], ['paid', 'processing', 'reconciling', 'waiting'], true)) {
                $next = null;
                $state = 'delivery_review';
            } else {
                $this->invalidate($report);
                [$status, $delivered] = Confirmation::attemptDelivery($order, $report, (int) ($report['direct_payment_done'] ?? 0) === 1);
                if ($delivered) {
                    $next = null;
                    $state = 'delivered';
                } elseif ($attempts >= 8 || in_array($status, ['refunded', 'manual_review', 'failed'], true)) {
                    $next = null;
                    $state = 'delivery_review';
                }
            }
            $this->pdo->prepare('UPDATE fx_bep20_transfer SET state=?,delivery_next=?,delivery_attempts=? WHERE tx_hash=? AND log_index=?')
                ->execute([$state, $next, $attempts, $transfer['tx_hash'], $transfer['log_index']]);
        }
    }

    private function invalidate(array $payment): void
    {
        Store::clearCache();
        RedisCache::rx_redis_del(RedisCache::rx_payment_status_cache_key($payment['id_order'], $payment['id_user']));
    }

    private function recordFailure(string $wallet, Throwable $error): void
    {
        $reason = $error instanceof PDOException ? 'database_error' : $error->getMessage();
        if (!preg_match('/\A[a-z_]{1,48}\z/', $reason)) {
            $reason = 'watcher_error';
        }
        $this->pdo->prepare('INSERT INTO fx_bep20_stream (wallet,block_number,block_hash,block_time,checked_at,last_error)
            VALUES (?,0,?,0,0,?) ON DUPLICATE KEY UPDATE last_error=VALUES(last_error)')
            ->execute([$wallet, '0x' . str_repeat('0', 64), $reason]);
        error_log('[bep20 watcher] ' . $reason);
    }
}
