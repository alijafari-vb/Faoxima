<?php

namespace Faoxima\Admin\Web\Pages;

use PDO;

final class ShopsettingsRequestHelpers
{
    public static function revision(array $groups, array $rows): string
    {
        $values = [];
        foreach ($groups as $group) {
            foreach ($group['fields'] as $field) {
                $values[$field['name']] = $rows[$field['name']] ?? null;
            }
        }
        return hash('sha256', serialize($values));
    }

    public static function fx_shop_save_settings(PDO $pdo, array $groups, array $post): int
    {
        $pdo->beginTransaction();
        try {
            $fields = array_merge(...array_column(array_values($groups), 'fields'));
            $keys = array_column($fields, 'name');
            $slots = implode(',', array_fill(0, count($keys), '?'));
            $lock = $pdo->prepare("SELECT Namevalue, value FROM shopSetting WHERE Namevalue IN ($slots) ORDER BY Namevalue FOR UPDATE");
            $lock->execute($keys);
            $current = $lock->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!is_string($post['revision'] ?? null) || !hash_equals(self::revision($groups, $current), $post['revision'])) {
                throw new \DomainException('تنظیمات تغییر کرده است. مقادیر تازه را بررسی کنید و دوباره ذخیره کنید.');
            }
            $write = $pdo->prepare('INSERT INTO shopSetting (Namevalue, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
            $saved = 0;
            foreach ($fields as $field) {
                $key = $field['name'];
                $value = $field['type'] === 'toggle' ? (isset($post['f_' . $key]) ? $field['on'] : $field['off']) : ($post['f_' . $key] ?? null);
                if (!is_string($value) || ($current[$key] ?? null) === $value) continue;
                $write->execute([$key, $value]);
                $saved++;
            }
            $pdo->commit();
            return $saved;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public static function faoxima_shop_is_on($cur, $on, $off) {
    if ((string)$cur === (string)$on)  return true;
    if ((string)$cur === (string)$off) return false;
    return in_array(strtolower(trim((string)$cur)), ['1','on','true','yes'], true);
}
}
