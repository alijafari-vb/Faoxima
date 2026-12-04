<?php

declare(strict_types=1);

namespace Faoxima\Admin\Activity;

use Faoxima\Services\Subscriptions\ServiceSearch;
use PDO;

final class ActivityContext
{
    public const TRIGGER = 'fx_activity_capture_subject_v2';
    public const LEGACY_TRIGGER = 'fx_activity_capture_subject';

    public static function install(PDO $pdo): void
    {
        $columns = $pdo->query('SHOW COLUMNS FROM fx_activity')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('subject_checked', $columns, true)) {
            $pdo->exec("ALTER TABLE fx_activity
                ADD COLUMN subject_checked TINYINT NOT NULL DEFAULT 0,
                ADD COLUMN subject_invoice VARCHAR(200) COLLATE utf8mb4_bin NULL,
                ADD COLUMN subject_context TEXT NULL,
                ADD INDEX fx_activity_subject (subject_invoice, occurred_at, id)");
        }
        $triggers = $pdo->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
            AND EVENT_OBJECT_TABLE = 'fx_activity'")->fetchAll(PDO::FETCH_COLUMN);
        $replacing = in_array(self::LEGACY_TRIGGER, $triggers, true);
        if (!in_array(self::TRIGGER, $triggers, true)) {
            $resolved = self::reference($pdo, 'NEW');
            $snapshot = "SELECT JSON_OBJECT('username', i.username, 'panel', i.Service_location, 'panel_user_id', CASE
                WHEN JSON_VALID(i.user_info) THEN CASE
                    WHEN JSON_UNQUOTE(JSON_EXTRACT(i.user_info, '$.username')) IS NULL
                        OR BINARY JSON_UNQUOTE(JSON_EXTRACT(i.user_info, '$.username')) = BINARY i.username
                    THEN JSON_UNQUOTE(JSON_EXTRACT(i.user_info, '$.panel_user_id')) END END)
                FROM invoice i WHERE i.id_invoice = CONVERT(NEW.subject_invoice USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    AND BINARY i.id_invoice = BINARY NEW.subject_invoice LIMIT 1";
            $order = $replacing ? ' FOLLOWS ' . self::LEGACY_TRIGGER : '';
            $pdo->exec('CREATE TRIGGER ' . self::TRIGGER . " BEFORE INSERT ON fx_activity FOR EACH ROW$order BEGIN
                SET NEW.subject_invoice = $resolved, NEW.subject_checked = 1;
                IF NEW.channel <> 'legacy' AND NEW.subject_invoice IS NOT NULL THEN
                    SET NEW.subject_context = ($snapshot);
                END IF;
            END");
        }
        if ($replacing) {
            $pdo->exec('DROP TRIGGER ' . self::LEGACY_TRIGGER);
        }

        // Resolve ambiguous references from the first release without rewriting the original audit rows.
        $resolved = self::reference($pdo, 'a');
        $last = 0;
        do {
            $batch = $pdo->prepare("SELECT id FROM fx_activity WHERE id > ? AND subject_checked = 0
                AND source_table IN ('checkout_order', 'wallet_ledger') ORDER BY id LIMIT 500");
            $batch->execute([$last]);
            $ids = $batch->fetchAll(PDO::FETCH_COLUMN);
            if ($ids === []) {
                break;
            }
            $upper = end($ids);
            $update = $pdo->prepare("UPDATE fx_activity a SET a.subject_invoice = $resolved, a.subject_checked = 1
                WHERE a.id > ? AND a.id <= ? AND a.subject_checked = 0 AND a.source_table IN ('checkout_order', 'wallet_ledger')");
            $update->execute([$last, $upper]);
            $last = $upper;
        } while (count($ids) === 500);
    }

    private static function reference(PDO $pdo, string $row): string
    {
        $hasCheckout = $pdo->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'checkout_order' AND COLUMN_NAME = 'meta'")->fetchColumn();
        $sourceId = self::numericKey("$row.source_id");
        $checkout = $hasCheckout ? "(SELECT " . self::json('c.meta', 'invoice_id') . "
            FROM checkout_order c WHERE c.id = $sourceId AND BINARY c.id_user = BINARY $row.user_id)" : 'NULL';
        $operation = self::operation('s');
        $walletRef = self::numericKey('w.ref_id');
        $wallet = "(SELECT CASE
            WHEN w.ref_table = 'invoice' THEN w.ref_id
            WHEN w.ref_table = 'service_other' THEN
                (SELECT $operation FROM service_other s WHERE s.id = $walletRef AND BINARY s.id_user = BINARY w.id_user)
            END FROM wallet_ledger w WHERE w.id = $sourceId AND BINARY w.id_user = BINARY $row.user_id)";
        return "CASE WHEN $row.source_table = 'checkout_order' THEN " . self::orderId($checkout) . "
            WHEN $row.source_table = 'wallet_ledger' THEN " . self::orderId($wallet) . " ELSE $row.invoice_id END";
    }

    private static function orderId(string $value): string
    {
        return "CASE WHEN LENGTH($value) BETWEEN 1 AND 200 AND $value REGEXP '^[A-Za-z0-9_-]+$'
            AND $value NOT IN ('none', '0') THEN $value END";
    }

    private static function numericKey(string $value): string
    {
        return "CAST(CASE WHEN $value REGEXP '^[0-9]{1,19}$' THEN $value END AS UNSIGNED)";
    }

    private static function operation(string $row): string
    {
        return 'COALESCE(' . self::json("$row.value", 'invoice_id') . ', ' . self::json("$row.value", 'ledger_invoice') . ', '
            . self::json("$row.output", 'invoice_id') . ')';
    }

    private static function json(string $field, string $key): string
    {
        return "CASE WHEN JSON_VALID($field) THEN CASE WHEN JSON_TYPE(JSON_EXTRACT($field, '$.$key')) IN ('INTEGER','STRING')
            THEN JSON_UNQUOTE(JSON_EXTRACT($field, '$.$key')) END END";
    }

    /** Fill current labels separately from the identity captured with a historical event. */
    public static function attach(PDO $pdo, array &$items): void
    {
        $ids = array_values(array_unique(array_filter(array_column($items, 'invoice_id'), static fn ($id) => $id !== null && $id !== '')));
        if ($ids === []) {
            return;
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $query = $pdo->prepare("SELECT id_invoice, username, Service_location, user_info FROM invoice WHERE id_invoice IN ($marks)");
        $query->execute($ids);
        $current = array_column($query->fetchAll(PDO::FETCH_ASSOC), null, 'id_invoice');
        foreach ($items as &$item) {
            $id = $item['invoice_id'];
            if ($id === null || $id === '') {
                continue;
            }
            $stored = json_decode((string) ($item['subject_context'] ?? ''), true);
            $details = json_decode((string) ($item['details'] ?? ''), true);
            $invoice = $current[$id] ?? null;
            $item['subscription'] = [
                'username' => $stored['username'] ?? $details['username'] ?? null,
                'panel' => $stored['panel'] ?? $details['panel'] ?? null,
                'panel_user_id' => ServiceSearch::numericId($stored['panel_user_id'] ?? null),
                'current_username' => $invoice['username'] ?? null,
                'current_panel' => $invoice['Service_location'] ?? null,
                'current_panel_user_id' => $invoice === null ? null : ServiceSearch::cachedPanelUserId($invoice),
            ];
        }
        unset($item);
    }
}
