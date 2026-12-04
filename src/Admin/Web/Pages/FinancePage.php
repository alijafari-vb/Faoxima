<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\PanelConfirmation;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;
use PDOException;

final class FinancePage
{
    public static function cards(PDO $pdo): array
    {
        return $pdo->query('SELECT c.id, c.cardnumber, c.namecard, c.is_active,
            (SELECT COUNT(*) FROM card_whitelist w WHERE w.card_id = c.id) AS allowed_users
            FROM card_number c ORDER BY c.is_active DESC, c.created_at ASC, c.id ASC')->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function findCard(PDO $pdo, string $id): ?array
    {
        $statement = $pdo->prepare('SELECT id, cardnumber, namecard, is_active FROM card_number WHERE id = ? FOR UPDATE');
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function cardRevision(?array $card, string $sessionKey): string
    {
        return PanelSettings::revision(array_intersect_key($card ?? [], array_flip(['id', 'cardnumber', 'namecard', 'is_active'])), $sessionKey);
    }

    public static function saveCard(PDO $pdo, array $input, array $admin, string $sessionKey): string
    {
        $rawId = $input['card_id'] ?? '';
        $id = $rawId === '' ? '' : ServiceSearch::numericId($rawId);
        $name = is_string($input['holder'] ?? null) ? trim($input['holder']) : '';
        $active = $input['active'] ?? null;
        if ($id === null || !in_array($active, ['0','1'], true) || !is_string($input['revision'] ?? null)) {
            throw new InvalidArgumentException('فرم کارت معتبر نیست.');
        }

        return Store::tx($pdo, static function () use ($pdo, $input, $admin, $sessionKey, $id, $name, $active): string {
            PanelConfirmation::requireCurrent($pdo, $admin);
            $old = $id === '' ? null : self::findCard($pdo, $id);
            if (($id !== '' && $old === null) || !hash_equals(self::cardRevision($old, $sessionKey), $input['revision'])) {
                throw new InvalidArgumentException('اطلاعات کارت تغییر کرده است. صفحه را تازه‌سازی کنید.');
            }
            if ($name !== ($old['namecard'] ?? null)
                && ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 160 || preg_match('/[<>&[:cntrl:]]/u', $name))) {
                throw new InvalidArgumentException('نام دارنده یا بانک باید بین ۱ تا ۱۶۰ نویسه باشد.');
            }
            if ($old === null) {
                $number = is_string($input['number'] ?? null)
                    ? preg_replace('/[\s\-]+/u', '', ServiceSearch::asciiDigits(trim($input['number']))) : '';
                if (!is_string($number) || !preg_match('/\A[0-9]{16,20}\z/', $number)) {
                    throw new InvalidArgumentException('شمارهٔ کارت باید ۱۶ تا ۲۰ رقم داشته باشد.');
                }
                $duplicate = $pdo->prepare('SELECT 1 FROM card_number WHERE cardnumber = ?');
                $duplicate->execute([$number]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new InvalidArgumentException('این شمارهٔ کارت قبلاً ثبت شده است.');
                }
                try {
                    $pdo->prepare('INSERT INTO card_number (cardnumber, namecard, is_active, is_visible, created_at) VALUES (?, ?, ?, 1, ?)')
                        ->execute([$number, $name, $active, time()]);
                } catch (PDOException $error) {
                    if (($error->errorInfo[1] ?? null) === 1062) {
                        throw new InvalidArgumentException('این شمارهٔ کارت قبلاً ثبت شده است.', 0, $error);
                    }
                    throw $error;
                }
                $id = $pdo->lastInsertId();
            } else {
                $pdo->prepare('UPDATE card_number SET namecard = ?, is_active = ? WHERE id = ?')->execute([$name, $active, $id]);
                $number = $old['cardnumber'];
            }
            $audit = [];
            if ($old === null) {
                $audit['card'] = ['label' => 'کارت دریافت وجه', 'before' => null, 'after' => self::mask($number)];
            }
            if ($name !== ($old['namecard'] ?? null)) {
                $audit['holder'] = ['label' => 'دارندهٔ کارت', 'before' => $old['namecard'] ?? null, 'after' => $name];
            }
            $before = $old === null ? null : ((int) $old['is_active'] === 1 ? 'فعال' : 'غیرفعال');
            $after = $active === '1' ? 'فعال' : 'غیرفعال';
            if ($before !== $after) {
                $audit['active'] = ['label' => 'وضعیت کارت', 'before' => $before, 'after' => $after];
            }
            if ($audit !== []) {
                ActivityHistory::recordAdminSettings($pdo, (string) $admin['id_admin'], 'payment_card:' . $id, $audit);
            }
            return $id;
        });
    }

    public static function mask(string $number): string
    {
        return '•••• ' . substr($number, -4);
    }
}
