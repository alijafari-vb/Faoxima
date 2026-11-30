<?php

declare(strict_types=1);

namespace Faoxima\Admin\Activity;

use DateTimeImmutable;
use DateTimeZone;
use Faoxima\Services\Subscriptions\ServiceSearch;
use PDO;
use PDOException;

final class ActivityHistory
{
    public const GROUPS = [
        'subscription' => ['اشتراک', [
            'purchase' => 'خرید اشتراک', 'trial' => 'اشتراک تست', 'renewal' => 'تمدید اشتراک',
            'admin_renewal' => 'تمدید مدیریتی', 'renewal_funding' => 'تأمین هزینهٔ تمدید',
            'renewal_execution' => 'اجرای تمدید', 'reservation' => 'تمدید رزروی',
            'volume' => 'خرید حجم', 'time' => 'خرید زمان', 'admin_volume' => 'تغییر حجم توسط مدیر', 'admin_time' => 'تغییر زمان توسط مدیر',
            'rotate_link' => 'تعویض لینک اشتراک', 'refund' => 'درخواست بازگشت وجه',
            'subscription_status' => 'تغییر وضعیت اشتراک', 'subscription_sync' => 'همگام‌سازی وضعیت اشتراک',
            'admin_subscription_status' => 'درخواست تغییر وضعیت توسط مدیر',
            'subscription_limits' => 'تغییر محدودیت اشتراک', 'subscription_plan' => 'تغییر مشخصات پلن',
            'subscription_delete' => 'حذف اشتراک', 'subscription_note' => 'ویرایش یادداشت', 'subscription_name' => 'تغییر نام اشتراک',
            'transfer' => 'انتقال مالکیت', 'transfer_order' => 'ثبت انتقال اشتراک',
            'relocation' => 'تغییر پنل اشتراک', 'relocation_order' => 'درخواست تغییر پنل', 'service_operation' => 'عملیات اشتراک',
        ]],
        'finance' => ['مالی', [
            'wallet_topup' => 'شارژ کیف پول', 'wallet_admin' => 'تعدیل کیف پول توسط مدیر', 'wallet_entry' => 'گردش کیف پول',
            'wallet_balance' => 'تغییر ماندهٔ کیف پول', 'wallet_transfer' => 'انتقال موجودی', 'wallet_refund' => 'بازگشت وجه به کیف پول',
            'wallet_gift' => 'هدیه یا پاداش کیف پول', 'checkout' => 'تسویهٔ سفارش', 'payment' => 'پرداخت',
            'payment_fulfillment' => 'اجرای پرداخت', 'gift_code' => 'استفاده از کد هدیه', 'discount_use' => 'استفاده از کد تخفیف',
            'discount_manage' => 'مدیریت کد تخفیف اختصاصی', 'gift_code_manage' => 'مدیریت کد هدیهٔ اختصاصی',
        ]],
        'account' => ['حساب کاربر', [
            'registration' => 'ثبت‌نام کاربر', 'user_delete' => 'حذف کاربر', 'user_status' => 'تغییر وضعیت حساب',
            'user_role' => 'تغییر سطح کاربری', 'agent_expiry' => 'تغییر انقضای نمایندگی', 'user_discount' => 'تغییر تخفیف اختصاصی',
            'agent_limit' => 'تغییر سقف نمایندگی', 'test_quota' => 'تغییر سهمیهٔ تست', 'relocation_limit' => 'تغییر سقف جابه‌جایی',
            'notifications' => 'تغییر اعلان‌ها', 'user_verification' => 'تغییر احراز هویت', 'payment_access' => 'تغییر دسترسی پرداخت',
            'phone' => 'تغییر شمارهٔ تماس', 'account_name' => 'ویرایش نام نمایشی', 'telegram_name' => 'تغییر نام کاربری تلگرام',
            'terms' => 'تغییر وضعیت پذیرش قوانین', 'ticket' => 'تیکت پشتیبانی', 'referral' => 'معرفی کاربر',
            'reward_points' => 'تغییر امتیاز', 'card_block' => 'مسدودکردن کارت', 'card_unblock' => 'رفع مسدودی کارت',
            'agent_request' => 'درخواست نمایندگی', 'admin_message' => 'پیام مدیر به کاربر', 'admin_role' => 'دسترسی مدیریت',
            'admin_settings' => 'تغییر تنظیمات مدیریت',
        ]],
    ];

    public const ACTORS = ['user' => 'کاربر', 'admin' => 'مدیر', 'system' => 'خودکار', 'unknown' => 'نامشخص'];
    public const CHANNELS = ['telegram' => 'بات', 'miniapp' => 'مینی‌اپ', 'web' => 'پنل وب', 'management' => 'API مدیریت',
        'cron' => 'کار زمان‌بندی‌شده', 'payment' => 'وب‌هوک پرداخت', 'provider' => 'وب‌هوک پنل',
        'database' => 'ثبت پایگاه داده', 'legacy' => 'سابقهٔ پیشین'];
    public const SORTS = ['newest' => 'جدیدترین', 'oldest' => 'قدیمی‌ترین', 'amount_high' => 'بیشترین مبلغ', 'amount_low' => 'کمترین مبلغ'];
    public const SOURCES = [
        'invoice' => 'سفارش اشتراک', 'user' => 'حساب کاربر', 'service_other' => 'عملیات اشتراک',
        'wallet_ledger' => 'دفتر کیف پول', 'Payment_report' => 'پرداخت', 'checkout_order' => 'تسویهٔ سفارش',
        'payment_fulfillment' => 'اجرای پرداخت', 'renewal_operation' => 'اجرای تمدید', 'queued_renewal' => 'رزرو تمدید',
        'cancel_service' => 'درخواست بازگشت وجه', 'support_message' => 'پشتیبانی', 'Requestagent' => 'درخواست نمایندگی',
        'Discount' => 'هدیه', 'DiscountSell' => 'تخفیف', 'Giftcodeconsumed' => 'مصرف کد', 'admin' => 'مدیریت دسترسی',
        'panel_settings' => 'تنظیمات پنل مدیریت',
        'test_account_user_override' => 'سهمیهٔ تست', 'user_card_block' => 'محدودیت کارت', 'affiliate_referral_claims' => 'معرفی کاربر',
    ];
    public const PHASES = ['i' => 'ایجاد', 'u' => 'تغییر یا اقدام', 'd' => 'حذف', 'b' => 'ورود سابقهٔ پیشین'];
    public const EXACT_FILTERS = [
        'activity_by' => 'شناسهٔ انجام‌دهنده', 'activity_user' => 'شناسهٔ تلگرام کاربر',
        'activity_order' => 'شماره سفارش اشتراک', 'activity_from' => 'از تاریخ', 'activity_to' => 'تا تاریخ',
    ];
    public const OUTCOMES = [
        'success' => ['تکمیل‌شده', ['done', 'active', 'verified', 'paid', 'applied', 'completed', 'approved', 'accept', 'accepted', 'refunded']],
        'waiting' => ['در جریان', ['unpaid', 'pending', 'processing', 'waiting', 'applying', 'awaiting_choice', 'send_on_hold', 'on_hold']],
        'failed' => ['ناموفق یا لغوشده', ['failed', 'reject', 'rejected', 'cancelled', 'canceled', 'cancel', 'reversed', 'expired']],
        'review' => ['نیازمند بررسی', ['review', 'manual_review', 'retry', 'uncertain']],
    ];

    public static function kinds(): array
    {
        return array_merge(...array_column(self::GROUPS, 1));
    }

    public static function page(PDO $pdo, string $userId, string $invoiceId, array $input): array
    {
        return self::query($pdo, $userId, $invoiceId, $input, false);
    }

    public static function directory(PDO $pdo, array $input): array
    {
        return self::query($pdo, '', '', $input, true);
    }

    private static function query(PDO $pdo, string $userId, string $invoiceId, array $input, bool $directory): array
    {
        $filters = self::filters($input);
        if (!$directory) {
            unset($filters['activity_user']);
        }
        if ($invoiceId !== '') {
            unset($filters['activity_order']);
        }
        $rawSearch = $input['activity_q'] ?? '';
        $invalidSearch = !is_string($rawSearch) || (trim($rawSearch) !== '' && !isset($filters['activity_q']));
        $invalidFilters = [];
        foreach (array_diff_key(self::EXACT_FILTERS, $filters) as $key => $label) {
            if (($key === 'activity_user' && !$directory) || ($key === 'activity_order' && $invoiceId !== '')) {
                continue;
            }
            $value = $input[$key] ?? '';
            if (!is_string($value) || trim($value) !== '') {
                $invalidFilters[$key] = $label;
            }
        }
        $result = [
            'items' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'filters' => $filters,
            'available' => true, 'invalid_search' => $invalidSearch, 'invalid_filters' => $invalidFilters,
        ];
        if ($invalidSearch || $invalidFilters !== [] || (!$directory && $userId === '' && $invoiceId === '')) {
            return $result;
        }
        $parts = $directory || $invoiceId !== '' ? [] : ['(user_id = ? OR related_user_id = ?)'];
        $args = $parts === [] ? [] : [$userId, $userId];
        if ($directory && isset($filters['activity_user'])) {
            $parts[] = '(user_id = ? OR related_user_id = ?)';
            array_push($args, $filters['activity_user'], $filters['activity_user']);
        }
        foreach (['activity_kind' => 'kind', 'activity_actor' => 'actor_kind', 'activity_channel' => 'channel',
            'activity_source' => 'source_table', 'activity_phase' => 'phase'] as $key => $field) {
            if (isset($filters[$key])) {
                $parts[] = "$field = ?";
                $args[] = $filters[$key];
            }
        }
        if (isset($filters['activity_by'])) {
            $parts[] = 'BINARY actor_id = ?';
            $args[] = $filters['activity_by'];
        }
        if (isset($filters['activity_group'])) {
            $kinds = array_keys(self::GROUPS[$filters['activity_group']][1]);
            $parts[] = 'kind IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')';
            array_push($args, ...$kinds);
        }
        if (isset($filters['activity_state'])) {
            $states = self::OUTCOMES[$filters['activity_state']][1];
            $parts[] = 'state IN (' . implode(', ', array_fill(0, count($states), '?')) . ')';
            array_push($args, ...$states);
        }
        foreach (['activity_from' => '>=', 'activity_to' => '<'] as $key => $operator) {
            if (isset($filters[$key])) {
                $date = self::day($filters[$key]);
                $parts[] = "occurred_at $operator ?";
                $args[] = ($key === 'activity_to' ? $date->modify('+1 day') : $date)->getTimestamp();
            }
        }
        $requestedPage = is_scalar($input['activity_page'] ?? null) ? max(1, min(1000000, (int) $input['activity_page'])) : 1;
        $perPage = $directory ? 25 : 5;
        $order = match ($filters['activity_sort'] ?? 'newest') {
            'oldest' => 'occurred_at IS NULL, occurred_at ASC, id ASC',
            'amount_high' => 'amount IS NULL, amount DESC, occurred_at DESC, id DESC',
            'amount_low' => 'amount IS NULL, amount ASC, occurred_at DESC, id DESC',
            default => 'occurred_at DESC, id DESC',
        };
        try {
            $contextReady = $pdo->query("SHOW COLUMNS FROM fx_activity LIKE 'subject_checked'")->fetchColumn() !== false;
            $orderRef = $invoiceId !== '' ? $invoiceId : ($filters['activity_order'] ?? '');
            $trustedOld = "source_table NOT IN ('checkout_order', 'wallet_ledger')";
            $resolved = "CASE WHEN $trustedOld THEN invoice_id END";
            if ($contextReady) {
                $resolved = "CASE WHEN subject_checked = 1 THEN subject_invoice ELSE $resolved END";
            }
            if ($orderRef !== '') {
                $oldScope = "invoice_id = ? AND BINARY invoice_id = ? AND $trustedOld";
                $parts[] = $contextReady
                    ? "((subject_checked = 1 AND subject_invoice = ? AND BINARY subject_invoice = ?) OR (subject_checked = 0 AND $oldScope))"
                    : "($oldScope)";
                array_push($args, ...array_fill(0, $contextReady ? 4 : 2, $orderRef));
            }
            if (isset($filters['activity_q'])) {
                self::applySearch($parts, $args, $filters['activity_q'], $resolved, $contextReady);
            }
            $where = $parts === [] ? '1=1' : implode(' AND ', $parts);
            $count = $pdo->prepare("SELECT COUNT(*) FROM fx_activity WHERE $where");
            $count->execute($args);
            $result['total'] = (int) $count->fetchColumn();
            $result['pages'] = max(1, (int) ceil($result['total'] / $perPage));
            $result['page'] = min($requestedPage, $result['pages']);
            $offset = ($result['page'] - 1) * $perPage;
            $query = $pdo->prepare("SELECT *, ($resolved) AS resolved_order FROM fx_activity WHERE $where ORDER BY $order LIMIT $perPage OFFSET $offset");
            $query->execute($args);
            $result['items'] = $query->fetchAll(PDO::FETCH_ASSOC);
            foreach ($result['items'] as &$item) {
                $item['invoice_id'] = $item['resolved_order'];
                unset($item['resolved_order']);
            }
            unset($item);
            ActivityContext::attach($pdo, $result['items']);
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S02') {
                error_log('[activity] reading history failed (' . $error->getCode() . ')');
            }
            $result['available'] = false;
        }
        return $result;
    }

    private static function applySearch(array &$parts, array &$args, string $term, string $resolved, bool $contextReady): void
    {
        $matches = ['user_id = ?', 'related_user_id = ?', 'actor_id = ?', 'source_id = ?', "BINARY ($resolved) = ?",
            "LOCATE(?, CASE WHEN JSON_VALID(details) THEN CONCAT_WS(' ',
                JSON_UNQUOTE(JSON_EXTRACT(details, '$.username')), JSON_UNQUOTE(JSON_EXTRACT(details, '$.panel')),
                JSON_UNQUOTE(JSON_EXTRACT(details, '$.plan')), JSON_UNQUOTE(JSON_EXTRACT(details, '$.tracking'))) END) > 0"];
        array_push($args, ...array_fill(0, count($matches), $term));
        if (($eventId = ServiceSearch::numericId($term)) !== null) {
            $matches[] = 'id = CAST(? AS UNSIGNED)';
            $args[] = $eventId;
        }
        if ($contextReady) {
            $matches[] = "LOCATE(?, CASE WHEN JSON_VALID(subject_context) THEN CONCAT_WS(' ',
                JSON_UNQUOTE(JSON_EXTRACT(subject_context, '$.username')), JSON_UNQUOTE(JSON_EXTRACT(subject_context, '$.panel')),
                JSON_UNQUOTE(JSON_EXTRACT(subject_context, '$.panel_user_id'))) END) > 0";
            $args[] = $term;
        }
        $kinds = array_keys(array_filter(self::kinds(), static fn (string $label): bool => mb_stripos($label, $term) !== false));
        if ($kinds !== []) {
            $matches[] = 'kind IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')';
            array_push($args, ...$kinds);
        }
        $parts[] = '(' . implode(' OR ', $matches) . ')';
    }

    public static function archive(PDO $pdo, string $invoiceId): ?array
    {
        try {
            $query = $pdo->prepare('SELECT user_id, invoice_id, details FROM fx_activity
                WHERE invoice_id = ? AND BINARY invoice_id = ? AND source_table = ? ORDER BY id DESC LIMIT 1');
            $query->execute([$invoiceId, $invoiceId, 'invoice']);
            return $query->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S02') {
                error_log('[activity] reading archive failed (' . $error->getCode() . ')');
            }
            return null;
        }
    }

    public static function hasUser(PDO $pdo, string $id): bool
    {
        try {
            $query = $pdo->prepare('SELECT 1 FROM fx_activity WHERE user_id = ? OR related_user_id = ? LIMIT 1');
            $query->execute([$id, $id]);
            return (bool) $query->fetchColumn();
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S02') {
                error_log('[activity] reading user archive failed (' . $error->getCode() . ')');
            }
            return false;
        }
    }

    public static function recordRotation(PDO $pdo, array $invoice): void
    {
        self::record($pdo, (string) $invoice['id_user'], 'rotate_link', 'done', (string) $invoice['id_invoice']);
    }

    public static function recordAdminSettings(PDO $pdo, string $actor, string $section, array $changes): void
    {
        $statement = $pdo->prepare("INSERT INTO fx_activity
            (user_id, occurred_at, kind, state, actor_kind, actor_id, channel, source_table, source_id, phase, details)
            VALUES (?, UNIX_TIMESTAMP(), 'admin_settings', 'done', 'admin', ?, 'web', 'panel_settings', ?, 'u', ?)");
        $statement->execute([$actor, $actor, $section, json_encode(['settings' => $changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    public static function recordAdminMessage(PDO $pdo, string $user, mixed $response): void
    {
        $state = \Faoxima\Services\Fulfillment\DeliveryState::deliveryResultState($response);
        self::record($pdo, $user, 'admin_message', $state === 'confirmed' ? 'done' : $state);
    }

    private static function record(PDO $pdo, string $user, string $kind, string $state, ?string $invoice = null): void
    {
        $source = $invoice === null ? 'user' : 'invoice';
        try {
            $query = $pdo->prepare("INSERT INTO fx_activity
                (user_id, invoice_id, occurred_at, kind, state, actor_kind, actor_id, channel, source_table, source_id, phase)
                VALUES (?, ?, UNIX_TIMESTAMP(), ?, ?, COALESCE(@fx_actor_kind, 'unknown'),
                    @fx_actor_id, COALESCE(@fx_actor_channel, 'database'), ?, ?, 'u')");
            $query->execute([$user, $invoice, $kind, $state, $source, $invoice ?? $user]);
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S02') {
                error_log('[activity] recording ' . $kind . ' failed (' . $error->getCode() . ')');
            }
        }
    }

    private static function filters(array $input): array
    {
        $result = [];
        if (is_string($input['activity_by'] ?? null) && ($actor = ServiceSearch::numericId($input['activity_by'])) !== null) {
            $result['activity_by'] = $actor;
        }
        if (is_string($input['activity_user'] ?? null) && ($user = ServiceSearch::numericId($input['activity_user'])) !== null) {
            $result['activity_user'] = $user;
        }
        if (is_string($input['activity_q'] ?? null)) {
            $term = ServiceSearch::asciiDigits(trim($input['activity_q']));
            if (strlen($term) <= 400 && preg_match('/\A[\p{L}\p{N}\p{M} @._‌-]{1,100}\z/u', $term) === 1) {
                $result['activity_q'] = $term;
            }
        }
        if (is_string($input['activity_order'] ?? null)) {
            $order = trim($input['activity_order']);
            if (preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $order)) {
                $result['activity_order'] = $order;
            }
        }
        foreach ([
            'activity_kind' => self::kinds(), 'activity_group' => self::GROUPS, 'activity_actor' => self::ACTORS,
            'activity_channel' => self::CHANNELS, 'activity_state' => self::OUTCOMES, 'activity_sort' => self::SORTS,
            'activity_source' => self::SOURCES, 'activity_phase' => self::PHASES,
        ] as $key => $choices) {
            if (is_string($input[$key] ?? null) && isset($choices[$input[$key]])) {
                $result[$key] = $input[$key];
            }
        }
        foreach (['activity_from', 'activity_to'] as $key) {
            if (is_string($input[$key] ?? null) && ($date = self::day($input[$key])) !== null) {
                $result[$key] = $date->format('Y-m-d');
            }
        }
        if (isset($result['activity_from'], $result['activity_to']) && $result['activity_from'] > $result['activity_to']) {
            [$result['activity_from'], $result['activity_to']] = [$result['activity_to'], $result['activity_from']];
        }
        return $result;
    }

    private static function day(string $raw): ?DateTimeImmutable
    {
        $raw = ServiceSearch::asciiDigits(trim($raw));
        if (!preg_match('~^([0-9]{4})[/-]([0-9]{1,2})[/-]([0-9]{1,2})$~D', $raw, $parts)) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', array_slice($parts, 1));
        if ($year >= 1300 && $year <= 1499 && function_exists('jalali_to_gregorian')) {
            if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
                return null;
            }
            $gregorian = jalali_to_gregorian($year, $month, $day);
            if (gregorian_to_jalali(...$gregorian) !== [$year, $month, $day]) {
                return null;
            }
            [$year, $month, $day] = $gregorian;
        }
        if ($year < 1900 || $year > 2099 || !checkdate($month, $day, $year)) {
            return null;
        }
        $raw = sprintf('%04d-%02d-%02d', $year, $month, $day);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, new DateTimeZone('Asia/Tehran'));
        return $date && $date->format('Y-m-d') === $raw ? $date : null;
    }
}
