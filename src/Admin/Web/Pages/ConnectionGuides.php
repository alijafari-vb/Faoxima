<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\TextbotEdge;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;

final class ConnectionGuides
{
    private const SELECT = 'SELECT id, name_os, category, Description_os, Media_os, type_Media_os, app_title, app_link FROM help';
    public const PAGE_SIZE = 18;
    public const MEDIA = ['' => 'بدون رسانه', 'photo' => 'تصویر', 'video' => 'ویدیو', 'document' => 'فایل'];

    public static function find(PDO $pdo, string $id, bool $lock = false): ?array
    {
        $statement = $pdo->prepare(self::SELECT . ' WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function listing(PDO $pdo, string $search, int $page): array
    {
        $where = $search === '' ? '' : " WHERE name_os LIKE ? ESCAPE '!' OR category LIKE ? ESCAPE '!'";
        $like = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $args = $search === '' ? [] : [$like, $like];
        $total = $pdo->prepare("SELECT COUNT(*) FROM help$where");
        $total->execute($args);
        $count = (int) $total->fetchColumn();
        $pages = max(1, (int) ceil($count / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * self::PAGE_SIZE;
        $query = $pdo->prepare(self::SELECT . "$where ORDER BY category, name_os, id LIMIT " . self::PAGE_SIZE . " OFFSET $offset");
        $query->execute($args);
        return ['rows' => $query->fetchAll(PDO::FETCH_ASSOC), 'count' => $count, 'page' => $page, 'pages' => $pages];
    }

    public static function save(PDO $pdo, array $post, string $key, string $actor): void
    {
        $id = ($post['id'] ?? '') === '' ? null : ServiceSearch::numericId($post['id']);
        $action = $post['action'] ?? null;
        if (!in_array($action, ['save', 'remove'], true)
            || (($post['id'] ?? '') !== '' && $id === null)
            || ($action === 'remove' && ($id === null || ($post['confirm_remove'] ?? '') !== '1'))) {
            throw new InvalidArgumentException('درخواست معتبر نیست.');
        }

        Store::tx($pdo, static function () use ($pdo, $id, $post, $key, $action, $actor): void {
            $current = $id === null ? null : self::find($pdo, $id, true);
            $revision = $post['revision'] ?? null;
            if (($id !== null && $current === null) || !is_string($revision)
                || !hash_equals(PanelSettings::revision($current ?? [], $key), $revision)) {
                throw new InvalidArgumentException('این راهنما تغییر کرده است. صفحه را دوباره باز کنید.');
            }
            if ($action === 'remove') {
                $pdo->prepare('DELETE FROM help WHERE id = ?')->execute([$id]);
                ActivityHistory::recordAdminSettings($pdo, $actor, 'guide:' . $id, ['action' => 'حذف راهنما']);
                return;
            }

            $next = self::validate($post, $current ?? []);
            $duplicate = $pdo->prepare('SELECT id FROM help WHERE name_os = ? AND id <> ? LIMIT 1 FOR UPDATE');
            $duplicate->execute([$next['name_os'], $id ?? '0']);
            if ($duplicate->fetchColumn() !== false) {
                throw new InvalidArgumentException('راهنمایی با این نام وجود دارد.');
            }
            if ($current !== null && array_intersect_key($current, $next) === $next) {
                return;
            }
            if ($id === null) {
                $pdo->prepare('INSERT INTO help (name_os, category, Description_os, Media_os, type_Media_os, app_title, app_link) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute(array_values($next));
                $id = $pdo->lastInsertId();
                $description = 'افزودن راهنما';
            } else {
                $pdo->prepare('UPDATE help SET name_os = ?, category = ?, Description_os = ?, Media_os = ?, type_Media_os = ?, app_title = ?, app_link = ? WHERE id = ?')
                    ->execute([...array_values($next), $id]);
                $description = 'ویرایش راهنما';
            }
            ActivityHistory::recordAdminSettings($pdo, $actor, 'guide:' . $id, ['action' => $description]);
        });
        SelectCache::clearSelectCache('help');
    }

    private static function validate(array $post, array $current): array
    {
        $read = static function (string $field, int $limit) use ($post): string {
            $raw = $post[$field] ?? '';
            if (!is_string($raw) || strlen($raw) > $limit || preg_match('//u', $raw) !== 1) {
                throw new InvalidArgumentException('مقدار یکی از فیلدها نامعتبر یا بیش از حد طولانی است.');
            }
            return trim($raw);
        };
        $name = $read('name_os', 149);
        $category = $read('category', 149);
        $body = $read('Description_os', 16000);
        $media = $read('Media_os', 5000);
        $mediaType = $read('type_Media_os', 20);
        $appTitle = $read('app_title', 200);
        $appLink = $read('app_link', 2048);
        if ($name === '' || $category === '' || preg_match('/[[:cntrl:]]/u', $name . $category)) {
            throw new InvalidArgumentException('نام و دسته را در یک خط وارد کنید.');
        }
        if ($body !== ($current['Description_os'] ?? '')) {
            $body = TextbotEdge::fx_textbot_rich_sanitize_html($body);
        }
        if ($appLink !== '' && $appLink !== ($current['app_link'] ?? '') && (filter_var($appLink, FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($appLink, PHP_URL_SCHEME)), ['https', 'http'], true)
            || preg_match('~^https?://[^/]*@~i', $appLink))) {
            throw new InvalidArgumentException('برای دریافت برنامه یک نشانی HTTP یا HTTPS معتبر وارد کنید.');
        }
        $preservedMedia = $media !== '' && $media === ($current['Media_os'] ?? '') && $mediaType === ($current['type_Media_os'] ?? '');
        if (!$preservedMedia && ($media === '' || $mediaType === '' || !isset(self::MEDIA[$mediaType])
            || !preg_match('/^[A-Za-z0-9_-]{10,1000}$/D', $media))) {
            if ($media !== '' || $mediaType !== '') {
                throw new InvalidArgumentException('نوع رسانه و شناسهٔ فایل تلگرام باید با هم ثبت شوند.');
            }
        }
        if ($body === '' && $media === '') {
            throw new InvalidArgumentException('توضیح راهنما یا یک رسانه اضافه کنید.');
        }

        return ['name_os' => $name, 'category' => $category, 'Description_os' => $body, 'Media_os' => $media,
            'type_Media_os' => $mediaType, 'app_title' => $appLink === '' || $appTitle === '' ? null : $appTitle,
            'app_link' => $appLink === '' ? null : $appLink];
    }
}
