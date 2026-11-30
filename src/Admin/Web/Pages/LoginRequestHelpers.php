<?php

namespace Faoxima\Admin\Web\Pages;

use PDO;

final class LoginRequestHelpers
{
    public static function fx_login_verify_password(PDO $pdo, $result, string $password): bool
    {
        if (!$result) {
            password_verify($password, '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
            return false;
        }

        $storedHash = (string) ($result['password_hash'] ?? '');
        if ($storedHash !== '') {
            if (!password_verify($password, $storedHash)) {
                return false;
            }
            if (password_needs_rehash($storedHash, PASSWORD_DEFAULT)) {
                $rehash = $pdo->prepare('UPDATE admin SET password_hash = ? WHERE id_admin = ? AND BINARY password_hash = ?');
                $rehash->execute([password_hash($password, PASSWORD_DEFAULT), $result['id_admin'], $storedHash]);
            }
            return true;
        }

        if ($password === '' || !hash_equals((string) ($result['password'] ?? ''), $password)) {
            return false;
        }
        $migrate = $pdo->prepare("UPDATE admin SET password_hash = ?, password = '' WHERE id_admin = ?
            AND (password_hash IS NULL OR password_hash = '') AND BINARY password = ?");
        $migrate->execute([password_hash($password, PASSWORD_DEFAULT), $result['id_admin'], $password]);
        return $migrate->rowCount() === 1;
    }
}
