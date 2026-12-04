<?php

namespace Faoxima\Orders\Pricing;

use InvalidArgumentException;
use PDO;
use PDOException;

final class PlanPrices
{
    public const GROUPS = ['f' => 'مشتری', 'n' => 'نماینده', 'n2' => 'نمایندهٔ پیشرفته'];
    public const ROLES = ['n' => 'نماینده', 'n2' => 'نمایندهٔ پیشرفته'];

    public static function audience(mixed $value): array
    {
        if (is_string($value)) {
            $value = strtolower(trim($value));
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : preg_split('/[,|]/', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $codes = [];
        foreach ($value as $code) {
            if (is_string($code)) {
                $codes[] = strtolower(trim($code));
            }
        }
        if (in_array('all', $codes, true) || in_array('allusers', $codes, true)) {
            return array_keys(self::GROUPS);
        }
        return array_values(array_intersect(array_keys(self::GROUPS), $codes));
    }

    public static function audienceFromForm(mixed $value): string
    {
        $roles = self::audience($value);
        if ($roles === []) {
            throw new InvalidArgumentException('حداقل یک گروه خریدار برای محصول انتخاب کنید.');
        }
        return count($roles) === count(self::GROUPS) ? 'all' : implode(',', $roles);
    }

    public static function baseFromForm(mixed $value): string
    {
        if (!is_scalar($value) || !preg_match('/^\d{1,10}$/D', (string) $value) || (float) $value > 2147483647) {
            throw new InvalidArgumentException('قیمت پایه را به تومان و به‌صورت عدد وارد کنید.');
        }
        return (string) $value;
    }

    public static function overrides(array $product): array
    {
        $prices = json_decode((string) ($product['role_prices'] ?? ''), true);
        return is_array($prices) ? array_intersect_key($prices, self::ROLES) : [];
    }

    public static function forRole(array $product, ?string $role)
    {
        $price = self::overrides($product)[$role ?? ''] ?? null;
        return is_numeric($price) && $price >= 0 ? $price : ($product['price_product'] ?? 0);
    }

    public static function fromForm(array $post): ?string
    {
        $fields = $post['role_price'] ?? [];
        if (!is_array($fields)) {
            throw new InvalidArgumentException('قیمت گروه کاربری نامعتبر است.');
        }
        $prices = [];
        foreach (self::ROLES as $role => $label) {
            $raw = $fields[$role] ?? '';
            $price = is_scalar($raw) ? trim((string) $raw) : '#';
            if ($price === '') {
                continue;
            }
            if (!preg_match('/^\d{1,10}$/D', $price) || (float) $price > 2147483647) {
                throw new InvalidArgumentException("قیمت $label نامعتبر است.");
            }
            $prices[$role] = $price;
        }
        return $prices === [] ? null : json_encode($prices, JSON_THROW_ON_ERROR);
    }

    public static function ensureColumn(PDO $pdo): void
    {
        if ($pdo->query("SHOW COLUMNS FROM product LIKE 'role_prices'")->fetchColumn() !== false) {
            return;
        }
        try {
            $pdo->exec('ALTER TABLE product ADD role_prices TEXT NULL');
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1060) {
                throw $error;
            }
        }
    }
}
