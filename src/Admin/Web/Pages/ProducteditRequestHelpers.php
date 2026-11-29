<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Core\Database\SelectCache;
use Faoxima\Orders\Pricing\PlanPrices;
use PDO;
use Throwable;

final class ProducteditRequestHelpers
{
    public static function fx_product_edit_normalize_list(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($value): string => htmlspecialchars(trim((string) $value), ENT_QUOTES, 'UTF-8'),
            $values
        ), static fn (string $value): bool => $value !== '')));
    }

    public static function fx_product_edit_limit($value): ?string
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';
        return ctype_digit($raw) && (int) $raw <= 50 ? (string) (int) $raw : null;
    }

    public static function fx_product_edit_save(PDO $pdo, $product, string $id_product, array $post): array
    {
        try {
            $base = PlanPrices::baseFromForm($post['price_product'] ?? null);
            $rolePrices = array_key_exists('role_price', $post) ? PlanPrices::fromForm($post) : ($product['role_prices'] ?? null);
            $agent = PlanPrices::audienceFromForm($post['purchase_groups'] ?? $post['agent'] ?? null);
        } catch (\InvalidArgumentException $error) {
            return [true, $error->getMessage()];
        }

        $field = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';
        $name = $field('name_product');
        $volume = $field('Volume_constraint');
        $time = $field('Service_time');
        if (trim($name) === '') {
            return [true, 'نام محصول را وارد کنید.'];
        }
        if (!is_numeric($volume) || $volume < 0 || !is_finite((float) $volume)) {
            return [true, 'حجم محصول باید صفر یا بیشتر باشد.'];
        }
        if (!is_numeric($time) || $time < 0 || !is_finite((float) $time)) {
            return [true, 'زمان محصول باید صفر یا بیشتر باشد.'];
        }
        $ip = self::fx_product_edit_limit($post['ip_limit'] ?? '0');
        $hwid = self::fx_product_edit_limit($post['hwid_limit'] ?? '0');
        $symbolic = self::fx_product_edit_limit($post['symbolic_limit_users'] ?? '0');
        if ($ip === null || $hwid === null || $symbolic === null) {
            return [true, 'محدودیت IP، دستگاه و تعداد کاربر نمایشی باید عددی بین ۰ تا ۵۰ باشد.'];
        }

        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $name = $name === $product['name_product'] ? $name : $escape($name);
        $note = $field('note');
        $note = $note === $product['note'] ? $note : $escape($note);
        $categories = self::fx_product_edit_normalize_list(array_merge(explode(',', $field('category_csv')), [$field('category_new')]));
        $locations = self::fx_product_edit_normalize_list(explode(',', $field('Location_csv')));
        if (in_array('/all', $locations, true)) {
            $locations = ['/all'];
        }

        PlanPrices::ensureColumn($pdo);
        $pdo->beginTransaction();
        try {
            if ($name !== $product['name_product']) {
                $duplicate = $pdo->prepare('SELECT 1 FROM product WHERE name_product = ? AND id <> ? LIMIT 1 FOR UPDATE');
                $duplicate->execute([$name, $id_product]);
                if ($duplicate->fetchColumn() !== false) {
                    $pdo->rollBack();
                    return [true, 'نام محصول تکراری است.'];
                }
            }
            $update = $pdo->prepare('UPDATE product SET name_product = ?, price_product = ?, role_prices = ?, agent = ?,
                Volume_constraint = ?, Service_time = ?, category = ?, Location = ?, note = ?, ip_limit = ?, hwid_limit = ?,
                symbolic_limit_users = ?, symbolic_limit_enabled = ? WHERE id = ?');
            $update->execute([
                $name, $base, $rolePrices, $agent, $volume, $time, implode(',', $categories), implode(',', $locations), $note,
                $ip, $hwid, $symbolic, !empty($post['symbolic_limit_enabled']) && (int) $symbolic > 0 ? '1' : '0', $id_product,
            ]);
            $category = $pdo->prepare('INSERT IGNORE INTO category (remark) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM category WHERE remark = ?)');
            foreach ($categories as $value) {
                $category->execute([$value, $value]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        SelectCache::clearSelectCache('product');
        return [false, ''];
    }
}
