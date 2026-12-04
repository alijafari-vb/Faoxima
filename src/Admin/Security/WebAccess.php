<?php

declare(strict_types=1);

namespace Faoxima\Admin\Security;

use PDO;

final class WebAccess
{
    public static function findByUsername(PDO $pdo, string $username): array|false
    {
        $stmt = $pdo->prepare("SELECT * FROM admin WHERE username = :username LIMIT 2");
        $stmt->bindValue(':username', $username, PDO::PARAM_STR);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 ? $rows[0] : false;
    }

    public static function generatedUsername(PDO $pdo, string $adminId): string
    {
        $base = 'admin-' . (ctype_digit($adminId) && strlen($adminId) <= 25 ? $adminId : substr(hash('sha256', $adminId), 0, 24));
        $candidate = $base;
        $query = $pdo->prepare('SELECT 1 FROM admin WHERE username = ? AND id_admin <> ? LIMIT 1');
        while (true) {
            $query->execute([$candidate, $adminId]);
            if ($query->fetchColumn() === false) {
                return $candidate;
            }
            $query->closeCursor();
            $candidate = $base . '-' . bin2hex(random_bytes(5));
        }
    }

    public static function migrateCredentials(PDO $pdo): void
    {
        $duplicates = $pdo->query("SELECT username FROM admin WHERE username IS NOT NULL AND username <> '' GROUP BY username HAVING COUNT(*) > 1")
            ->fetchAll(PDO::FETCH_COLUMN);
        $find = $pdo->prepare('SELECT id_admin FROM admin WHERE username = ? ORDER BY id_admin');
        $rename = $pdo->prepare('UPDATE admin SET username = ? WHERE id_admin = ? AND username = ?');
        foreach ($duplicates as $duplicate) {
            $find->execute([$duplicate]);
            foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $rename->execute([self::generatedUsername($pdo, (string) $id), $id, $duplicate]);
            }
        }
        $legacy = $pdo->query("SELECT id_admin, password, password_hash FROM admin WHERE password IS NOT NULL AND password <> ''")
            ->fetchAll(PDO::FETCH_ASSOC);
        $save = $pdo->prepare("UPDATE admin SET password_hash = ?, password = '' WHERE id_admin = ? AND BINARY password = ? AND BINARY password_hash <=> ?");
        foreach ($legacy as $row) {
            $hash = $row['password_hash'] ?: password_hash($row['password'], PASSWORD_DEFAULT);
            $save->execute([$hash, $row['id_admin'], $row['password'], $row['password_hash']]);
        }
    }

    public static function allowsIp(mixed $raw, string $currentIp, callable $decode): bool
    {
        if ($raw === null || $raw === '') {
            return true;
        }
        $entries = is_array($raw) ? $raw : ($decode((string) $raw) ?? [(string) $raw]);
        $binaryIp = filter_var($currentIp, FILTER_VALIDATE_IP) ? inet_pton($currentIp) : false;
        foreach ($entries as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $value = trim($entry);
            if (in_array(strtolower($value), ['*', 'all', 'unlimited'], true)
                || ($binaryIp !== false && filter_var($value, FILTER_VALIDATE_IP) && $binaryIp === inet_pton($value))) {
                return true;
            }
        }
        return false;
    }

    public static function allowsRole(array $admin, array $roles, int|string|null $installationOwner = null): bool
    {
        $rule = strtolower(trim((string) ($admin['rule'] ?? '')));
        if ($rule === '') {
            $ownerId = trim((string) $installationOwner);
            if ($ownerId === '' || !ctype_digit($ownerId) || (string) ($admin['id_admin'] ?? '') !== $ownerId) {
                return false;
            }
            $rule = 'administrator';
        }
        foreach ($roles as $role) {
            if ($rule === strtolower(trim((string) $role))) {
                return true;
            }
        }
        return false;
    }
}
