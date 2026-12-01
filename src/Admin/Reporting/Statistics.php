<?php

namespace Faoxima\Admin\Reporting;

use PDO;
use RuntimeException;

final class Statistics
{
    public static function rx_stats_historical_sale_predicate($alias = '')
    {
        $col = $alias !== '' ? rtrim($alias, '.') . '.' : '';
        return "{$col}Status NOT IN ('unpaid', 'wallet_pending', 'processing', 'manual_review',
            'Unsuccessful', 'removebyadmin') AND {$col}name_product != 'سرویس تست'";
    }

    public static function rx_stats_sales_history_schema()
    {
        return "CREATE TABLE IF NOT EXISTS invoice_sales_history (
            id_invoice VARCHAR(200) PRIMARY KEY,
            id_user VARCHAR(200) NULL,
            time_sell VARCHAR(200) NULL,
            settled_at BIGINT UNSIGNED NULL,
            name_product VARCHAR(200) NULL,
            price_product VARCHAR(200) NULL,
            discount_amount VARCHAR(200) NULL,
            discount_code VARCHAR(200) NULL,
            cleaned_up TINYINT NOT NULL DEFAULT 0,
            INDEX idx_ish_user (id_user),
            INDEX idx_ish_time (time_sell)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    public static function rx_stats_ensure_sales_history(\PDO $pdo)
    {
        static $ready;
        if ($ready === null) {
            $ready = new \SplObjectStorage();
        }
        if (!$ready->contains($pdo)) {
            $exists = $pdo->query("SHOW TABLES LIKE 'invoice_sales_history'");
            if (!$exists || $exists->fetchColumn() === false) {
                if ($pdo->inTransaction() || $pdo->exec(self::rx_stats_sales_history_schema()) === false) {
                    throw new RuntimeException('Cannot initialize invoice sales history');
                }
            }
            if (!self::hasSettlementTime($pdo)) {
                if ($pdo->inTransaction()) {
                    throw new RuntimeException('Cannot migrate invoice sales history inside a transaction');
                }
                try {
                    $pdo->exec('ALTER TABLE invoice_sales_history ADD COLUMN settled_at BIGINT UNSIGNED NULL AFTER time_sell');
                } catch (\PDOException $error) {
                    // Two workers can start the upgrade at the same time.
                    if (!self::hasSettlementTime($pdo)) {
                        throw $error;
                    }
                }
            }
            $ready->attach($pdo);
        }
    }

    private static function hasSettlementTime(PDO $pdo): bool
    {
        return $pdo->query("SHOW COLUMNS FROM invoice_sales_history LIKE 'settled_at'")->fetchColumn() !== false;
    }

    public static function snapshotStatement(string $invoiceId, ?int $settledAt = null): array
    {
        return ["INSERT INTO invoice_sales_history
            (id_invoice, id_user, time_sell, settled_at, name_product, price_product, discount_amount, discount_code)
            SELECT id_invoice, id_user, time_sell, ?, name_product, price_product, discount_amount, discount_code
            FROM invoice WHERE id_invoice = ? AND " . self::rx_stats_historical_sale_predicate() . "
            ON DUPLICATE KEY UPDATE settled_at = COALESCE(invoice_sales_history.settled_at, VALUES(settled_at))", [$settledAt, $invoiceId]];
    }

    public static function snapshotPurchase(PDO $pdo, string $invoiceId, ?int $settledAt = null): void
    {
        self::rx_stats_ensure_sales_history($pdo);
        [$sql, $params] = self::snapshotStatement($invoiceId, $settledAt);
        $pdo->prepare($sql)->execute($params);
    }

    public static function rx_stats_sales_source(\PDO $pdo)
    {
        self::rx_stats_ensure_sales_history($pdo);
        $manual = ManualSales::available($pdo);
        $legacy = static fn (string $alias): string => !$manual ? '' : " AND NOT EXISTS (
            SELECT 1 FROM admin_manual_sale m WHERE m.id = CONVERT($alias.id_invoice USING ascii) COLLATE ascii_bin)";
        $manualSales = $manual ? " UNION ALL SELECT m.id, m.customer_id,
            CONVERT(m.created_at USING utf8mb4) COLLATE utf8mb4_unicode_ci, " . $pdo->quote(ManualSales::PRODUCT) . ",
            m.amount, NULL, NULL, 'active' FROM admin_manual_sale m WHERE m.state = 'delivered'" : '';
        return "(SELECT CONVERT(i.id_invoice USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id_invoice,
                       CONVERT(i.id_user USING utf8mb4) COLLATE utf8mb4_unicode_ci AS id_user,
                       CONVERT(i.time_sell USING utf8mb4) COLLATE utf8mb4_unicode_ci AS time_sell,
                       CONVERT(i.name_product USING utf8mb4) COLLATE utf8mb4_unicode_ci AS name_product,
                       CONVERT(i.price_product USING utf8mb4) COLLATE utf8mb4_unicode_ci AS price_product,
                       CONVERT(i.discount_amount USING utf8mb4) COLLATE utf8mb4_unicode_ci AS discount_amount,
                       CONVERT(i.discount_code USING utf8mb4) COLLATE utf8mb4_unicode_ci AS discount_code,
                       i.Status
                FROM invoice i WHERE " . self::rx_stats_historical_sale_predicate('i') . $legacy('i') . "
                AND NOT EXISTS (SELECT 1 FROM invoice_sales_history h
                    WHERE h.id_invoice = CONVERT(i.id_invoice USING utf8mb4) COLLATE utf8mb4_unicode_ci)
                UNION ALL
                SELECT h.id_invoice, h.id_user, CONVERT(COALESCE(h.settled_at, h.time_sell) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS time_sell, h.name_product, h.price_product,
                       h.discount_amount, h.discount_code, 'active' AS Status
                FROM invoice_sales_history h WHERE 1=1" . $legacy('h') . $manualSales . ")";
    }

    public static function rx_stats_preserve_invoice_batch(\PDO $pdo, $where, array $params, $mutation, array $mutationParams = [], $limit = 500)
    {
        self::rx_stats_ensure_sales_history($pdo);
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare("SELECT id_invoice, (" . self::rx_stats_historical_sale_predicate() . ") AS counted
                FROM invoice WHERE {$where} ORDER BY id_invoice LIMIT " . (int) $limit . " FOR UPDATE");
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if ($row['counted']) {
                    self::snapshotPurchase($pdo, (string) $row['id_invoice']);
                }
            }
            $affected = 0;
            if ($rows) {
                $ids = array_column($rows, 'id_invoice');
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                if ($mutation === 'DELETE FROM invoice') {
                    $mark = $pdo->prepare("UPDATE invoice_sales_history SET cleaned_up = 1 WHERE id_invoice IN ({$placeholders})");
                    $mark->execute($ids);
                }
                $stmt = $pdo->prepare($mutation . " WHERE id_invoice IN ({$placeholders})");
                $stmt->execute(array_merge($mutationParams, $ids));
                $affected = $stmt->rowCount();
            }
            if ($ownTx) {
                $pdo->commit();
            }
            return $affected;
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function rx_stats_operational_service_predicate($alias = '')
    {
        $col = $alias !== '' ? rtrim($alias, '.') . '.' : '';
        return "({$col}Status = 'active' OR {$col}Status = 'end_of_time' OR {$col}Status = 'end_of_volume' OR {$col}Status = 'sendedwarn' OR {$col}Status = 'send_on_hold') AND {$col}name_product != 'سرویس تست'";
    }

    public static function rx_stats_real_payment_predicate($alias = '')
    {
        $col = $alias !== '' ? rtrim($alias, '.') . '.' : '';
        return "{$col}payment_Status = 'paid' AND {$col}Payment_Method NOT IN ('add balance by admin', 'low balance by admin')";
    }

    public static function rx_stats_total_users(\PDO $pdo)
    {
        $stmt = $pdo->query("SELECT COUNT(*) FROM user");
        return (int) $stmt->fetchColumn();
    }

    public static function rx_stats_total_sales_count(\PDO $pdo)
    {
        $source = self::rx_stats_sales_source($pdo);
        $predicate = self::rx_stats_historical_sale_predicate();
        $stmt = $pdo->query("SELECT COUNT(*) FROM {$source} sales WHERE {$predicate}");
        return (int) $stmt->fetchColumn();
    }

    public static function rx_stats_sales_summary(\PDO $pdo): array
    {
        $source = self::rx_stats_sales_source($pdo);
        $predicate = self::rx_stats_historical_sale_predicate();
        $stmt = $pdo->query("SELECT COUNT(*) AS sales_count,
            COALESCE(SUM(price_product),0) AS sales_amount,
            COUNT(DISTINCT id_user) AS paying_users
            FROM {$source} sales WHERE {$predicate}");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            'count' => (int) $row['sales_count'],
            'amount' => (float) $row['sales_amount'],
            'paying_users' => (int) $row['paying_users'],
        ];
    }

    public static function subscriptionSalesBreakdown(PDO $pdo): array
    {
        $purchase = self::rx_stats_sales_summary($pdo);
        $totals = [
            'purchase' => ['count' => $purchase['count'], 'amount' => $purchase['amount']],
            'extend_user' => ['count' => 0, 'amount' => 0.0],
            'extra_user' => ['count' => 0, 'amount' => 0.0],
            'extra_time_user' => ['count' => 0, 'amount' => 0.0],
        ];
        $stmt = $pdo->query("SELECT type, COUNT(*) AS count, SUM(CAST(price AS DECIMAL(16,2))) AS amount FROM service_other
            WHERE (type = 'extend_user' AND status = 'paid')
                OR (type IN ('extra_user', 'extra_time_user') AND status IN ('done', 'paid'))
            GROUP BY type");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $totals[$row['type']] = ['count' => (int) $row['count'], 'amount' => (float) $row['amount']];
        }
        $refunds = $pdo->query("SELECT COUNT(*) AS count, COALESCE(SUM(refund_amount), 0) AS amount
            FROM cancel_service WHERE status = 'accept' AND refund_amount IS NOT NULL")->fetch(PDO::FETCH_ASSOC);
        $totals['approved_refund'] = ['count' => (int) $refunds['count'], 'amount' => (float) $refunds['amount']];
        return $totals;
    }

    public static function rx_stats_operational_summary(\PDO $pdo): array
    {
        $stmt = $pdo->query("SELECT COUNT(*) AS invoice_count,
            COALESCE(SUM(price_product),0) AS invoice_amount
            FROM invoice WHERE " . self::rx_stats_operational_service_predicate());
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['count' => (int) $row['invoice_count'], 'amount' => (float) $row['invoice_amount']];
    }

    public static function rx_stats_total_sales_amount(\PDO $pdo)
    {
        $source = self::rx_stats_sales_source($pdo);
        $predicate = self::rx_stats_historical_sale_predicate();
        $stmt = $pdo->query("SELECT COALESCE(SUM(price_product),0) FROM {$source} sales WHERE {$predicate}");
        return (float) $stmt->fetchColumn();
    }

    public static function rx_stats_paying_users_count(\PDO $pdo)
    {
        $source = self::rx_stats_sales_source($pdo);
        $predicate = self::rx_stats_historical_sale_predicate();
        $stmt = $pdo->query("SELECT COUNT(DISTINCT id_user) FROM {$source} sales WHERE {$predicate}");
        return (int) $stmt->fetchColumn();
    }

    public static function rx_stats_sales_between(\PDO $pdo, $from, $to)
    {
        $source = self::rx_stats_sales_source($pdo);
        $predicate = self::rx_stats_historical_sale_predicate();
        $stmt = $pdo->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(price_product),0) AS sum FROM {$source} sales WHERE time_sell >= :from AND time_sell < :to AND {$predicate}");
        $stmt->bindValue(':from', $from);
        $stmt->bindValue(':to', $to);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            'count' => (int) ($row['count'] ?? 0),
            'sum'   => (float) ($row['sum'] ?? 0),
        ];
    }

    public static function rx_stats_income_between(\PDO $pdo, $from, $to)
    {
        return self::rx_stats_sales_between($pdo, $from, $to)['sum'];
    }

    public static function rx_stats_orders_between(\PDO $pdo, $from, $to)
    {
        return self::rx_stats_sales_between($pdo, $from, $to)['count'];
    }

    public static function rx_stats_extend_paid_sum(\PDO $pdo)
    {
        $stmt = $pdo->query("SELECT SUM(price) FROM service_other WHERE type = 'extend_user' AND status = 'paid'");
        $result = $stmt->fetchColumn();
        return $result !== false && $result !== null ? (float) $result : 0.0;
    }

    public static function rx_stats_extend_paid_between(\PDO $pdo, $from, $to)
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS count, SUM(price) AS sum FROM service_other WHERE time BETWEEN :from AND :to AND type = 'extend_user' AND status = 'paid'");
        $stmt->bindValue(':from', $from);
        $stmt->bindValue(':to', $to);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            'count' => (int) ($row['count'] ?? 0),
            'sum'   => (float) ($row['sum'] ?? 0),
        ];
    }

    public static function rx_stats_real_payment_totals(\PDO $pdo)
    {
        $predicate = self::rx_stats_real_payment_predicate();
        $stmt = $pdo->query("SELECT SUM(price) AS sumpay, Payment_Method, COUNT(price) AS countpay FROM Payment_report WHERE {$predicate} GROUP BY Payment_Method");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (ManualSales::available($pdo)) {
            $manual = $pdo->query("SELECT SUM(amount) AS sumpay, 'فروش دستی' AS Payment_Method,
                SUM(CASE WHEN action='received' THEN 1 ELSE -1 END) AS countpay
                FROM admin_manual_sale_payment WHERE amount<>0 HAVING SUM(amount)>0")->fetch(PDO::FETCH_ASSOC);
            if ($manual) {
                $rows[] = $manual;
            }
        }
        return $rows;
    }
}
