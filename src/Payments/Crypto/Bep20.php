<?php

declare(strict_types=1);

namespace Faoxima\Payments\Crypto;

use DateTimeImmutable;
use DateTimeZone;
use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Orders\Checkout\Settlement;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Settlement\PendingInvoices;
use PDO;
use PDOException;
use RuntimeException;

final class Bep20
{
    public const CURRENCY = 'USDT_BEP20';
    public const METHOD = 'bep20 auto';
    public const TTL = 1800;
    public const LOCK = 'faoxima_bep20_chain56';
    private const FRESH_SECONDS = 180;
    private const MAX_CHAIN_LAG = 300;

    public static function install(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS fx_bep20_stream (
            wallet CHAR(42) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            block_number BIGINT UNSIGNED NOT NULL, block_hash CHAR(66) CHARACTER SET ascii NOT NULL,
            block_time BIGINT UNSIGNED NOT NULL, checked_at BIGINT UNSIGNED NOT NULL,
            last_error VARCHAR(48) CHARACTER SET ascii NOT NULL DEFAULT ''
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS fx_bep20_invoice (
            order_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            customer_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            wallet CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            amount_units VARCHAR(78) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            amount_display DECIMAL(20,6) NOT NULL,
            created_at BIGINT UNSIGNED NOT NULL, expires_at BIGINT UNSIGNED NOT NULL,
            closed_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            UNIQUE KEY bep20_reservation (wallet, amount_units),
            KEY bep20_display (wallet, amount_display),
            KEY bep20_customer (customer_id, created_at),
            KEY bep20_expiry (wallet, closed_at, expires_at)
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS fx_bep20_transfer (
            tx_hash CHAR(66) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, log_index INT UNSIGNED NOT NULL,
            wallet CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, sender CHAR(42) CHARACTER SET ascii NOT NULL,
            amount_units VARCHAR(78) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            block_number BIGINT UNSIGNED NOT NULL, block_time BIGINT UNSIGNED NOT NULL,
            order_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
            state VARCHAR(24) CHARACTER SET ascii NOT NULL, delivery_next BIGINT UNSIGNED NULL,
            delivery_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            reviewed_at BIGINT UNSIGNED NULL, reviewed_by VARCHAR(64) CHARACTER SET ascii NULL,
            review_note VARCHAR(500) CHARACTER SET utf8mb4 NULL,
            recorded_at BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (tx_hash, log_index), KEY bep20_delivery (delivery_next),
            KEY bep20_review (state, recorded_at), KEY bep20_recorded (recorded_at)
        ) ENGINE=InnoDB");
    }

    public static function enabled(PDO $pdo): bool
    {
        return $pdo->query("SELECT ValuePay FROM PaySetting WHERE NamePay='bep20_auto' LIMIT 1")->fetchColumn() === '1';
    }

    public static function stream(PDO $pdo, string $address): ?array
    {
        try {
            $stmt = $pdo->prepare('SELECT * FROM fx_bep20_stream WHERE wallet=?');
            $stmt->execute([strtolower($address)]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return null;
            }
            throw $error;
        }
    }

    public static function ready(?array $stream, ?int $now = null): bool
    {
        $now ??= time();
        return $stream !== null && $stream['last_error'] === ''
            && (int) $stream['checked_at'] >= $now - self::FRESH_SECONDS
            && (int) $stream['block_time'] >= $now - self::MAX_CHAIN_LAG;
    }

    public static function amountDisplay(string $units): string
    {
        $digits = str_pad($units, 19, '0', STR_PAD_LEFT);
        $fraction = rtrim(substr($digits, -18), '0');
        return substr($digits, 0, -18) . ($fraction === '' ? '' : '.' . $fraction);
    }

    public static function units(int $millionths): string
    {
        return (string) $millionths . str_repeat('0', 12);
    }

    public static function invoice(PDO $pdo, string $order): ?array
    {
        $query = $pdo->prepare('SELECT * FROM fx_bep20_invoice WHERE order_id = ?');
        $query->execute([$order]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function openOrder(PDO $pdo, string $user): ?string
    {
        $find = $pdo->prepare("SELECT i.order_id FROM fx_bep20_invoice i JOIN Payment_report p ON p.id_order=i.order_id
            WHERE i.customer_id=? AND i.closed_at=0 AND p.payment_Status='Unpaid' ORDER BY i.created_at DESC LIMIT 1");
        $find->execute([$user]);
        $order = $find->fetchColumn();
        return is_string($order) ? $order : null;
    }

    public static function create(PDO $pdo, string $user, int $toman, float $rate, string $meta, ?string $source, ?string $checkout): array
    {
        if (!PendingInvoices::acquireCreationLock($pdo, self::LOCK)) {
            return ['ok' => false, 'error' => 'invoice-busy'];
        }
        try {
            $query = $pdo->query("SELECT wallet_address FROM crypto_wallets WHERE currency='USDT_BEP20' AND enabled=1 LIMIT 1");
            $wallet = strtolower(trim((string) $query->fetchColumn()));
            if (!self::enabled($pdo) || !ManualCrypto::crypto_validate_address($wallet, 'BEP20') || !self::ready(self::stream($pdo, $wallet))) {
                return ['ok' => false, 'error' => 'bep20-unavailable'];
            }
            if (($order = self::openOrder($pdo, $user)) !== null) {
                return ['ok' => false, 'error' => 'invoice-pending', 'order_id' => $order, 'chain_watch' => true];
            }
            $recent = $pdo->prepare('SELECT COUNT(*) FROM fx_bep20_invoice WHERE customer_id=? AND created_at>=?');
            $recent->execute([$user, time() - 3600]);
            if ((int) $recent->fetchColumn() >= 5) {
                return ['ok' => false, 'error' => 'bep20-rate-limit'];
            }

            $centQuote = ceil($toman / $rate * 100);
            if (!is_finite($centQuote) || $centQuote < 1 || $centQuote > 1000000000) {
                return ['ok' => false, 'error' => 'rate-unavailable'];
            }
            $base = (int) $centQuote * 10000;
            $rangeStart = self::amountDisplay(self::units($base));
            $rangeEnd = self::amountDisplay(self::units($base + 9999));
            $used = $pdo->prepare('SELECT amount_display FROM fx_bep20_invoice WHERE wallet=? AND amount_display BETWEEN ? AND ?
                UNION SELECT crypto_amount FROM Payment_report WHERE crypto_currency IN (\'USDT_BEP20\',\'USDT_BSC\')
                    AND LOWER(TRIM(crypto_wallet_to))=? AND crypto_amount BETWEEN ? AND ?');
            $used->execute([$wallet, $rangeStart, $rangeEnd, $wallet, $rangeStart, $rangeEnd]);
            $unavailable = [];
            foreach ($used->fetchAll(PDO::FETCH_COLUMN) as $amount) {
                [$whole, $fraction] = array_pad(explode('.', (string) $amount, 2), 2, '');
                $unavailable[(int) $whole * 1000000 + (int) str_pad(substr($fraction, 0, 6), 6, '0')] = true;
            }
            $start = random_int(0, 9998);
            for ($offset = 0; $offset < 9999; ++$offset) {
                $candidate = $base + 1 + (($start + $offset) % 9999);
                if ($candidate % 10 !== 0 && !isset($unavailable[$candidate])) {
                    return self::persistInvoice($pdo, $user, $toman, $wallet, $candidate, $rate, $meta, $source, $checkout);
                }
            }
            return ['ok' => false, 'error' => 'bep20-amounts-exhausted'];
        } finally {
            PendingInvoices::releaseCreationLock($pdo, self::LOCK);
        }
    }

    private static function persistInvoice(PDO $pdo, string $user, int $toman, string $wallet, int $millionths, float $rate, string $meta, ?string $source, ?string $checkout): array
    {
        $units = self::units($millionths);
        $amount = self::amountDisplay($units);
        $order = bin2hex(random_bytes(6));
        $now = time();
        $date = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y/m/d H:i:s');
        Store::tx($pdo, static function () use ($pdo, $user, $toman, $wallet, $rate, $meta, $source, $checkout, $units, $amount, $order, $now, $date): void {
            $pdo->prepare("INSERT INTO Payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,id_invoice,
                crypto_currency,crypto_network,crypto_amount,crypto_wallet_to,crypto_iranian_mode,crypto_rate_irt,source)
                VALUES (?,?,?,?,'Unpaid',?,?,?,'BEP20',?,?,0,?,?)")
                ->execute([$user, $order, $date, $toman, self::METHOD, $meta, self::CURRENCY, $amount, $wallet, (string) $rate, $source]);
            $pdo->prepare('INSERT INTO fx_bep20_invoice (order_id,customer_id,wallet,amount_units,amount_display,created_at,expires_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$order, $user, $wallet, $units, $amount, $now, $now + self::TTL]);
            if ($checkout !== null && !Checkout::attachPayment($pdo, $checkout, $order, 'crypto_usdt_bep20')) {
                throw new RuntimeException('bep20_checkout_attach');
            }
        });
        return [
            'ok' => true, 'order_id' => $order, 'amount_exact' => $amount, 'chain_watch' => true,
            'wallet' => $wallet, 'wallet_memo' => '', 'currency' => self::CURRENCY, 'network' => 'BEP20',
            'rate' => $rate, 'final_amount_irt' => $toman, 'expires_at' => $now + self::TTL,
        ];
    }

    public static function reserved(PDO $pdo, string $wallet, string $amount): bool
    {
        try {
            $query = $pdo->prepare('SELECT 1 FROM fx_bep20_invoice WHERE wallet=? AND amount_display=? LIMIT 1');
            $query->execute([strtolower(trim($wallet)), $amount]);
            return $query->fetchColumn() !== false;
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return false;
            }
            throw $error;
        }
    }

    public static function recentTransfers(PDO $pdo, bool $reviewOnly, int $page): array
    {
        $offset = (max(1, min(10000, $page)) - 1) * 25;
        $where = $reviewOnly ? "WHERE state NOT IN ('accepted','delivered') AND reviewed_at IS NULL" : '';
        try {
            return $pdo->query("SELECT * FROM fx_bep20_transfer $where ORDER BY recorded_at DESC, tx_hash, log_index
                LIMIT 26 OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return [];
            }
            throw $error;
        }
    }

    public static function cancel(PDO $pdo, string $order, string $user): bool
    {
        $cancelled = Store::tx($pdo, static function () use ($pdo, $order, $user): bool {
            $update = $pdo->prepare("UPDATE Payment_report SET payment_Status='cancelled'
                WHERE id_order=? AND id_user=? AND Payment_Method=? AND payment_Status='Unpaid'");
            $update->execute([$order, $user, self::METHOD]);
            if ($update->rowCount() !== 1) {
                return false;
            }
            $pdo->prepare('UPDATE fx_bep20_invoice SET closed_at=? WHERE order_id=?')->execute([time(), $order]);
            if (Settlement::releaseForOrder($pdo, $order, 'cancelled', 'bep20_cancelled') === 'error') {
                throw new RuntimeException('checkout_release');
            }
            return true;
        });
        if ($cancelled) {
            Store::clearCache();
            \Faoxima\Core\Cache\RedisCache::rx_redis_del(\Faoxima\Core\Cache\RedisCache::rx_payment_status_cache_key($order, $user));
        }
        return $cancelled;
    }
}
