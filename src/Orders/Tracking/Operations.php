<?php

declare(strict_types=1);

namespace Faoxima\Orders\Tracking;

use Faoxima\Services\Subscriptions\ServiceSearch;
use PDO;

final class Operations
{
    public static function normalize(string $reference): ?string
    {
        $reference = ServiceSearch::asciiDigits(trim($reference));
        return preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $reference) ? $reference : null;
    }

    public static function find(PDO $pdo, string $owner, string $reference): ?array
    {
        if (preg_match('/^FX([MT])-([1-9][0-9]{0,9})$/iD', $reference, $operation)) {
            $move = strtoupper($operation[1]) === 'M';
            $stmt = $pdo->prepare('SELECT status, price, value FROM service_other WHERE id = ? AND id_user = ? AND type = ?');
            $stmt->execute([$operation[2], $owner, $move ? 'change_location' : 'transfertouser']);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $meta = json_decode((string) $row['value'], true);
            return [
                'reference' => strtoupper($reference),
                'kind' => $move ? 'relocation' : 'transfer',
                'state' => match ($row['status']) {
                    'done' => 'completed', 'failed' => 'refunded', 'review' => 'review', default => 'processing',
                },
                'amount' => (int) $row['price'],
                'invoice_id' => $meta['invoice_id'] ?? null,
            ];
        }
        $stmt = $pdo->prepare("SELECT id_order, amount, balance_after, direction FROM wallet_ledger
            WHERE id_user = ? AND BINARY id_order = ? AND category IN ('transfer_out', 'transfer_in', 'admin_credit', 'admin_debit')
            ORDER BY id DESC LIMIT 1");
        $stmt->execute([$owner, $reference]);
        if ($entry = $stmt->fetch(PDO::FETCH_ASSOC)) {
            return ['reference' => $entry['id_order'], 'kind' => 'wallet', 'state' => 'completed',
                'amount' => (int) $entry['amount'], 'direction' => $entry['direction'], 'balance_after' => (int) $entry['balance_after']];
        }

        $stmt = $pdo->prepare("SELECT p.id_order, p.price, p.payment_Status, p.direct_payment_done, p.id_invoice, f.state AS delivery
            FROM Payment_report p LEFT JOIN payment_fulfillment f ON f.id_order = p.id_order
            WHERE p.id_user = ? AND BINARY p.id_order = ? ORDER BY p.id ASC LIMIT 1");
        $stmt->execute([$owner, $reference]);
        if ($payment = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $state = match (strtolower((string) $payment['payment_Status'])) {
                'paid' => (int) $payment['direct_payment_done'] === 1 || $payment['delivery'] === 'completed' ? 'completed' : 'paid',
                'manual_review', 'waiting' => 'review',
                'cancel', 'cancelled', 'reject', 'expire', 'expired', 'failed' => 'closed',
                'refunded' => 'refunded',
                'processing', 'reconciling' => 'processing',
                default => 'awaiting_payment',
            };
            if ($payment['delivery'] === 'manual_review') {
                $state = 'review';
            }
            return ['reference' => $payment['id_order'], 'kind' => 'payment', 'state' => $state,
                'amount' => (int) $payment['price']];
        }

        $stmt = $pdo->prepare('SELECT id_invoice, Status, price_product FROM invoice WHERE id_user = ? AND BINARY id_invoice = ?');
        $stmt->execute([$owner, $reference]);
        if ($invoice = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $refund = $pdo->prepare("SELECT status FROM cancel_service WHERE id_user = ? AND BINARY id_invoice = ?
                ORDER BY id DESC LIMIT 1");
            $refund->execute([$owner, $invoice['id_invoice']]);
            $refundStatus = $refund->fetchColumn();
            return ['reference' => $invoice['id_invoice'], 'kind' => 'subscription',
                'state' => match (true) {
                    in_array($refundStatus, ['waiting', 'processing'], true) => 'review',
                    in_array($refundStatus, ['approved', 'accept', 'refunded'], true) => 'refunded',
                    $invoice['Status'] === 'unpaid' => 'awaiting_payment',
                    $invoice['Status'] === 'send_on_hold' || $invoice['Status'] === 'on_hold' => 'awaiting_connection',
                    default => 'recorded',
                },
                'amount' => (int) $invoice['price_product'], 'invoice_id' => $invoice['id_invoice']];
        }
        return null;
    }

    public static function label(string $state): string
    {
        return match ($state) {
            'paid' => 'پرداخت ثبت شد',
            'completed' => 'عملیات تکمیل شد',
            'review' => 'در انتظار بررسی',
            'processing' => 'در حال پردازش',
            'awaiting_payment' => 'در انتظار پرداخت',
            'awaiting_connection' => 'در انتظار اولین اتصال',
            'refunded' => 'بازگشت وجه ثبت شد',
            'closed' => 'درخواست بسته شد',
            default => 'در سوابق ثبت شده است',
        };
    }
}
