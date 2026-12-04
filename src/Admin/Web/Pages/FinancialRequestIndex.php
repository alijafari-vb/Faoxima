<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Payments\Receipts\ManualReview;
use PDO;

final class FinancialRequestIndex
{
    public const TYPES = [
        'payment' => 'سایر پرداخت‌ها', 'receipt' => 'رسید بانکی', 'forapp' => 'تطبیق فوراپ',
        'crypto' => 'ارز دیجیتال', 'refund' => 'استرداد اشتراک', 'national' => 'استرداد شبکهٔ ملی',
    ];

    /** Read small, stable references first. Fetch the details only for the visible page. */
    public static function page(PDO $pdo, string $query, string $type, string $status, array $dates, int $page, bool $collectDeletes = false): array
    {
        $branches = $params = [];
        $schema = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('Payment_report','cancel_service','invoice')")->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN);
        $missing = [];
        $has = static function (string $table, string $label) use ($schema, &$missing): bool {
            if (isset($schema[$table])) return true;
            $missing[] = $label;
            return false;
        };
        $search = static function (array $columns) use ($query, &$params): string {
            if ($query === '') return '';
            foreach ($columns as $_) $params[] = '%' . $query . '%';
            return ' AND (' . implode(' OR ', array_map(static fn ($c) => "$c LIKE ?", $columns)) . ')';
        };
        $time = static fn ($column) => "CASE WHEN $column REGEXP '^[0-9]{1,10}$' THEN CAST($column AS UNSIGNED)
            WHEN $column REGEXP '^[0-9]{4}[-/][0-9]{2}[-/][0-9]{2}' THEN UNIX_TIMESTAMP(REPLACE($column, '/', '-')) END";
        $key = static fn ($col) => "CONVERT($col USING utf8mb4) COLLATE utf8mb4_unicode_ci";
        if (!in_array($type, ['refund', 'national'], true) && $has('Payment_report', 'پرداخت‌ها')) {
            $forapp = ManualReview::forappScopeSql($pdo);
            $paymentType = "CASE WHEN $forapp THEN 'forapp' WHEN Payment_Method IN ('cart to cart','carttocart_pv') THEN 'receipt'
                WHEN LOWER(Payment_Method) IN ('plisio','nowpayment','digitaltron','arze digital offline','tron','usdt-bep20') THEN 'crypto' ELSE 'payment' END";
            $branches[] = "SELECT 'pr' src, " . $key('id') . " ref, id sequence_no, $paymentType kind, " . $time('time') . " stamp,
                " . $key('LOWER(TRIM(payment_Status))') . " raw_status, LOWER(payment_Status) IN ('reject','rejected','expire','expired') removable
                FROM Payment_report WHERE 1=1" . $search(['id','id_user','id_order','id_invoice']);
        }
        if (in_array($type, ['', 'refund', 'national'], true) && $has('cancel_service', 'استرداد اشتراک')) {
            $resolved = in_array('resolved_at', $schema['cancel_service'], true) ? $time('resolved_at') : 'NULL';
            $hasKind = in_array('request_kind', $schema['cancel_service'], true);
            $kind = $hasKind ? $key('request_kind') : "'refund'";
            $stamp = in_array('requested_at', $schema['cancel_service'], true) ? "COALESCE(requested_at, $resolved)" : $resolved;
            $columns = ['id','id_user','username'];
            if (in_array('id_invoice', $schema['cancel_service'], true)) $columns[] = 'id_invoice';
            $branches[] = "SELECT 'cs' src, " . $key('id') . " ref, id sequence_no, $kind kind, $stamp stamp,
                " . $key('LOWER(TRIM(status))') . " raw_status, status IN ('accept','reject') removable
                FROM cancel_service WHERE 1=1" . $search($columns);
        }
        if (($type === '' || $type === 'national') && $has('invoice', 'استرداد شبکهٔ ملی')) {
            $unclaimed = !empty($hasKind) ? " AND NOT EXISTS (SELECT 1 FROM cancel_service c
                WHERE c.id_invoice = invoice.id_invoice AND BINARY c.id_invoice = BINARY invoice.id_invoice
                AND c.request_kind = 'national' AND c.status IN ('waiting','processing'))" : '';
            $branches[] = "SELECT 'nm' src, " . $key('id_invoice') . " ref, 0 sequence_no, 'national' kind, " . $time('time_sell') . " stamp,
                'waiting' raw_status, 0 removable FROM invoice WHERE Status = 'nm_refund_pending'$unclaimed" . $search(['id_user','username','id_invoice']);
        }
        if (!$branches) {
            return ['references' => [], 'page' => 1, 'pages' => 1, 'total' => 0, 'deletable' => 0, 'tokens' => [], 'missing' => $missing];
        }
        $from = ' FROM (' . implode(' UNION ALL ', $branches) . ') records WHERE 1=1';
        if ($type !== '') {
            $from .= ' AND kind = ?';
            $params[] = $type;
        }
        if ($status !== '') {
            $from .= " AND CASE WHEN raw_status IN ('unpaid','pending','processing','reconciling','manual_review','manualpending') OR raw_status LIKE '%wait%' OR raw_status LIKE '%در انتظار%' THEN 'wait'
                WHEN raw_status IN ('accept','paid','success') OR raw_status LIKE '%تایید%' OR raw_status LIKE '%موفق%' THEN 'ok'
                WHEN raw_status IN ('reject','rejected','cancelled') OR raw_status LIKE '%رد%' OR raw_status LIKE '%لغو%' THEN 'reject'
                WHEN raw_status IN ('expire','expired') OR raw_status LIKE '%منقضی%' THEN 'expire' ELSE 'other' END = ?";
            $params[] = $status;
        }
        if ($dates['active']) {
            $from .= ' AND stamp BETWEEN ? AND ?';
            array_push($params, $dates['from'], $dates['to']);
        }
        $count = $pdo->prepare('SELECT COUNT(*), COALESCE(SUM(removable),0)' . $from);
        $count->execute($params);
        [$total, $deletable] = array_map('intval', $count->fetch(PDO::FETCH_NUM));
        $pages = max(1, (int) ceil($total / 5));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * 5;
        $list = $pdo->prepare('SELECT src, ref, kind, stamp' . $from . " ORDER BY stamp DESC, src DESC, sequence_no DESC, ref DESC LIMIT 5 OFFSET $offset");
        $list->execute($params);
        $references = $list->fetchAll(PDO::FETCH_ASSOC);
        $tokens = [];
        if ($collectDeletes && $deletable) {
            $ids = $pdo->prepare("SELECT CONCAT(src, ':', ref)" . $from . ' AND removable = 1');
            $ids->execute($params);
            $tokens = $ids->fetchAll(PDO::FETCH_COLUMN);
        }
        return compact('references','page','pages','total','deletable','tokens','missing');
    }
}
