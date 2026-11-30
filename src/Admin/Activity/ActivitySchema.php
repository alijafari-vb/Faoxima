<?php

declare(strict_types=1);

namespace Faoxima\Admin\Activity;

use PDO;
use RuntimeException;
use Throwable;

final class ActivitySchema
{
    private const LEGACY_WALLET_TRIGGER = 'fx_activity_wallet_ledger_i';
    private const WALLET_TRIGGER = 'fx_activity_wallet_ledger_i_v2';

    public static function install(PDO $pdo, bool $backfill = true): array
    {
        return self::withLock($pdo, static fn (): array => self::installSources($pdo, $backfill));
    }

    private static function installSources(PDO $pdo, bool $backfill): array
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS fx_activity (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(200) COLLATE utf8mb4_bin NOT NULL,
            related_user_id VARCHAR(200) COLLATE utf8mb4_bin NULL,
            invoice_id VARCHAR(200) COLLATE utf8mb4_bin NULL,
            occurred_at BIGINT UNSIGNED NULL,
            kind VARCHAR(40) NOT NULL,
            state VARCHAR(40) NULL,
            actor_kind VARCHAR(12) NOT NULL,
            actor_id VARCHAR(200) NULL,
            channel VARCHAR(20) NOT NULL,
            source_table VARCHAR(40) NOT NULL,
            source_id VARCHAR(200) COLLATE utf8mb4_bin NOT NULL,
            phase CHAR(1) NOT NULL,
            amount BIGINT NULL,
            details TEXT NULL,
            UNIQUE KEY fx_activity_baseline (source_table, source_id, baseline),
            INDEX fx_activity_user (user_id, occurred_at, id),
            INDEX fx_activity_related (related_user_id, occurred_at, id),
            INDEX fx_activity_invoice (invoice_id, occurred_at, id),
            INDEX fx_activity_source (source_table, source_id, phase),
            baseline TINYINT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $sources = ActivitySources::definitions($pdo);
        ActivityContext::install($pdo);
        $replacingWallet = self::triggerExists($pdo, self::LEGACY_WALLET_TRIGGER);
        $created = [];
        try {
            foreach ($sources as $table => $rules) {
                foreach ($rules as $phase => $events) {
                    $trigger = self::triggerName($table, $phase);
                    if (self::triggerExists($pdo, $trigger)) {
                        continue;
                    }
                    $verb = ['i' => 'INSERT', 'u' => 'UPDATE', 'd' => 'DELETE'][$phase];
                    $body = '';
                    foreach ($events as $event) {
                        $row = self::selection($table, $phase, $event);
                        $body .= 'IF ' . $row['where'] . ' THEN ' . self::insert() . ' VALUES (' . $row['values'] . '); END IF; ';
                    }
                    $order = '';
                    if ($trigger === self::WALLET_TRIGGER && $replacingWallet) {
                        // The legacy trigger writes first until it is removed. Keep one event per ledger row.
                        $body = "IF NOT EXISTS (SELECT 1 FROM fx_activity WHERE source_table = 'wallet_ledger'
                            AND source_id = CONVERT(NEW.id USING utf8mb4) COLLATE utf8mb4_bin AND phase = 'i')
                            THEN $body END IF;";
                        $order = ' FOLLOWS ' . self::LEGACY_WALLET_TRIGGER;
                    }
                    $pdo->exec("CREATE TRIGGER `$trigger` AFTER $verb ON `$table` FOR EACH ROW$order BEGIN $body END");
                    $created[] = $trigger;
                }
            }
        } catch (Throwable $error) {
            foreach ($created as $name) {
                $pdo->exec("DROP TRIGGER IF EXISTS `$name`");
            }
            throw $error;
        }
        if ($replacingWallet) {
            $pdo->exec('DROP TRIGGER ' . self::LEGACY_WALLET_TRIGGER);
        }
        $counts = [];
        if ($backfill) {
            foreach ($sources as $table => $rules) {
                foreach ($rules['i'] ?? [] as $event) {
                    if (isset($event['legacy_time'])) {
                        $counts[$table] = ($counts[$table] ?? 0) + self::backfill($pdo, $table, $event);
                    }
                }
            }
        }
        return $counts;
    }

    public static function stop(PDO $pdo): void
    {
        self::withLock($pdo, static function () use ($pdo): void {
            foreach (ActivitySources::TABLES as $table) {
                foreach (['i', 'u', 'd'] as $phase) {
                    $name = self::triggerName($table, $phase);
                    if (self::triggerExists($pdo, $name)) {
                        $pdo->exec("DROP TRIGGER `$name`");
                    }
                }
            }
            $pdo->exec('DROP TRIGGER IF EXISTS ' . self::LEGACY_WALLET_TRIGGER);
            $pdo->exec('DROP TRIGGER IF EXISTS ' . ActivityContext::TRIGGER);
            $pdo->exec('DROP TRIGGER IF EXISTS ' . ActivityContext::LEGACY_TRIGGER);
        });
    }

    private static function withLock(PDO $pdo, callable $operation): mixed
    {
        $lock = "CONCAT('fx.activity.', SHA1(DATABASE()))";
        if ((int) $pdo->query("SELECT GET_LOCK($lock, 5)")->fetchColumn() !== 1) {
            throw new RuntimeException('Another activity schema operation is in progress.');
        }
        try {
            return $operation();
        } finally {
            $pdo->query("SELECT RELEASE_LOCK($lock)")->closeCursor();
        }
    }

    private static function triggerName(string $source, string $phase): string
    {
        if ($source === 'wallet_ledger' && $phase === 'i') {
            return self::WALLET_TRIGGER;
        }
        return 'fx_activity_' . strtolower($source) . '_' . $phase;
    }

    private static function triggerExists(PDO $pdo, string $name): bool
    {
        $query = $pdo->prepare('SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?');
        $query->execute([$name]);
        return (bool) $query->fetchColumn();
    }

    private static function insert(): string
    {
        return 'INSERT INTO fx_activity (user_id, related_user_id, invoice_id, occurred_at, kind, state, actor_kind, actor_id,
            channel, source_table, source_id, phase, amount, details, baseline)';
    }

    private static function selection(string $table, string $phase, array $event, bool $legacy = false): array
    {
        $subject = $event['user'];
        $rowId = $event['id'] ?? ($phase === 'd' ? 'OLD.id' : 'NEW.id');
        $id = "LEFT(CAST($rowId AS CHAR), 200)";
        $actor = $event[$legacy ? 'legacy_actor' : 'actor'] ?? 'NULL';
        $origin = $event[$legacy ? 'legacy_role' : 'role'] ?? "'unknown'";
        if ($legacy) {
            $time = $event['legacy_time'];
            $channel = "'legacy'";
            $baseline = '1';
        } else {
            $time = 'UNIX_TIMESTAMP()';
            $actor = "CASE WHEN @fx_actor_kind IS NULL THEN $actor ELSE NULLIF(@fx_actor_id, '') END";
            $origin = "COALESCE(NULLIF(@fx_actor_kind, ''), $origin)";
            if (isset($event['system_when'])) {
                $actor = "CASE WHEN {$event['system_when']} THEN NULL ELSE $actor END";
                $origin = "CASE WHEN {$event['system_when']} THEN 'system' ELSE $origin END";
            }
            $channel = "COALESCE(NULLIF(@fx_actor_channel, ''), 'database')";
            $baseline = 'NULL';
        }
        $exprs = [
            "LEFT(CAST($subject AS CHAR), 200)", $event['related'] ?? 'NULL', $event['invoice'] ?? 'NULL',
            $time, $event['kind'], 'LEFT(LOWER(' . ($event['state'] ?? "'done'") . '), 40)',
            $origin, $actor, $channel, "'$table'", $id, $legacy ? "'b'" : "'$phase'",
            $event['amount'] ?? 'NULL', $event['details'] ?? 'NULL', $baseline,
        ];
        $where = "COALESCE($subject, '') <> '' AND (" . ($event['when'] ?? 'TRUE') . ')';
        $values = implode(', ', $exprs);
        if ($legacy) {
            $where = str_replace('NEW.', 'r.', $where);
            $values = str_replace('NEW.', 'r.', $values);
        }
        return ['values' => $values, 'where' => $where];
    }

    private static function backfill(PDO $pdo, string $table, array $event): int
    {
        $row = self::selection($table, 'i', $event, legacy: true);
        $key = $event['id'] ?? 'NEW.id';
        if (!preg_match('/^NEW\.([A-Za-z_]+)$/D', $key, $match)) {
            throw new RuntimeException('Invalid activity source key.');
        }
        $field = $match[1];
        // Walk the original primary keys in bounded batches, even on busy installations.
        $last = null;
        $added = 0;
        do {
            $boundary = $last === null ? '' : "WHERE r.`$field` > ?";
            $keys = $pdo->prepare("SELECT r.`$field` FROM `$table` r $boundary ORDER BY r.`$field` LIMIT 500");
            $keys->execute($last === null ? [] : [$last]);
            $ids = $keys->fetchAll(PDO::FETCH_COLUMN);
            if ($ids === []) {
                break;
            }
            $end = end($ids);
            $lower = $last === null ? '' : " AND r.`$field` > ?";
            $statement = $pdo->prepare(str_replace('INSERT INTO', 'INSERT IGNORE INTO', self::insert()) .
                " SELECT {$row['values']} FROM `$table` r
                WHERE r.`$field` <= ? $lower AND {$row['where']}
                AND NOT EXISTS (SELECT 1 FROM fx_activity a WHERE a.source_table = '$table'
                    AND a.source_id = CONVERT(r.`$field` USING utf8mb4) COLLATE utf8mb4_bin AND a.phase IN ('i', 'b'))");
            $statement->execute($last === null ? [$end] : [$end, $last]);
            $added += $statement->rowCount();
            $last = $end;
        } while (count($ids) === 500);
        return $added;
    }
}
