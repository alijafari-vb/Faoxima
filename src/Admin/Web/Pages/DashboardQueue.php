<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Payments\Receipts\ManualReview;
use PDO;
use PDOException;

final class DashboardQueue
{
    public static function items(PDO $pdo): array
    {
        $count = static function (string $sql) use ($pdo): ?int {
            try {
                return (int) $pdo->query($sql)->fetchColumn();
            } catch (PDOException $error) {
                error_log('[dashboard queue] ' . $error->getCode());
                return null;
            }
        };
        $receiptCount = $count("SELECT COUNT(*) FROM Payment_report WHERE payment_Status = 'waiting' AND " . ManualReview::receiptListScopeSql($pdo));
        $refundCount = $count("SELECT COUNT(*) FROM cancel_service WHERE status IN ('waiting','processing') AND request_kind = 'refund'");
        $legacyCount = $count("SELECT COUNT(*) FROM invoice i WHERE Status = 'nm_refund_pending' AND NOT EXISTS (
            SELECT 1 FROM cancel_service r WHERE BINARY r.id_invoice = BINARY i.id_invoice AND r.request_kind = 'national' AND r.status IN ('waiting','processing'))");
        $delivery = self::deliveryScope();
        $listed = [
            ['رسیدهای منتظر', 'receipt', 'receipts.php?status=waiting', $receiptCount],
            ['درخواست‌های استرداد', 'rotate-left', 'cancelService.php?type=refund&status=wait', $refundCount],
            ['تیکت‌های بی‌پاسخ', 'message', 'tickets.php?status=unanswered', $count('SELECT COUNT(*) FROM support_message WHERE id IN (' . TicketsRequestHelpers::LATEST . ') AND status ' . TicketsRequestHelpers::UNANSWERED)],
            ['پرداخت‌های معطل تحویل', 'cart-shopping', 'payment.php?delivery=open', $count("SELECT COUNT(*) FROM Payment_report WHERE $delivery")],
            ['عملیات اشتراک معلق', 'sliders', 'service.php?state=open', $count("SELECT COUNT(*) FROM service_other WHERE status IN ('pending','review','processing')")],
            ['اشتراک‌های ناموجود در پایش اخیر', 'server', 'subscriptions.php?observation=missing', $count('SELECT COUNT(*) FROM invoice WHERE ' . \Faoxima\Services\Subscriptions\ServiceSearch::ADMIN_STATUS . ' AND ' . SubscriptionsPage::observedMissingScope())],
            ['درخواست‌های نمایندگی', 'user-shield', 'agent_requests.php?status=waiting', $count("SELECT COUNT(*) FROM Requestagent WHERE status = 'waiting'")],
        ];
        $stockMode = $count("SELECT COUNT(*) FROM marzban_panel WHERE national_net_status IN ('on_national_net','on','active')");
        if ($stockMode > 0 || $legacyCount > 0) {
            $openNational = $count("SELECT COUNT(*) FROM cancel_service WHERE request_kind = 'national' AND status IN ('waiting','processing')");
            $listed[] = ['استرداد شبکهٔ ملی', 'rotate-left', 'cancelService.php?type=national&status=wait', $openNational === null || $legacyCount === null ? null : $openNational + $legacyCount];
        }
        if ($stockMode > 0) {
            $listed[] = ['موقعیت‌های بدون موجودی', 'package', 'stock.php', $count("SELECT COUNT(*) FROM marzban_panel p
                WHERE p.national_net_status IN ('on_national_net','on','active') AND NOT EXISTS (
                    SELECT 1 FROM nm_config_stock s WHERE s.status = 'active' AND (s.codepanel = 'auto' OR BINARY s.codepanel = BINARY COALESCE(NULLIF(p.stock_source_panel,''), p.code_panel)))")];
        }
        return $listed;
    }

    public static function deliveryScope(): string
    {
        return "Payment_report.payment_Status IN ('paid','processing','reconciling','manual_review')
            AND (EXISTS (SELECT 1 FROM payment_fulfillment pf WHERE pf.payment_report_id = Payment_report.id
                AND pf.operation_type IN ('getconfigafterpay','getextenduser','getextravolumeuser','getextratimeuser')
                AND pf.state IN ('claimed','applying','reconciling','manual_review','failed'))
                OR (Payment_report.payment_Status = 'paid' AND Payment_report.id_invoice LIKE 'getconfigafterpay|%'
                    AND EXISTS (SELECT 1 FROM invoice i
                        WHERE i.username = CONVERT(SUBSTRING(Payment_report.id_invoice, CHAR_LENGTH('getconfigafterpay|') + 1) USING utf8mb4) COLLATE utf8mb4_unicode_ci
                        AND BINARY i.username = BINARY SUBSTRING(Payment_report.id_invoice, CHAR_LENGTH('getconfigafterpay|') + 1)
                        AND BINARY i.id_user = BINARY Payment_report.id_user AND i.Status IN ('unpaid','pending'))))";
    }
}
