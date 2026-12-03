<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Delivery\ServiceDelivery;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;

final class ManualSales
{
    public const INVOICE_TYPE = 'admin_manual_sale'; // Legacy sales only.
    public const MAX_PRICE = 999999999999;
    public const SORTS = ['recent' => 'آخرین سفارش', 'debt' => 'بیشترین بدهی', 'name' => 'نام اشتراک', 'id' => 'شناسه'];
    public const FILTERS = ['all' => 'همهٔ سفارش‌ها', 'unpaid' => 'پرداخت‌نشده', 'paid' => 'پرداخت‌شده', 'review' => 'در انتظار بررسی'];
    public const ORDER_STATES = ['provisioning' => 'در حال اجرا', 'review' => 'نیازمند بررسی', 'failed' => 'انجام نشد'];

    public static function install(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_sale (
            id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            admin_id VARCHAR(32) NOT NULL, customer_id VARCHAR(32) NULL,
            panel_code VARCHAR(64) NOT NULL, panel_name VARCHAR(300) NOT NULL, username VARCHAR(40) NOT NULL,
            gigabytes INT UNSIGNED NOT NULL, days SMALLINT UNSIGNED NOT NULL, amount BIGINT UNSIGNED NOT NULL,
            ip_limit SMALLINT UNSIGNED NOT NULL, state VARCHAR(20) NOT NULL, created_at BIGINT UNSIGNED NOT NULL,
            delivery_at BIGINT UNSIGNED NULL, paid_at BIGINT UNSIGNED NULL, payment_revision INT UNSIGNED NOT NULL DEFAULT 0,
            KEY idx_ms_admin (admin_id, created_at), KEY idx_ms_customer (customer_id, created_at),
            KEY idx_ms_outstanding (state, paid_at, created_at), KEY idx_ms_panel_user (panel_code, username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_sale_payment (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sale_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            revision INT UNSIGNED NOT NULL, actor_id VARCHAR(32) NOT NULL, occurred_at BIGINT UNSIGNED NOT NULL,
            action VARCHAR(12) NOT NULL, amount BIGINT NOT NULL, reason VARCHAR(250) NOT NULL,
            UNIQUE KEY uniq_ms_payment (sale_id, revision), KEY idx_ms_payment_time (occurred_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_subscription (
            id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            panel_code VARCHAR(64) NOT NULL, panel_name VARCHAR(300) NOT NULL, username VARCHAR(191) NOT NULL,
            source_invoice VARCHAR(200) COLLATE utf8mb4_bin NULL,
            link TEXT NULL, link_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
            identity_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL, provider_id VARCHAR(191) NULL,
            snapshot TEXT NULL, created_at BIGINT UNSIGNED NOT NULL,
            UNIQUE KEY uniq_ms_source_invoice (source_invoice), KEY idx_ms_link (link_hash),
            KEY idx_ms_username (username), KEY idx_ms_identity (panel_code, username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'subscription_id')) {
            $pdo->exec("ALTER TABLE admin_manual_sale
                ADD COLUMN subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                ADD COLUMN order_kind VARCHAR(8) NOT NULL DEFAULT 'sale',
                ADD COLUMN paid_requested TINYINT NOT NULL DEFAULT 0,
                ADD COLUMN evidence MEDIUMTEXT NULL,
                ADD KEY idx_ms_subscription (subscription_id, state, created_at)");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_sale_price (
            sale_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, revision INT UNSIGNED NOT NULL,
            actor_id VARCHAR(32) NOT NULL, occurred_at BIGINT UNSIGNED NOT NULL,
            old_amount BIGINT UNSIGNED NOT NULL, new_amount BIGINT UNSIGNED NOT NULL, reason VARCHAR(250) NOT NULL,
            PRIMARY KEY (sale_id, revision)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Each old sale already has a stable ID and its own legacy invoice. Keep those IDs and receipts.
        Store::tx($pdo, static function () use ($pdo): void {
            $pdo->exec("INSERT INTO admin_manual_subscription (id, panel_code, panel_name, username, source_invoice, created_at)
                SELECT id, panel_code, panel_name, username, id, created_at FROM admin_manual_sale WHERE subscription_id IS NULL
                ON DUPLICATE KEY UPDATE id=admin_manual_subscription.id");
            $rows = $pdo->query("SELECT m.id, i.user_info FROM admin_manual_sale m LEFT JOIN invoice i
                ON BINARY i.id_invoice=m.id AND i.bottype='admin_manual_sale' WHERE m.subscription_id IS NULL");
            $update = $pdo->prepare('UPDATE admin_manual_subscription SET link=?, link_hash=?, provider_id=? WHERE id=?');
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $remote = json_decode((string) $row['user_info'], true);
                $link = self::remoteLink(is_array($remote) ? $remote : []);
                $providerId = self::providerId(is_array($remote) ? $remote : []);
                $update->execute([$link, self::linkHash($link), $providerId, $row['id']]);
            }
            $pdo->exec('UPDATE admin_manual_sale SET subscription_id=id, paid_requested=(paid_at IS NOT NULL) WHERE subscription_id IS NULL');
        });
    }

    public static function available(PDO $pdo): bool
    {
        return Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'subscription_id')
            && Db::rxTableColumnPresent($pdo, 'admin_manual_subscription', 'snapshot')
            && Db::rxTableColumnPresent($pdo, 'admin_manual_sale_price', 'revision');
    }

    public static function validId(string $id): bool
    {
        return preg_match('/\A[a-f0-9]{16}\z/', $id) === 1;
    }

    public static function find(PDO $pdo, string $id, bool $lock = false): ?array
    {
        $query = $pdo->prepare('SELECT * FROM admin_manual_sale WHERE id=?' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$id]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function subscription(PDO $pdo, string $id): ?array
    {
        $query = $pdo->prepare("SELECT x.*, COALESCE(SUM(m.amount),0) AS booked,
            COALESCE(SUM(CASE WHEN m.paid_at IS NOT NULL THEN m.amount ELSE 0 END),0) AS collected,
            COALESCE(SUM(CASE WHEN m.paid_at IS NULL THEN m.amount ELSE 0 END),0) AS debt,
            COUNT(m.id) AS orders FROM admin_manual_subscription x LEFT JOIN admin_manual_sale m
            ON m.subscription_id=x.id AND m.state='delivered' WHERE x.id=? GROUP BY x.id, x.panel_code,
            x.panel_name, x.username, x.source_invoice, x.link, x.link_hash, x.identity_hash, x.provider_id, x.snapshot, x.created_at");
        $query->execute([$id]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function subscriptions(PDO $pdo, string $term, string $sort, int $page, bool $debtOnly = false): array
    {
        [$where, $parameters] = self::search($term, false);
        $order = match ($sort) {
            'name' => 'x.username ASC, x.id ASC',
            'debt' => 'debt DESC, latest DESC, x.id DESC',
            'id' => "CASE WHEN x.provider_id REGEXP '^[0-9]{1,19}$' THEN 0 WHEN x.provider_id IS NOT NULL THEN 1 ELSE 2 END,
                CASE WHEN x.provider_id REGEXP '^[0-9]{1,19}$' THEN CAST(x.provider_id AS UNSIGNED) END, x.provider_id, x.id",
            default => 'latest DESC, x.id DESC',
        };
        $offset = self::offset($page);
        $having = $debtOnly ? ' AND debt > 0' : '';
        $stmt = $pdo->prepare("SELECT x.id, x.username, x.panel_name, x.provider_id, COUNT(m.id) AS orders,
            SUM(CASE WHEN m.paid_at IS NULL THEN m.amount ELSE 0 END) AS debt, MAX(m.created_at) AS latest
            FROM admin_manual_subscription x JOIN admin_manual_sale m ON m.subscription_id=x.id AND m.state='delivered'
            WHERE $where GROUP BY x.id, x.username, x.panel_name, x.provider_id HAVING orders > 0 $having
            ORDER BY $order LIMIT 9 OFFSET $offset");
        $stmt->execute($parameters);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function subscriptionCount(PDO $pdo, string $term): int
    {
        [$where, $parameters] = self::search($term, false);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM admin_manual_subscription x WHERE $where
            AND EXISTS (SELECT 1 FROM admin_manual_sale m WHERE m.subscription_id=x.id AND m.state='delivered')");
        $stmt->execute($parameters);
        return (int) $stmt->fetchColumn();
    }

    public static function listing(PDO $pdo, string $filter, int $page, string $term = '', string $subscription = ''): array
    {
        [$where, $parameters] = self::search($term, true);
        $where .= match ($filter) {
            'unpaid' => " AND m.state='delivered' AND m.paid_at IS NULL",
            'paid' => " AND m.state='delivered' AND m.paid_at IS NOT NULL",
            'review' => " AND m.state IN ('provisioning','review')",
            default => '',
        };
        if ($subscription !== '') {
            $where .= ' AND m.subscription_id=?';
            $parameters[] = $subscription;
        }
        $offset = self::offset($page);
        $query = $pdo->prepare("SELECT m.* FROM admin_manual_sale m JOIN admin_manual_subscription x ON x.id=m.subscription_id
            WHERE $where ORDER BY m.created_at DESC, m.id DESC LIMIT 9 OFFSET $offset");
        $query->execute($parameters);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function offset(int $page): int
    {
        return max(0, min(9999, $page)) * 8;
    }

    private static function search(string $term, bool $orders): array
    {
        $term = trim($term);
        if ($term === '') {
            return ['1=1', []];
        }
        if (strlen($term) > 4000) {
            return ['1=0', []];
        }
        if (str_contains($term, '://')) {
            return ['x.link_hash=?', [self::linkHash($term)]];
        }
        $term = ltrim(ServiceSearch::asciiDigits($term), '#');
        $like = '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $where = "x.id=? OR x.source_invoice=? OR x.provider_id=? OR x.username LIKE ? ESCAPE '!'";
        return $orders ? ["($where OR m.id=?)", [$term, $term, $term, $like, $term]] : ["($where)", [$term, $term, $term, $like]];
    }

    public static function status(array $order): string
    {
        return $order['state'] === 'delivered'
            ? ($order['paid_at'] === null ? 'پرداخت‌نشده' : ((int) $order['amount'] === 0 ? 'رایگان' : 'پرداخت‌شده'))
            : (self::ORDER_STATES[$order['state']] ?? 'نامشخص');
    }

    public static function remoteLink(array $data): ?string
    {
        $link = $data['subscription_url'] ?? null;
        if (ServiceDelivery::rxValidSubscriptionUrl($link) && strlen($link) <= 4000) {
            return ServiceDelivery::rxNormalizeSubscriptionUrl($link);
        }
        $config = $data['configs'][0] ?? $data['links'][0] ?? null;
        return is_string($config) && strlen($config) <= 4000 && preg_match('~\A[a-z][a-z0-9+.-]*://\S+\z~iD', $config) === 1 ? $config : null;
    }

    public static function linkHash(?string $link): ?string
    {
        return $link === null ? null : hash('sha256', ServiceDelivery::rxNormalizeSubscriptionUrl(trim($link)));
    }

    public static function providerId(array $data): ?string
    {
        $id = $data['panel_user_id'] ?? $data['uuid'] ?? null;
        return (is_string($id) || is_int($id)) && strlen((string) $id) <= 191 && (string) $id !== '' ? (string) $id : null;
    }

    public static function number(string $input, int $min, int $max): ?int
    {
        $input = ServiceSearch::asciiDigits(trim($input));
        if (preg_match('/\A[0-9]{1,3}(?:[,٬][0-9]{3})+\z/u', $input)) {
            $input = str_replace([',', '٬'], '', $input);
        }
        if (!preg_match('/\A[0-9]{1,12}\z/', $input)) {
            return null;
        }
        $value = (int) $input;
        return $value >= $min && $value <= $max ? $value : null;
    }

    public static function username(string $input): ?string
    {
        $input = strtolower(trim($input));
        return preg_match('/\A[a-z0-9][a-z0-9_-]{1,30}[a-z0-9]\z/', $input) ? $input : null;
    }

    public static function changePayment(PDO $pdo, string $id, string $admin, int $revision, bool $paid, string $reason = ''): array
    {
        $reason = self::reason($reason, !$paid);
        return Store::tx($pdo, static function () use ($pdo, $id, $admin, $revision, $paid, $reason): array {
            $row = self::editable($pdo, $id, $revision);
            if ((int) $row['amount'] === 0 || $paid === ($row['paid_at'] !== null)) {
                return $row;
            }
            self::writePayment($pdo, $id, $admin, $revision + 1, (int) $row['amount'], time(), $paid,
                $reason !== '' ? $reason : 'ثبت دریافت وجه');
            return self::find($pdo, $id);
        });
    }

    public static function changeAmount(PDO $pdo, string $id, string $admin, int $revision, int $amount, string $reason): array
    {
        $reason = self::reason($reason, true);
        if ($amount < 0 || $amount > self::MAX_PRICE) {
            throw new InvalidArgumentException('مبلغ جدید معتبر نیست.');
        }
        return Store::tx($pdo, static function () use ($pdo, $id, $admin, $revision, $amount, $reason): array {
            $row = self::editable($pdo, $id, $revision);
            $old = (int) $row['amount'];
            if ($amount === $old) {
                return $row;
            }
            $now = time();
            if ($old > 0 && $row['paid_at'] !== null) {
                self::writePayment($pdo, $id, $admin, ++$revision, $old, $now, false, 'ابطال دریافت قبلی برای اصلاح مبلغ');
            }
            $pdo->prepare('INSERT INTO admin_manual_sale_price (sale_id, revision, actor_id, occurred_at, old_amount, new_amount, reason)
                VALUES (?,?,?,?,?,?,?)')->execute([$id, ++$revision, $admin, $now, $old, $amount, $reason]);
            $pdo->prepare('UPDATE admin_manual_sale SET amount=?, paid_at=?, payment_revision=? WHERE id=?')
                ->execute([$amount, $amount === 0 ? $now : null, $revision, $id]);
            return self::find($pdo, $id);
        });
    }

    private static function editable(PDO $pdo, string $id, int $revision): array
    {
        $row = self::find($pdo, $id, true);
        if (!$row || $row['state'] !== 'delivered') {
            throw new InvalidArgumentException('اصلاح مالی پس از تأیید تحویل امکان‌پذیر است.');
        }
        if ($revision !== (int) $row['payment_revision']) {
            throw new InvalidArgumentException('سفارش تغییر کرده است. جزئیات را دوباره باز کنید.');
        }
        return $row;
    }

    private static function reason(string $reason, bool $required): string
    {
        $reason = trim($reason);
        if (($required && $reason === '') || mb_strlen($reason) > 250 || str_contains($reason, '://')) {
            throw new InvalidArgumentException('دلیل یا شمارهٔ پیگیری را حداکثر در ۲۵۰ نویسه و بدون لینک وارد کنید.');
        }
        return $reason;
    }

    public static function writePayment(PDO $pdo, string $id, string $admin, int $revision, int $amount, int $now, bool $paid, string $reason): void
    {
        $pdo->prepare('INSERT INTO admin_manual_sale_payment (sale_id, revision, actor_id, occurred_at, action, amount, reason)
            VALUES (?,?,?,?,?,?,?)')->execute([$id, $revision, $admin, $now, $paid ? 'received' : 'reversed', $paid ? $amount : -$amount, $reason]);
        $pdo->prepare('UPDATE admin_manual_sale SET paid_at=?, payment_revision=? WHERE id=?')->execute([$paid ? $now : null, $revision, $id]);
    }

    public static function history(PDO $pdo, string $id, int $page = 0): array
    {
        $offset = self::offset($page);
        $query = $pdo->prepare("SELECT * FROM (
            SELECT revision, actor_id, occurred_at, action, amount, reason, NULL AS old_amount, NULL AS new_amount
                FROM admin_manual_sale_payment WHERE sale_id=?
            UNION ALL
            SELECT revision, actor_id, occurred_at, 'price', CAST(new_amount AS SIGNED)-CAST(old_amount AS SIGNED), reason, old_amount, new_amount
                FROM admin_manual_sale_price WHERE sale_id=?
            ) events ORDER BY revision DESC LIMIT 9 OFFSET $offset");
        $query->execute([$id, $id]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
