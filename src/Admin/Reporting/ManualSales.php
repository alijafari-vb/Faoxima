<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Delivery\ServiceDelivery;
use Faoxima\Services\Fulfillment\Delivery;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Panels\ConnectionPolicy;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\PanelLimits;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class ManualSales
{
    public const INVOICE_TYPE = 'admin_manual_sale';
    public const PRODUCT = '⚙️ سرویس دلخواه';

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
    }

    public static function available(PDO $pdo): bool
    {
        return Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'payment_revision')
            && Db::rxTableColumnPresent($pdo, 'admin_manual_sale_payment', 'revision');
    }

    public static function panels(PDO $pdo): array
    {
        $rows = $pdo->query("SELECT * FROM marzban_panel WHERE status='active' ORDER BY position, id")->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($rows, self::supportsPanel(...)));
    }

    private static function supportsPanel(array $panel): bool
    {
        return Delivery::panelReconcilable($panel) && ($panel['national_net_status'] ?? '') !== 'on_national_net'
            && ($panel['type'] ?? '') !== 'jovadpanel' && !empty($panel['code_panel']);
    }

    private static function panel(PDO $pdo, string $code): ?array
    {
        $query = $pdo->prepare("SELECT * FROM marzban_panel WHERE code_panel = ? AND status='active' LIMIT 1");
        $query->execute([$code]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row && self::supportsPanel($row) ? $row : null;
    }

    public static function recentPanel(PDO $pdo, string $admin): ?string
    {
        $query = $pdo->prepare('SELECT panel_code FROM admin_manual_sale WHERE admin_id=? ORDER BY created_at DESC, id DESC LIMIT 1');
        $query->execute([$admin]);
        return $query->fetchColumn() ?: null;
    }

    public static function find(PDO $pdo, string $id, bool $lock = false): ?array
    {
        $query = $pdo->prepare('SELECT * FROM admin_manual_sale WHERE id=?' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$id]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function customerExists(PDO $pdo, string $id): bool
    {
        $query = $pdo->prepare('SELECT 1 FROM user WHERE id=? LIMIT 1');
        $query->execute([$id]);
        return $query->fetchColumn() !== false;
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

    public static function create(PDO $pdo, object $provider, string $admin, array $draft): array
    {
        $id = (string) ($draft['id'] ?? '');
        if (!preg_match('/\A[a-f0-9]{16}\z/', $id)) {
            throw new InvalidArgumentException('پیش‌نویس سفارش معتبر نیست.');
        }
        if ($existing = self::find($pdo, $id)) {
            if ($existing['admin_id'] !== $admin) {
                throw new InvalidArgumentException('پیش‌نویس سفارش معتبر نیست.');
            }
            return $existing;
        }
        $username = self::username((string) ($draft['username'] ?? ''));
        $volume = (int) ($draft['volume'] ?? 0);
        $days = (int) ($draft['days'] ?? 0);
        $price = (int) ($draft['price'] ?? -1);
        $customer = $draft['customer'] ?? null;
        if ($username === null || $volume < 1 || $volume > 100000 || $days < 1 || $days > 3650
            || $price < 0 || $price > 999999999999 || !is_bool($draft['paid'] ?? null)
            || ($customer !== null && (!is_string($customer) || !self::customerExists($pdo, $customer)))) {
            throw new InvalidArgumentException('نام، مشخصات سفارش یا شناسهٔ مشتری معتبر نیست.');
        }
        $panel = self::panel($pdo, (string) ($draft['panel'] ?? ''));
        if (!$panel) {
            throw new InvalidArgumentException('موقعیت انتخاب‌شده برای ایجاد اشتراک در دسترس نیست.');
        }
        $lock = PanelLimits::panel_limit_lock_acquire($panel['name_panel']);
        if ($lock === null) {
            throw new InvalidArgumentException('موقعیت در حال پردازش سفارش دیگری است. دوباره تأیید کنید.');
        }
        try {
            if ($existing = self::find($pdo, $id)) {
                if ($existing['admin_id'] !== $admin) {
                    throw new InvalidArgumentException('پیش‌نویس سفارش معتبر نیست.');
                }
                return $existing;
            }
            if (PanelLimits::panel_creation_limit_reached_unlocked($panel)) {
                throw new InvalidArgumentException('ظرفیت ساخت اشتراک در این موقعیت تکمیل است.');
            }
            $duplicate = $pdo->prepare('SELECT 1 FROM invoice WHERE Service_location=? AND username=? LIMIT 1');
            $duplicate->execute([$panel['name_panel'], $username]);
            if ($duplicate->fetchColumn() !== false) {
                throw new InvalidArgumentException('این نام اشتراک در این موقعیت استفاده شده است.');
            }
            $before = ProviderState::panelSnapshot($provider, $panel['name_panel'], $username, $panel['type']);
            if (empty($before['ok'])) {
                throw new InvalidArgumentException('بررسی نام اشتراک در پنل ممکن نشد. دوباره تأیید کنید.');
            }
            if (!empty($before['exists'])) {
                throw new InvalidArgumentException('این نام اشتراک در پنل وجود دارد. نام دیگری انتخاب کنید.');
            }

            $now = time();
            $limit = ConnectionPolicy::customIpLimit($panel);
            Store::tx($pdo, static function () use ($pdo, $id, $admin, $customer, $panel, $username, $volume, $days, $price, $now, $limit, $draft): void {
                $pdo->prepare("INSERT INTO admin_manual_sale
                    (id,admin_id,customer_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,'provisioning',?)")
                    ->execute([$id, $admin, $customer, $panel['code_panel'], $panel['name_panel'], $username, $volume, $days, $price, $limit, $now]);
                $pdo->prepare("INSERT INTO invoice
                    (id_invoice,id_user,username,Service_location,time_sell,name_product,price_product,Volume,Service_time,Status,bottype,notifctions,ip_limit)
                    VALUES (?,?,?,?,?,?,?,?,?,'processing',?,?,?)")
                    ->execute([$id, $customer ?? $admin, $username, $panel['name_panel'], (string) $now, self::PRODUCT, $price, $volume, $days,
                        self::INVOICE_TYPE, '{"volume":false,"time":false}', $limit]);
                if ($draft['paid'] || $price === 0) {
                    self::writePayment($pdo, $id, $admin, 1, $price, $now, true, 'ثبت هنگام صدور سفارش');
                }
            });
        } finally {
            PanelLimits::panel_limit_lock_release($lock);
        }

        try {
            $remote = $provider->createUser($panel['name_panel'], 'customvolume', $username, [
                'expire' => $now + $days * 86400, 'data_limit' => $volume * 1073741824,
                'from_id' => $customer ?? $admin, 'username' => '', 'type' => 'manual sale ' . $id,
                'ip_limit' => $limit, 'id_invoice' => $id,
            ], false);
            if (($remote['status'] ?? '') === 'successful' && ($remote['username'] ?? null) === $username) {
                return self::complete($pdo, $id, $remote);
            }
        } catch (Throwable $error) {
            error_log('[manual sale] Provisioning requires review: ' . $id . ' (' . $error::class . ')');
        }
        return self::needsReview($pdo, $id);
    }

    private static function needsReview(PDO $pdo, string $id): array
    {
        return Store::tx($pdo, static function () use ($pdo, $id): array {
            $row = self::find($pdo, $id, true);
            if ($row['state'] === 'provisioning') {
                $pdo->prepare("UPDATE admin_manual_sale SET state='review' WHERE id=?")->execute([$id]);
                $pdo->prepare("UPDATE invoice SET Status='manual_review' WHERE id_invoice=? AND Status='processing' AND bottype=?")
                    ->execute([$id, self::INVOICE_TYPE]);
                $row['state'] = 'review';
            }
            return $row;
        });
    }

    public static function verifyDelivery(PDO $pdo, object $provider, string $id): array
    {
        $row = self::find($pdo, $id);
        if (!$row) {
            throw new InvalidArgumentException('سفارش پیدا نشد.');
        }
        if ($row['state'] === 'delivered' || time() - (int) $row['created_at'] < 60) {
            return $row;
        }
        $panel = self::panel($pdo, $row['panel_code']);
        if (!$panel) {
            return $row;
        }
        $live = ProviderState::panelSnapshot($provider, $panel['name_panel'], $row['username'], $panel['type']);
        if (empty($live['ok']) || empty($live['exists']) || ($live['username'] ?? '') !== $row['username']
            || (int) $live['data_limit'] !== (int) $row['gigabytes'] * 1073741824) {
            return $row;
        }
        $duration = (int) $row['days'] * 86400;
        $expiryDifference = !empty($live['pending'])
            ? abs((int) $live['pending_duration'] - $duration)
            : abs((int) $live['expire'] - ((int) $row['created_at'] + $duration));
        if ($expiryDifference > RX_PF_EXPIRE_TOLERANCE) {
            return $row;
        }
        $note = $live['raw']['note'] ?? null;
        if (!is_string($note) && $panel['type'] === 'rebecca') {
            $read = Rebecca::rebeccaGetUser($panel['name_panel'], $row['username']);
            $note = $read['data']['note'] ?? null;
        }
        if (!is_string($note) || !str_ends_with(trim($note), '| manual sale ' . $id)) {
            return $row;
        }
        return self::complete($pdo, $id, $live['raw']);
    }

    private static function complete(PDO $pdo, string $id, array $remote): array
    {
        return Store::tx($pdo, static function () use ($pdo, $id, $remote): array {
            $sale = self::find($pdo, $id, true);
            if ($sale['state'] === 'delivered') {
                return $sale;
            }
            $details = array_intersect_key($remote, array_flip(['username', 'subscription_url', 'panel_user_id', 'uuid']));
            $links = $remote['configs'] ?? $remote['links'] ?? [];
            if (is_array($links)) {
                $details['configs'] = array_values(array_filter(array_slice($links, 0, 5),
                    static fn ($value): bool => is_string($value) && strlen($value) <= 4000));
            }
            $now = time();
            $invoice = $pdo->prepare("UPDATE invoice SET Status='active', user_info=?, time_sell=?
                WHERE id_invoice=? AND bottype=? AND Status IN ('processing','manual_review')");
            $invoice->execute([json_encode($details, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), (string) $now, $id, self::INVOICE_TYPE]);
            if ($invoice->rowCount() !== 1) {
                throw new RuntimeException('manual_sale_invoice_not_ready');
            }
            $pdo->prepare("UPDATE admin_manual_sale SET state='delivered', delivery_at=? WHERE id=?")->execute([$now, $id]);
            return self::find($pdo, $id);
        });
    }

    public static function connection(PDO $pdo, string $id): ?string
    {
        $query = $pdo->prepare('SELECT user_info FROM invoice WHERE id_invoice=? AND bottype=?');
        $query->execute([$id, self::INVOICE_TYPE]);
        $remote = json_decode((string) $query->fetchColumn(), true);
        $link = $remote['subscription_url'] ?? null;
        if (ServiceDelivery::rxValidSubscriptionUrl($link) && strlen($link) <= 1800) {
            return ServiceDelivery::rxNormalizeSubscriptionUrl($link);
        }
        $first = $remote['configs'][0] ?? null;
        return is_string($first) && strlen($first) <= 1800 ? $first : null;
    }

    public static function changePayment(PDO $pdo, string $id, string $admin, int $revision, bool $paid, string $reason = ''): array
    {
        $reason = trim($reason);
        if (!$paid && ($reason === '' || mb_strlen($reason) > 250)) {
            throw new InvalidArgumentException('دلیل اصلاح را در حداکثر ۲۵۰ نویسه وارد کنید.');
        }
        return Store::tx($pdo, static function () use ($pdo, $id, $admin, $revision, $paid, $reason): array {
            $row = self::find($pdo, $id, true);
            if (!$row || (int) $row['amount'] === 0) {
                throw new InvalidArgumentException('این سفارش پرداخت قابل تغییر ندارد.');
            }
            if ($revision !== (int) $row['payment_revision'] || $paid === ($row['paid_at'] !== null)) {
                return $row;
            }
            self::writePayment($pdo, $id, $admin, $revision + 1, (int) $row['amount'], time(), $paid,
                $paid ? 'ثبت دریافت وجه' : $reason);
            return self::find($pdo, $id);
        });
    }

    private static function writePayment(PDO $pdo, string $id, string $admin, int $revision, int $amount, int $now, bool $paid, string $reason): void
    {
        $pdo->prepare('INSERT INTO admin_manual_sale_payment (sale_id, revision, actor_id, occurred_at, action, amount, reason)
            VALUES (?,?,?,?,?,?,?)')->execute([$id, $revision, $admin, $now, $paid ? 'received' : 'reversed', $paid ? $amount : -$amount, $reason]);
        $pdo->prepare('UPDATE admin_manual_sale SET paid_at=?, payment_revision=? WHERE id=?')->execute([$paid ? $now : null, $revision, $id]);
    }

    public static function history(PDO $pdo, string $id): array
    {
        $query = $pdo->prepare('SELECT actor_id, occurred_at, action, amount, reason FROM admin_manual_sale_payment
            WHERE sale_id=? ORDER BY revision DESC LIMIT 5');
        $query->execute([$id]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function listing(PDO $pdo, string $filter, int $page): array
    {
        $where = match ($filter) {
            'unpaid' => "WHERE state='delivered' AND paid_at IS NULL",
            'review' => "WHERE state<>'delivered'",
            default => '',
        };
        $offset = max(0, min(999, $page)) * 6;
        return $pdo->query("SELECT * FROM admin_manual_sale $where ORDER BY created_at DESC, id DESC LIMIT 7 OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
    }
}
