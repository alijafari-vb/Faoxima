<?php

declare(strict_types=1);

namespace Faoxima\Wallet\Balance;

use Faoxima\Core\Database\SelectCache;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;
use PDOException;

final class ResellerCredit
{
    public const LEVELS = ['n' => 'نمایندهٔ عادی', 'n2' => 'نمایندهٔ پیشرفته'];
    public const SETTINGS = ['n' => 'reseller_debt_n', 'n2' => 'reseller_debt_n2'];
    private const DEFAULTS = ['n' => '0', 'n2' => 'unlimited'];

    public static function settings(PDO $pdo): array
    {
        try {
            return $pdo->query("SELECT Namevalue, value FROM shopSetting
                WHERE Namevalue IN ('reseller_debt_n', 'reseller_debt_n2')")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') {
                throw $error;
            }
            return [];
        }
    }

    public static function defaults(array $settings): array
    {
        $limits = self::DEFAULTS;
        foreach (self::SETTINGS as $role => $key) {
            if (isset($settings[$key])) {
                $limits[$role] = $settings[$key];
            }
        }
        return $limits;
    }

    public static function override(array $user): string
    {
        $value = (string) ($user['maxbuyagent'] ?? '');
        return $value === '' || preg_match('/^0+$/D', $value) ? 'inherit' : $value;
    }

    public static function limit(array $user, array $defaults): string
    {
        $role = $user['agent'] ?? '';
        if (!isset(self::LEVELS[$role])) {
            return '0';
        }
        $override = self::override($user);
        return $override === 'inherit' ? $defaults[$role] : $override;
    }

    public static function amount(string $input): string
    {
        $value = ServiceSearch::asciiDigits(trim($input));
        if (!preg_match('/^[0-9]{1,10}$/D', $value) || (int) $value > 2147483647) {
            throw new InvalidArgumentException('سقف را به‌صورت عدد صحیح از صفر تا ۲٬۱۴۷٬۴۸۳٬۶۴۷ تومان وارد کنید.');
        }
        return (string) (int) $value;
    }

    public static function label(string $limit): string
    {
        if ($limit === 'unlimited') {
            return 'نامحدود';
        }
        return ctype_digit($limit) && (float) $limit > 0
            ? number_format((int) $limit) . ' تومان' : 'بدون اعتبار بدهی';
    }

    public static function updateUser(PDO $pdo, string $id, string $mode, string $amount): void
    {
        $value = match ($mode) {
            'inherit' => '0',
            'unlimited' => 'unlimited',
            'fixed' => self::amount($amount),
            default => throw new InvalidArgumentException('روش تعیین سقف معتبر نیست.'),
        };
        if ($mode === 'fixed' && $value === '0') {
            $value = 'off';
        }
        $update = $pdo->prepare("UPDATE user SET maxbuyagent = ? WHERE id = ? AND agent IN ('n','n2')");
        $update->execute([$value, $id]);
        if ($update->rowCount() === 0) {
            $exists = $pdo->prepare("SELECT 1 FROM user WHERE id = ? AND agent IN ('n','n2')");
            $exists->execute([$id]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('این حساب در حال حاضر نماینده نیست.');
            }
        }
        SelectCache::clearSelectCacheRow('user', 'id', $id);
    }

    /**
     * Match limit() inside UPDATE against the current role and user override.
     * The role defaults are passed as one snapshot from shopSetting.
     */
    public static function debitGuard(PDO $pdo, float $amount): array
    {
        $limits = self::defaults(self::settings($pdo));
        $guard = "(Balance >= :m OR (BINARY agent IN ('n','n2') AND
            CASE
                WHEN maxbuyagent IS NULL OR maxbuyagent = '' OR maxbuyagent REGEXP '^0+$' THEN
                    CASE BINARY agent WHEN 'n' THEN :role_n = 1 OR Balance + :cap_n >= :price_n
                        ELSE :role_n2 = 1 OR Balance + :cap_n2 >= :price_n2 END
                WHEN BINARY maxbuyagent = 'unlimited' THEN 1
                WHEN maxbuyagent REGEXP '^[0-9]+$' THEN Balance + (maxbuyagent + 0.0E0) >= :override_price
                ELSE 0
            END))";
        return [$guard, [
            ':m' => $amount, ':override_price' => $amount,
            ':role_n' => (int) ($limits['n'] === 'unlimited'), ':cap_n' => (int) $limits['n'], ':price_n' => $amount,
            ':role_n2' => (int) ($limits['n2'] === 'unlimited'), ':cap_n2' => (int) $limits['n2'], ':price_n2' => $amount,
        ]];
    }
}
