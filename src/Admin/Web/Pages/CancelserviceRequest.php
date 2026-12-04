<?php

namespace Faoxima\Admin\Web\Pages;

use PDO;

final class CancelserviceRequest
{
    public static function handle(
        &$df,
        &$flash,
        PDO $pdo,
        &$reqDateKeep,
        &$reqFilterActive,
        &$reqFilterCriteria,
        &$reqFilterDeletable,
        &$reqFilterNote,
        &$reqFilterParams,
        &$reqPage,
        &$reqPages,
        &$reqQ,
        &$reqStatus,
        &$reqStatusActive,
        &$reqStatusOptions,
        &$reqTotal,
        &$reqType,
        &$result,
        &$rows
    ) {
        $result = \Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo);
        \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
        $flash = ['ok' => '', 'err' => ''];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (isset($_POST['delete_request']) || ($_POST['action'] ?? '') === 'bulk_delete')) {
            $requestedTokens = $_POST['ids'] ?? [];
            if (isset($_POST['delete_request'])) {
                $requestedTokens = [$_POST['delete_request']];
            }
            $requestedTokens = is_array($requestedTokens) ? $requestedTokens : [];
            $deletedCount = CancelserviceRequestHelpers::fx_req_delete_tokens($pdo, $requestedTokens);
            \Faoxima\Admin\Web\Support\BulkDelete::fx_bulk_delete_redirect('cancelService.php', count($requestedTokens), $deletedCount);
        }

        $reqQ = \Faoxima\Admin\Web\Support\SearchFilter::fx_search_current();
        $reqType = is_string($_GET['type'] ?? null) && isset(FinancialRequestIndex::TYPES[$_GET['type']]) ? $_GET['type'] : '';
        $df = \Faoxima\Admin\Web\Support\DateFilter::fx_date_filter_resolve();
        $reqStatusOptions = [
            'wait'   => 'در انتظار',
            'ok'     => 'تاییدشده',
            'reject' => 'ردشده',
            'expire' => 'منقضی',
            'other'  => 'سایر',
        ];
        $reqStatus = \Faoxima\Admin\Web\Support\StatusFilter::fx_status_filter_current();
        $reqStatusActive = isset($reqStatusOptions[$reqStatus]);
        if (!$reqStatusActive) $reqStatus = '';
        $reqFilterActive = $reqQ !== '' || $df['active'] || $reqStatusActive || $reqType !== '';
        $reqDateKeep = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_date_params('', $df['active']);
        $reqFilterParams = ['q' => $reqQ, 'status' => $reqStatus, 'type' => $reqType] + $reqDateKeep;
        $reqFilterCriteria = \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_criteria($reqStatusOptions[$reqStatus] ?? '', $df, $reqQ);
        if ($reqType !== '') $reqFilterCriteria['نوع درخواست'] = FinancialRequestIndex::TYPES[$reqType];
        $deleteFilter = $reqFilterActive && \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_requested();
        $index = FinancialRequestIndex::page($pdo, $reqQ, $reqType, $reqStatus, $df, (int)($_GET['p'] ?? 1), $deleteFilter);
        if ($index['missing']) {
            $flash['err'] = 'اطلاعات این بخش‌ها در دسترس نیست · ' . implode('، ', $index['missing']);
        }
        if ($deleteFilter && !$index['missing']) {
            $deleted = 0;
            foreach (array_chunk($index['tokens'], 500) as $chunk) {
                $deleted += CancelserviceRequestHelpers::fx_req_delete_tokens($pdo, $chunk);
            }
            \Faoxima\Admin\Web\Support\BulkDelete::fx_filter_delete_redirect('cancelService.php', $reqFilterParams, $index['total'], $deleted);
        }
        $reqPage = $index['page'];
        $reqPages = $index['pages'];
        $reqTotal = $index['total'];
        $reqFilterDeletable = $index['missing'] ? 0 : $index['deletable'];
        $reqFilterNote = 'فقط پرداخت‌های ردشده یا منقضی و استردادهای بسته قابل حذف هستند.';
        $rows = [];
        $load = static function (string $source, string $table, string $column) use ($pdo, $index): array {
            $ids = array_column(array_filter($index['references'], static fn ($row) => $row['src'] === $source), 'ref');
            if (!$ids) return [];
            $slots = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT * FROM $table WHERE $column IN ($slots)");
            $stmt->execute($ids);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };

        // 1) Payment_report — admin-actionable money requests (bank receipts, wallet charges, crypto, gateway)
        foreach ($load('pr', 'Payment_report', 'id') as $r) {
            $method = (string)($r['Payment_Method'] ?? '');
            // skip purely automatic/empty rows with no actionable method
            [$stLabel, $stClass, $stKey] = \Faoxima\Admin\Web\Pages\CancelserviceRequestHelpers::fx_req_status($r['payment_Status'] ?? '');
            $src = (string)($r['source'] ?? '');
            $purpose = \Faoxima\Admin\Web\Pages\CancelserviceRequestHelpers::fx_purpose($r['id_order'] ?? '');
            if ($purpose === '') $purpose = \Faoxima\Admin\Web\Pages\CancelserviceRequestHelpers::fx_purpose($r['id_invoice'] ?? '');
            $svcUser = \Faoxima\Admin\Web\Pages\CancelserviceRequestHelpers::fx_invoice_username($r['id_invoice'] ?? '');
            $details = [];
            if ($method !== '') $details[] = 'روش: ' . \Faoxima\Admin\Web\Pages\CancelserviceRequestHelpers::fx_method_label($method);
            if ($purpose !== '') $details[] = $purpose;
            if ($svcUser !== '') $details[] = 'سرویس: ' . $svcUser;
            if ($stKey === 'reject' && !empty($r['dec_not_confirmed'])) $details[] = (string)$r['dec_not_confirmed'];
            $rows['pr:' . $r['id']] = [
                'manual_receipt' => strtolower(trim($method)) === 'cart to cart',
                'order'   => (string)($r['id_order'] ?? ''),
                'idlabel' => (string)($r['id_order'] ?: $r['id']),
                'type'    => \Faoxima\Admin\Web\Pages\CancelserviceRequestHelpers::fx_req_type($r['id_order'] ?? '', $method),
                'source'  => ($src === 'miniapp') ? 'مینی‌اپ' : 'ربات',
                'user'    => (string)($r['id_user'] ?? ''),
                'details' => implode(' — ', $details),
                'amount'  => (int)($r['price'] ?? 0),
                'date'    => (string)($r['time'] ?? ''),
                'stLabel' => $stLabel, 'stClass' => $stClass, 'stKey' => $stKey,
                'pk'      => 'pr:' . (int)($r['id'] ?? 0),
                'fdok'    => in_array(strtolower((string)($r['payment_Status'] ?? '')), ['reject', 'rejected', 'expire', 'expired'], true),
            ];
        }

        // 2) cancel_service — service cancel requests
        foreach ($load('cs', 'cancel_service', 'id') as $r) {
            [$stLabel, $stClass, $stKey] = \Faoxima\Admin\Web\Pages\CancelserviceRequestHelpers::fx_req_status($r['status'] ?? '');
            $closed = in_array($r['status'], ['accept', 'reject'], true);
            $order = !empty($r['id_invoice']) ? ' · شماره سفارش ' . $r['id_invoice'] : '';
            $rows['cs:' . $r['id']] = [
                'review'  => !empty($r['id_invoice']) ? (int)$r['id'] : null,
                'idlabel' => 'C' . (int)($r['id'] ?? 0),
                'type'    => FinancialRequestIndex::TYPES[$r['request_kind'] ?? 'refund'] ?? 'بازگشت وجه اشتراک',
                'source'  => 'فاکسیما',
                'user'    => (string)($r['id_user'] ?? ''),
                'details' => 'نام اشتراک: ' . (string)($r['username'] ?? '') . $order . (trim((string)($r['description'] ?? '')) !== '' ? ' — ' . (string)$r['description'] : ''),
                'amount'  => isset($r['refund_amount']) ? (int)$r['refund_amount'] : null,
                'date'    => !empty($r['requested_at']) ? date('Y/m/d H:i:s', (int)$r['requested_at']) : (!empty($r['resolved_at']) ? date('Y/m/d H:i:s', (int)$r['resolved_at']) : ''),
                'stLabel' => $stLabel, 'stClass' => $stClass, 'stKey' => $stKey,
                'pk'      => 'cs:' . (int)($r['id'] ?? 0),
                'fdok'    => $closed,
            ];
        }

        // 3) national-net refund requests (invoice waiting for admin approval)
        foreach ($load('nm', 'invoice', 'id_invoice') as $r) {
            $refundTs = \Faoxima\Admin\Web\Pages\CancelserviceRequestHelpers::fx_req_ts($r['time_sell'] ?? '');
            $rows['nm:' . $r['id_invoice']] = [
                'national_order' => $r['id_invoice'],
                'idlabel' => (string)($r['id_invoice'] ?? ''),
                'type'    => 'بازگشت وجه (نت ملی)',
                'source'  => 'ربات',
                'user'    => (string)($r['id_user'] ?? ''),
                'details' => 'نام اشتراک: ' . (string)($r['username'] ?? '') . ' — ' . (string)($r['name_product'] ?? ''),
                'amount'  => (int)($r['price_product'] ?? 0),
                'date'    => $refundTs > 0 ? date('Y/m/d H:i:s', $refundTs) : '',
                'stLabel' => 'در انتظار', 'stClass' => 'badge-warning', 'stKey' => 'wait',
                'pk'      => '',
            ];
        }

        $ordered = [];
        foreach ($index['references'] as $ref) {
            $key = $ref['src'] . ':' . $ref['ref'];
            if (!isset($rows[$key])) continue;
            $row = $rows[$key];
            $row['kind'] = $ref['kind'];
            if ($row['kind'] === 'forapp') $row['type'] = FinancialRequestIndex::TYPES['forapp'];
            $ordered[] = $row;
        }
        $rows = $ordered;
        return true;
    }
}
