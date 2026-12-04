<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;
use Throwable;

final class PanelReport
{
    public const TABS = [
        'sales' => 'فروش اشتراک', 'manual_sales' => 'فروش دستی', 'payments' => 'پرداخت‌ها', 'wallet' => 'کیف پول',
        'users' => 'عضویت کاربران', 'activity' => 'رویدادها',
    ];
    public const PRESETS = ['7' => '۷ روز اخیر', '30' => '۳۰ روز اخیر', '90' => '۹۰ روز اخیر', 'custom' => 'بازهٔ دلخواه'];
    public const MANUAL_VIEWS = ['booked' => 'فروش ثبت‌شده', 'collected' => 'وصولی خالص', 'unpaid' => 'ماندهٔ پرداخت‌نشده'];
    private const SALE_LABELS = [
        'purchase' => 'خرید اولیه', 'extend_user' => 'تمدید اشتراک', 'extra_user' => 'حجم اضافه',
        'extra_time_user' => 'زمان اضافه', 'refund' => 'عودت وجه تأییدشده',
    ];
    private const ROLES = ['f' => 'مشتری', 'n' => 'نماینده', 'n2' => 'نمایندهٔ پیشرفته'];

    public static function filters(array $input): array
    {
        $tab = self::choice($input['tab'] ?? null, self::TABS, 'sales');
        $preset = self::choice($input['period'] ?? null, self::PRESETS, '30');
        $zone = new DateTimeZone('Asia/Tehran');
        $today = new DateTimeImmutable('today', $zone);
        $start = $preset === 'custom' ? self::day($input['from'] ?? null, $zone) : $today->modify('-' . ((int) $preset - 1) . ' days');
        $end = $preset === 'custom' ? self::day($input['to'] ?? null, $zone) : $today;

        if ($start === null || $end === null || $start > $end || $end > $today || $start->diff($end)->days > 365) {
            throw new InvalidArgumentException('یک بازهٔ معتبر تا امروز و حداکثر ۳۶۶ روز انتخاب کنید.');
        }

        $dimension = $input['dimension'] ?? '';
        $kind = $input['kind'] ?? '';
        if (!is_string($dimension) || mb_strlen($dimension) > 250 || !is_string($kind) || mb_strlen($kind) > 200) {
            throw new InvalidArgumentException('مقدار فیلتر معتبر نیست.');
        }
        $manualView = self::choice($input['manual_view'] ?? null, self::MANUAL_VIEWS, 'booked');
        if ($tab === 'manual_sales' && !in_array($kind, $manualView === 'collected' ? ['received', 'reversed'] : ['paid', 'unpaid'], true)) {
            $kind = '';
        }

        return [
            'tab' => $tab, 'period' => $preset, 'from' => $start, 'to' => $end,
            'start' => $start->getTimestamp(), 'end' => $end->modify('+1 day')->getTimestamp(),
            'dimension' => trim($dimension), 'kind' => trim($kind),
            'manual_view' => $manualView,
        ];
    }

    private static function choice(mixed $value, array $choices, string $fallback): string
    {
        return is_string($value) && isset($choices[$value]) ? $value : $fallback;
    }

    private static function day(mixed $value, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/\A([0-9]{4})[-\/]([0-9]{1,2})[-\/]([0-9]{1,2})\z/', ServiceSearch::asciiDigits(trim($value)), $parts)) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', array_slice($parts, 1));
        if ($year >= 1300 && $year <= 1499 && $month >= 1 && $month <= 12 && $day >= 1 && $day <= 31) {
            [$gy, $gm, $gd] = jalali_to_gregorian($year, $month, $day);
            if (gregorian_to_jalali($gy, $gm, $gd) !== [$year, $month, $day]) {
                return null;
            }
            [$year, $month, $day] = [$gy, $gm, $gd];
        }
        return $year >= 2000 && checkdate($month, $day, $year)
            ? new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), $zone) : null;
    }

    public static function load(PDO $pdo, array $filter, ?int $recordPage = null): array
    {
        [$source, $labels, $amountLabel, $dimensionLabel] = self::source($pdo, $filter['tab'], $filter['manual_view'] ?? 'booked');
        $region = 'event_at >= ? AND event_at < ?';
        $range = [$filter['start'], $filter['end']];
        $options = self::rows($pdo, "SELECT dimension, COUNT(*) AS quantity FROM ($source) report_events
            WHERE $region AND dimension IS NOT NULL GROUP BY BINARY dimension, dimension ORDER BY quantity DESC, dimension LIMIT 120", $range);
        $kinds = self::rows($pdo, "SELECT kind FROM ($source) report_events
            WHERE $region GROUP BY BINARY kind, kind ORDER BY COUNT(*) DESC, kind LIMIT 60", $range);
        $kindOptions = $labels;
        foreach ($kinds as $item) {
            $kindOptions[$item['kind']] ??= $item['kind'];
        }
        $where = $region;
        $params = $range;
        foreach (['dimension', 'kind'] as $field) {
            if ($filter[$field] !== '') {
                $where .= " AND BINARY $field = ?";
                $params[] = $filter[$field];
            }
        }
        $kindLabel = match ($filter['tab']) {
            'sales' => 'نوع فروش', 'manual_sales' => 'نوع ثبت', 'payments' => 'وضعیت پرداخت', 'wallet' => 'جهت گردش',
            'users' => 'نوع حساب', 'activity' => 'نوع انجام‌دهنده',
        };
        $all = self::rows($pdo, "SELECT COUNT(*) AS quantity, COUNT(DISTINCT member_id) AS members,
            COALESCE(SUM(amount),0) AS net, COALESCE(SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END),0) AS incoming,
            COALESCE(SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END),0) AS outgoing
            FROM ($source) report_events WHERE $where", $params)[0];
        $groups = self::rows($pdo, "SELECT kind, COUNT(*) AS quantity, COALESCE(SUM(amount),0) AS amount FROM ($source) report_events
            WHERE $where GROUP BY BINARY kind, kind ORDER BY quantity DESC, kind LIMIT 60", $params);
        $details = self::rows($pdo, "SELECT dimension, COUNT(*) AS quantity, COALESCE(SUM(amount),0) AS amount FROM ($source) report_events
            WHERE $where GROUP BY BINARY dimension, dimension ORDER BY quantity DESC, dimension LIMIT 30", $params);
        foreach ($groups as &$group) {
            $group['label'] = $labels[$group['kind']] ?? $group['kind'];
        }
        unset($group);
        $trend = self::rows($pdo, "SELECT DATE(FROM_UNIXTIME(event_at)) AS bucket, COUNT(*) AS quantity,
            COALESCE(SUM(ABS(amount)),0) AS amount FROM ($source) report_events WHERE $where GROUP BY bucket ORDER BY bucket", $params);

        $records = null;
        if ($recordPage !== null) {
            $pageSize = 20;
            $pages = max(1, (int) ceil((int) $all['quantity'] / $pageSize));
            $page = min($pages, max(1, $recordPage));
            $offset = ($page - 1) * $pageSize;
            $rows = self::rows($pdo, "SELECT event_at, member_id, kind, dimension, amount, reference
                FROM ($source) report_events WHERE $where
                ORDER BY event_at DESC, BINARY kind, BINARY reference LIMIT $pageSize OFFSET $offset", $params);
            $records = compact('page', 'pages', 'pageSize', 'rows');
        }
        return compact('records', 'all', 'groups', 'details', 'options', 'trend', 'amountLabel', 'dimensionLabel', 'kindLabel', 'kindOptions');
    }

    public static function dashboardSummary(PDO $pdo, array $starts, int $until): array
    {
        $summary = array_fill_keys(array_keys($starts), [
            'users' => null, 'purchases' => null, 'renewals' => null, 'net_sales' => null, 'payments' => null, 'manual_collected' => null,
        ]);
        if ($starts === []) {
            return $summary;
        }
        $fields = [
            'users' => 'COUNT(e.event_at) AS users',
            'sales' => "SUM(CASE WHEN e.kind='purchase' THEN 1 ELSE 0 END) AS purchases,
                SUM(CASE WHEN e.kind='extend_user' THEN 1 ELSE 0 END) AS renewals, COALESCE(SUM(e.amount),0) AS net_sales",
            'payments' => "SUM(CASE WHEN e.kind='paid' THEN e.amount ELSE 0 END) AS payments",
            'manual_sales' => 'COALESCE(SUM(e.amount),0) AS manual_collected',
        ];
        $spans = implode(' UNION ALL ', array_fill(0, count($starts), 'SELECT ? AS period_key, CAST(? AS UNSIGNED) AS starts_at'));
        $bindings = [];
        foreach ($starts as $label => $timestamp) {
            $bindings[] = (string) $label;
            $bindings[] = (int) $timestamp;
        }
        foreach ($fields as $tab => $select) {
            try {
                if ($tab === 'manual_sales' && !ManualSales::available($pdo)) {
                    continue;
                }
                [$source] = self::source($pdo, $tab, 'collected');
                $rows = self::rows($pdo, "SELECT p.period_key, $select FROM ($spans) p
                    LEFT JOIN ($source) e ON e.event_at >= p.starts_at AND e.event_at < ? GROUP BY p.period_key", [...$bindings, $until]);
                foreach ($rows as $row) {
                    $key = $row['period_key'];
                    unset($row['period_key']);
                    $summary[$key] = array_replace($summary[$key], $row);
                }
            } catch (Throwable $error) {
                error_log('[admin dashboard] ' . $tab . ' ' . $error::class . ' ' . $error->getCode());
            }
        }
        return $summary;
    }

    public static function downloadCsv(array $filter, array $report): never
    {
        $filename = 'faoxima-' . $filter['tab'] . '-' . $filter['from']->format('Y-m-d') . '.csv';
        $output = fopen('php://output', 'wb');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        fwrite($output, "\xef\xbb\xbf");
        fputcsv($output, ['گزارش', 'از تاریخ', 'تا تاریخ', 'عنوان', 'تعداد', 'مبلغ (تومان)'], ',', '"', '');
        $dates = [$filter['from']->format('Y-m-d'), $filter['to']->format('Y-m-d')];
        $line = static function (string $section, string $label, mixed $count, mixed $amount) use ($output, $dates): void {
            if (preg_match('/\A[\p{Z}\x00-\x20]*(?:[=+@-]|[\t\r\n])/u', $label)) {
                $label = "'" . $label;
            }
            fputcsv($output, [$section, ...$dates, $label, $count, $amount], ',', '"', '');
        };
        $line(self::TABS[$filter['tab']], $report['amountLabel'] ?: 'جمع', $report['all']['quantity'], $report['amountLabel'] === '' ? '' : $report['all']['net']);
        foreach ([['تفکیک گزارش', 'groups', 'label'], [$report['dimensionLabel'], 'details', 'dimension'],
            ['روند روزانه (گردش مبلغ)', 'trend', 'bucket']] as [$title, $key, $label]) {
            foreach ($report[$key] as $entry) {
                $line($title, $entry[$label] ?? 'ثبت‌نشده', $entry['quantity'], $report['amountLabel'] === '' ? '' : $entry['amount']);
            }
        }
        fclose($output);
        exit;
    }

    private static function rows(PDO $pdo, string $sql, array $params): array
    {
        $query = $pdo->prepare($sql);
        $query->execute($params);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function number(string $column): string
    {
        return "CASE WHEN $column REGEXP '^-?[0-9]{1,16}([.][0-9]{1,2})?$' THEN CAST($column AS DECIMAL(20,2)) ELSE 0 END";
    }

    private static function eventTime(string $column): string
    {
        return "CASE WHEN $column REGEXP '^[0-9]{9,10}$' THEN CAST($column AS UNSIGNED)
            WHEN $column REGEXP '^[0-9]{4}[-/][0-9]{2}[-/][0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'
            THEN UNIX_TIMESTAMP(REPLACE($column, '/', '-')) END";
    }

    private static function source(PDO $pdo, string $tab, string $manualView): array
    {
        if ($tab === 'manual_sales') {
            $view = self::MANUAL_VIEWS[$manualView] ?? self::MANUAL_VIEWS['booked'];
            $empty = "SELECT 0 AS event_at, NULL AS member_id, '' AS kind, '' AS dimension, 0 AS amount, '' AS reference WHERE 1=0";
            if (!ManualSales::available($pdo)) {
                return [$empty, [], $view, 'موقعیت'];
            }
            if ($manualView === 'collected') {
                return ["SELECT e.occurred_at AS event_at, m.customer_id AS member_id, e.action AS kind,
                    m.panel_name AS dimension, e.amount AS amount, e.id AS reference FROM admin_manual_sale_payment e
                    JOIN admin_manual_sale m ON m.id=e.sale_id WHERE m.state='delivered' AND e.amount<>0",
                    ['received' => 'دریافت وجه', 'reversed' => 'اصلاح دریافت'], $view, 'موقعیت'];
            }
            $unpaid = $manualView === 'unpaid' ? ' AND m.paid_at IS NULL' : '';
            return ["SELECT m.created_at AS event_at, m.customer_id AS member_id,
                CASE WHEN m.paid_at IS NULL THEN 'unpaid' ELSE 'paid' END AS kind,
                m.panel_name AS dimension, m.amount AS amount, m.id AS reference FROM admin_manual_sale m WHERE m.state='delivered' $unpaid",
                ['paid' => 'پرداخت‌شده', 'unpaid' => 'پرداخت‌نشده'], $view, 'موقعیت'];
        }
        if ($tab === 'sales') {
            $purchase = Statistics::rx_stats_sales_source($pdo);
            $saleTime = self::eventTime('s.time_sell');
            $extraTime = self::eventTime('o.time');
            $refundTime = self::eventTime('r.resolved_at');
            $invoiceReference = "CASE WHEN JSON_VALID(o.value) THEN JSON_UNQUOTE(JSON_EXTRACT(o.value, '$.invoice_id')) END";
            $sql = "SELECT $saleTime AS event_at, CONVERT(s.id_user USING utf8mb4) COLLATE utf8mb4_unicode_ci AS member_id, 'purchase' AS kind,
                    NULLIF(i.Service_location,'') AS dimension, " . self::number('s.price_product') . " AS amount, s.id_invoice AS reference
                FROM $purchase s LEFT JOIN invoice i
                    ON CONVERT(i.id_invoice USING utf8mb4) COLLATE utf8mb4_unicode_ci = s.id_invoice
                    AND BINARY i.id_invoice = BINARY s.id_invoice
                UNION ALL
                SELECT $extraTime, o.id_user, o.type, NULLIF(i.Service_location,''), " . self::number('o.price') . ", o.id
                FROM service_other o LEFT JOIN invoice i
                    ON i.id_invoice = CONVERT($invoiceReference USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    AND BINARY i.id_invoice = BINARY ($invoiceReference)
                WHERE (o.type = 'extend_user' AND o.status = 'paid') OR (o.type IN ('extra_user','extra_time_user') AND o.status IN ('done','paid'))
                UNION ALL
                SELECT $refundTime, r.id_user, 'refund', NULLIF(i.Service_location,''), -r.refund_amount, r.id_invoice
                FROM cancel_service r LEFT JOIN invoice i
                    ON i.id_invoice = CONVERT(r.id_invoice USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    AND BINARY i.id_invoice = BINARY r.id_invoice
                WHERE r.status = 'accept' AND r.refund_amount IS NOT NULL";
            return [$sql, self::SALE_LABELS, 'فروش خالص اشتراک', 'موقعیت فعلی اشتراک'];
        }
        if ($tab === 'payments') {
            $paid = Statistics::rx_stats_real_payment_predicate('p');
            $created = self::eventTime('p.time');
            $updated = self::eventTime('p.at_updated');
            return ["SELECT CASE WHEN p.payment_Status = 'paid' THEN COALESCE($updated, $created) ELSE $created END AS event_at,
                    CONVERT(p.id_user USING utf8mb4) COLLATE utf8mb4_unicode_ci AS member_id,
                    COALESCE(NULLIF(LOWER(p.payment_Status), ''),'unknown') AS kind,
                    NULLIF(p.Payment_Method,'') AS dimension, CASE WHEN $paid THEN " . self::number('p.price') . " ELSE 0 END AS amount, p.id AS reference
                FROM Payment_report p WHERE p.Payment_Method NOT IN ('add balance by admin','low balance by admin')",
                ['paid' => 'پرداخت‌شده', 'waiting' => 'در انتظار بررسی', 'unpaid' => 'پرداخت‌نشده',
                    'reject' => 'ردشده', 'processing' => 'در حال پردازش', 'unknown' => 'نامشخص', 'cancelled' => 'لغوشده'],
                'دریافت ثبت‌شده', 'روش پرداخت'];
        }
        if ($tab === 'wallet') {
            return ["SELECT UNIX_TIMESTAMP(w.created_at) AS event_at, w.id_user AS member_id,
                w.direction AS kind, NULLIF(w.category,'') AS dimension, CASE WHEN w.direction = 'debit' THEN -w.amount ELSE w.amount END AS amount, w.id AS reference
                FROM wallet_ledger w", ['credit' => 'افزایش موجودی', 'debit' => 'کاهش موجودی'], 'تغییر خالص موجودی', 'نوع گردش کیف پول'];
        }
        if ($tab === 'users') {
            return ["SELECT " . self::eventTime('u.register') . " AS event_at, u.id AS member_id,
                CASE WHEN u.agent IN ('n','n2') THEN u.agent ELSE 'f' END AS kind,
                CASE WHEN u.agent = 'n' THEN 'نماینده' WHEN u.agent = 'n2' THEN 'نمایندهٔ پیشرفته' ELSE 'مشتری' END AS dimension,
                0 AS amount, u.id AS reference FROM user u", self::ROLES, '', 'گروه کاربری فعلی'];
        }
        $channels = ActivityHistory::CHANNELS;
        $channelCases = '';
        foreach ($channels as $key => $label) {
            $channelCases .= ' WHEN ' . $pdo->quote($key) . ' THEN ' . $pdo->quote($label);
        }
        return ["SELECT occurred_at AS event_at, user_id AS member_id, actor_kind AS kind,
            CASE channel $channelCases ELSE 'نامشخص' END AS dimension, 0 AS amount, id AS reference FROM fx_activity",
            ActivityHistory::ACTORS, '', 'مسیر ثبت رویداد'];
    }
}
