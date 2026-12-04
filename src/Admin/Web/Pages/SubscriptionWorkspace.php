<?php
declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use PDO;
use Faoxima\Services\Subscriptions\ServiceSearch;

final class SubscriptionWorkspace
{
    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_subscription_notes (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, scope CHAR(64) CHARACTER SET ascii NOT NULL,
            actor VARCHAR(64) NOT NULL, note VARCHAR(1000) NOT NULL, created_at BIGINT UNSIGNED NOT NULL,
            INDEX(scope, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_subscription_samples (
            scope CHAR(64) CHARACTER SET ascii NOT NULL, bucket BIGINT UNSIGNED NOT NULL,
            checked_at BIGINT UNSIGNED NOT NULL, used_bytes BIGINT UNSIGNED NOT NULL, limit_bytes BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY(scope, bucket)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function scope(array $invoice): string
    {
        return hash('sha256', json_encode(array_map('strval', [
            $invoice['id_invoice'], $invoice['id_user'], $invoice['Service_location'], $invoice['username'],
        ]), JSON_THROW_ON_ERROR));
    }

    public static function validNote(string $note): bool
    {
        return preg_match('~^.{1,1000}$~usD', $note) === 1
            && !preg_match('~://|www\\.|\\b(?:[a-z0-9-]+\\.)+[a-z]{2,}/~i', $note);
    }

    public static function addNote(PDO $pdo, array $invoice, string $actor, string $note): bool
    {
        if (!self::validNote($note)) return false;
        $pdo->prepare('INSERT INTO admin_subscription_notes(scope,actor,note,created_at) VALUES (?,?,?,?)')
            ->execute([self::scope($invoice), $actor, $note, time()]);
        return true;
    }

    public static function notes(PDO $pdo, array $invoice): array
    {
        $stmt = $pdo->prepare('SELECT actor,note,created_at FROM admin_subscription_notes WHERE scope=? ORDER BY id DESC LIMIT 50');
        $stmt->execute([self::scope($invoice)]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function verifiedIdentity(array $invoice, array $snapshot): bool
    {
        if (($snapshot['state'] ?? '') !== 'live') return false;
        $cached = ServiceSearch::cachedPanelUserId($invoice);
        return $cached === null || $cached === ($snapshot['panel_user_id'] ?? null);
    }

    public static function record(PDO $pdo, array $invoice, array $snapshot): void
    {
        if (!self::verifiedIdentity($invoice, $snapshot)
            || !is_numeric($snapshot['used_traffic'] ?? null) || !is_numeric($snapshot['data_limit'] ?? null)
            || $snapshot['used_traffic'] < 0 || $snapshot['data_limit'] < 0) return;
        $at = (int) ($snapshot['checked_at'] ?? time());
        $scope = self::scope($invoice);
        $bucket = intdiv($at, 21600);
        $stmt = $pdo->prepare('INSERT INTO admin_subscription_samples(scope,bucket,checked_at,used_bytes,limit_bytes)
            VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE
            used_bytes=IF(VALUES(checked_at)>=checked_at,VALUES(used_bytes),used_bytes),
            limit_bytes=IF(VALUES(checked_at)>=checked_at,VALUES(limit_bytes),limit_bytes),
            checked_at=GREATEST(checked_at,VALUES(checked_at))');
        $stmt->execute([$scope,$bucket,$at,(int)$snapshot['used_traffic'],(int)$snapshot['data_limit']]);
        $pdo->prepare('DELETE FROM admin_subscription_samples WHERE scope=? AND bucket<?')->execute([$scope,$bucket-360]);
    }

    public static function samples(PDO $pdo, array $invoice): array
    {
        $stmt = $pdo->prepare('SELECT checked_at,used_bytes,limit_bytes FROM admin_subscription_samples WHERE scope=? AND bucket>=? ORDER BY bucket ASC');
        $stmt->execute([self::scope($invoice),intdiv(time(),21600)-120]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
