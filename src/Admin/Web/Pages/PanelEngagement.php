<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Telegram\ChannelNavigation;
use Faoxima\Admin\Web\Support\PanelConfirmation;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;

final class PanelEngagement
{
    private const TABLES = [
        'channels' => ['channels', 'remark', 'link', 'linkjoin'],
        'departments' => ['departman', 'name_departman', 'idsupport', 'NULL'],
    ];

    public static function rows(PDO $pdo, string $section, bool $lock = false): array
    {
        [$table, $title, $target, $invite] = self::TABLES[$section];
        return $pdo->query("SELECT id, $title AS title, $target AS target, $invite AS invite FROM $table ORDER BY id"
            . ($lock ? ' FOR UPDATE' : ''))->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function save(PDO $pdo, string $section, array $input, array $admin, string $key, string $botId): void
    {
        $rawId = $input['id'] ?? '';
        $id = $rawId === '' ? '' : ServiceSearch::numericId($rawId);
        $action = $input['action'] ?? null;
        if ($id === null || !in_array($action, ['save', 'remove'], true) || ($action === 'remove' && $id === '')
            || !is_string($input['revision'] ?? null)) {
            throw new InvalidArgumentException('درخواست معتبر نیست.');
        }

        $existing = array_column(self::rows($pdo, $section), null, 'id');
        $old = $existing[$id] ?? null;
        self::checkRevision($input['revision'], $key, $id, $old);
        $next = $action === 'remove' ? null : self::validate($pdo, $section, $input, $old, $botId);
        Store::tx($pdo, static function () use ($pdo, $section, $admin, $key, $id, $input, $next): void {
            PanelConfirmation::requireCurrent($pdo, $admin);
            $rows = array_column(self::rows($pdo, $section, true), null, 'id');
            $old = $rows[$id] ?? null;
            self::checkRevision($input['revision'], $key, $id, $old);
            [$table, $title, $target, $invite] = self::TABLES[$section];
            $isChannel = $section === 'channels';
            $unique = $isChannel ? $target : $title;
            $value = $isChannel ? 'target' : 'title';
            if ($next === null) {
                if (!$isChannel && count($rows) < 2) {
                    throw new InvalidArgumentException('برای دریافت تیکت، دست‌کم یک بخش پشتیبانی لازم است.');
                }
                $pdo->prepare("DELETE FROM $table WHERE id = ?")->execute([$id]);
            } else {
                $duplicate = $pdo->prepare("SELECT 1 FROM $table WHERE $unique = ? AND id <> ? LIMIT 1");
                $duplicate->execute([$next[$value], $id === '' ? '0' : $id]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new InvalidArgumentException('این مورد قبلاً ثبت شده است.');
                }
                $values = [$next['title'], $next['target']];
                if ($isChannel) {
                    $values[] = $next['invite'];
                }
                if ($old === null) {
                    $cols = $isChannel ? "$title, $target, $invite" : "$title, $target";
                    $params = $isChannel ? '?, ?, ?' : '?, ?';
                    $pdo->prepare("INSERT INTO $table ($cols) VALUES ($params)")->execute($values);
                    $id = $pdo->lastInsertId();
                } else {
                    $assignments = $isChannel ? "$title = ?, $target = ?, $invite = ?" : "$title = ?, $target = ?";
                    $pdo->prepare("UPDATE $table SET $assignments WHERE id = ?")->execute([...$values, $id]);
                }
            }
            $audit = [];
            foreach (['title' => 'عنوان', 'target' => $isChannel ? 'شناسهٔ کانال' : 'شناسهٔ مسئول'] as $field => $label) {
                if (($old[$field] ?? null) !== ($next[$field] ?? null)) {
                    $audit[$field] = ['label' => $label, 'before' => $old[$field] ?? null, 'after' => $next[$field] ?? null];
                }
            }
            if ($isChannel && ($old['invite'] ?? null) !== ($next['invite'] ?? null)) {
                $audit['invite'] = ['label' => 'لینک دعوت', 'updated' => true];
            }
            if ($audit !== []) {
                ActivityHistory::recordAdminSettings($pdo, (string) $admin['id_admin'], $section . ':' . $id, $audit);
            }
        });
        try {
            SelectCache::clearSelectCache(self::TABLES[$section][0]);
            SelectCache::faoxima_bust_bot_selectcache(self::TABLES[$section][0]);
        } catch (\Throwable $exception) {
            error_log('[panel engagement cache] ' . $exception::class);
        }
    }

    public static function revision(?array $row, string $key): string
    {
        return PanelSettings::revision($row ?? [], $key);
    }

    private static function checkRevision(string $revision, string $key, string $id, ?array $old): void
    {
        if (($id !== '' && $old === null) || !hash_equals(self::revision($old, $key), $revision)) {
            throw new InvalidArgumentException('مورد انتخاب‌شده تغییر کرده است. صفحه را تازه‌سازی کنید.');
        }
    }

    private static function validate(PDO $pdo, string $section, array $input, ?array $old, string $botId): array
    {
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $target = is_string($input['target'] ?? null) ? trim($input['target']) : '';
        if ($title === '' || !mb_check_encoding($title, 'UTF-8') || mb_strlen($title) > 160 || preg_match('/[<>\x00-\x1f]/u', $title)) {
            throw new InvalidArgumentException('عنوان باید بین ۱ تا ۱۶۰ نویسه باشد.');
        }
        if ($section === 'departments') {
            $target = ServiceSearch::numericId($target);
            if ($target === null) {
                throw new InvalidArgumentException('شناسهٔ عددی مسئول پشتیبانی معتبر نیست.');
            }
            if ($target !== ($old['target'] ?? null)) {
                $known = $pdo->prepare("SELECT 1 FROM admin WHERE id_admin = ? LIMIT 1");
                $known->execute([$target]);
                if ($known->fetchColumn() === false) {
                    throw new InvalidArgumentException('مسئول را از میان حساب‌های مدیریتی ثبت‌شده انتخاب کنید.');
                }
            }
            return ['title' => $title, 'target' => $target, 'invite' => null];
        }

        $target = strlen($target) <= 180 ? ChannelNavigation::rx_normalize_channel_chat_id(ServiceSearch::asciiDigits($target)) : '';
        if ($target === '' || strlen($target) > 33) {
            throw new InvalidArgumentException('نام کاربری یا شناسهٔ کانال معتبر نیست.');
        }
        $entry = $input['invite'] ?? '';
        $invite = is_string($entry) && trim($entry) === '' ? ($old['invite'] ?? '') : $entry;
        if (!is_string($invite) || strlen($invite) > 200
            || ($invite !== ($old['invite'] ?? null) && !preg_match('~\Ahttps://t\.me/(?:[A-Za-z][A-Za-z0-9_]{3,31}|(?:\+|joinchat/)[A-Za-z0-9_-]+)\z~i', $invite))) {
            throw new InvalidArgumentException('لینک عضویت باید یک نشانی مستقیم و معتبر https://t.me باشد.');
        }
        if ($target !== ($old['target'] ?? null)) {
            $membership = $botId !== '' ? telegram('getChatMember', ['chat_id' => $target, 'user_id' => $botId]) : [];
            if (empty($membership['ok']) || !in_array($membership['result']['status'] ?? '', ['administrator', 'creator'], true)) {
                throw new InvalidArgumentException('ربات باید مدیر این کانال باشد و تلگرام دسترسی آن را تأیید کند.');
            }
        }
        return ['title' => $title, 'target' => $target, 'invite' => $invite];
    }
}
