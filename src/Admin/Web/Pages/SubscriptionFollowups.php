<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Payments\Fulfillment\Store;
use PDO;
use PDOException;

final class SubscriptionFollowups
{
    public const NOTE_LENGTH = 800;
    private const PAGE_SIZE = 15;
    public const STATE_SQL = '(SELECT n.followup FROM admin_subscription_notes n
        WHERE n.invoice_id = BINARY invoice.id_invoice AND n.owner_id = COALESCE(BINARY invoice.id_user, \'\')
        AND n.followup IS NOT NULL ORDER BY n.id DESC LIMIT 1)';

    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS admin_subscription_notes (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            invoice_id VARBINARY(800) NOT NULL,
            owner_id VARBINARY(800) NOT NULL,
            actor_id VARCHAR(500) NOT NULL,
            request_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            body VARCHAR(800) NOT NULL,
            followup TINYINT UNSIGNED NULL,
            created_at BIGINT UNSIGNED NOT NULL,
            UNIQUE KEY admin_subscription_note_request (request_id),
            KEY admin_subscription_note_invoice (invoice_id, owner_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public static function available(PDO $pdo): bool
    {
        try {
            $pdo->query('SELECT 1 FROM admin_subscription_notes LIMIT 0');
            return true;
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') {
                throw $error;
            }
            return false;
        }
    }

    public static function latestState(PDO $pdo, array $invoice): ?array
    {
        $query = $pdo->prepare('SELECT id, followup, actor_id, created_at FROM admin_subscription_notes
            WHERE invoice_id = ? AND owner_id = ? AND followup IS NOT NULL ORDER BY id DESC LIMIT 1');
        $query->execute([(string) $invoice['id_invoice'], (string) $invoice['id_user']]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function notes(PDO $pdo, array $invoice, string $before): array
    {
        $query = $pdo->prepare('SELECT id, body, actor_id, created_at, followup FROM admin_subscription_notes
            WHERE invoice_id = ? AND owner_id = ?' . ($before === '' ? '' : ' AND id < ?')
            . ' ORDER BY id DESC LIMIT ' . (self::PAGE_SIZE + 1));
        $params = [(string) $invoice['id_invoice'], (string) $invoice['id_user']];
        if ($before !== '') {
            $params[] = $before;
        }
        $query->execute($params);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $older = count($rows) > self::PAGE_SIZE;
        if ($older) {
            array_pop($rows);
        }
        return ['rows' => $rows, 'older' => $older ? (string) $rows[self::PAGE_SIZE - 1]['id'] : ''];
    }

    public static function record(PDO $pdo, array $invoice, string $actor, string $request, string $body,
        ?int $followup = null, string $expected = ''): array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/', $request)) {
            return ['error' => 'فرم معتبر نیست. صفحه را دوباره باز کنید.'];
        }
        if (!mb_check_encoding($body, 'UTF-8') || mb_strlen($body, 'UTF-8') > self::NOTE_LENGTH
            || ($followup === null && trim($body) === '')) {
            return ['error' => 'یادداشت باید بین ۱ تا ۸۰۰ نویسه باشد.'];
        }
        if ($followup !== null && (!in_array($followup, [0, 1], true) || !preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/', $expected))) {
            return ['error' => 'وضعیت پیگیری معتبر نیست. صفحه را دوباره باز کنید.'];
        }
        $invoiceId = (string) $invoice['id_invoice'];
        $owner = (string) $invoice['id_user'];
        $success = ['success' => match ($followup) {
            1 => 'اشتراک به فهرست پیگیری اضافه شد.',
            0 => 'پیگیری اشتراک بسته شد.',
            default => 'یادداشت داخلی ثبت شد.',
        }];

        return Store::tx($pdo, static function (PDO $pdo) use ($invoiceId, $owner, $actor, $request, $body, $followup, $expected, $success): array {
            $currentInvoice = SubscriptionsPage::find($pdo, $invoiceId, lock: true);
            if ($currentInvoice === null || (string) $currentInvoice['id_user'] !== $owner) {
                return ['error' => 'اشتراک یا مالک آن تغییر کرده است. صفحه را دوباره باز کنید.'];
            }
            $previous = $pdo->prepare('SELECT invoice_id, owner_id, actor_id, body, followup FROM admin_subscription_notes WHERE request_id = ?');
            $previous->execute([$request]);
            if ($entry = $previous->fetch(PDO::FETCH_ASSOC)) {
                $previousState = $entry['followup'] === null ? null : (int) $entry['followup'];
                return $entry['invoice_id'] === $invoiceId && $entry['owner_id'] === $owner && $entry['actor_id'] === $actor
                    && $entry['body'] === $body && $previousState === $followup
                    ? $success : ['error' => 'این فرم قبلاً ارسال شده است. صفحه را دوباره باز کنید.'];
            }
            if ($followup !== null) {
                $latest = self::latestState($pdo, $currentInvoice);
                if ((string) ($latest['id'] ?? '0') !== $expected || (int) ($latest['followup'] ?? 0) === $followup) {
                    return ['error' => 'وضعیت پیگیری تغییر کرده است. وضعیت فعلی را دوباره بررسی کنید.'];
                }
            }
            $insert = $pdo->prepare('INSERT INTO admin_subscription_notes (invoice_id, owner_id, actor_id, request_id, body, followup, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?)');
            $insert->execute([$invoiceId, $owner, $actor, $request, $body, $followup, time()]);
            return $success;
        });
    }
}
