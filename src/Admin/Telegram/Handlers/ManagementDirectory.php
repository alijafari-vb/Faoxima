<?php

declare(strict_types=1);

namespace Faoxima\Admin\Telegram\Handlers;

use Faoxima\Admin\Keyboard\AdminBackButton;
use Faoxima\Core\Database\Db;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionTable;
use Faoxima\Telegram\Navigation\NavParents;
use Faoxima\Telegram\Navigation\Steps;
use Faoxima\Telegram\Support\Replies;
use PDO;

final class ManagementDirectory
{
    private const PAGE_SIZE = 8;
    private const USERS = [
        'all' => 'همهٔ کاربران', 'agent' => 'نمایندگان', 'n' => 'نمایندگان سطح n', 'n2' => 'نمایندگان سطح n2',
        'debt' => 'کاربران با موجودی منفی', 'credit' => 'کاربران دارای موجودی',
        'active' => 'کاربران دارای اشتراک فعال', 'ref' => 'کاربران دارای زیرمجموعه',
        'card' => 'کاربران با پرداخت کارت‌به‌کارت فعال', 'block' => 'کاربران مسدودشده',
    ];
    private const USER_LIST = 'uadm:(all|agent|n|n2|debt|credit|active|ref|card|block|q[0-9a-f]{10}):([nib]):([ad]):([1-9][0-9]{0,6})';

    public static function usersKeyboard(): array
    {
        return [
            [self::button('🔎 جستجوی کاربر', 'uadm_find')],
            [self::button('👥 فهرست کاربران', 'uadm:all:i:d:1'), self::button('🤝 فهرست نمایندگان', 'uadm:agent:i:d:1')],
            [self::button('💰 شارژ همگانی', 'balanceaddall'), self::button('📣 ارسال پیام', 'systemsms')],
            [self::button('📉 کاربران با موجودی منفی', 'uadm:debt:b:a:1')],
            [self::button('⚡ کاربران دارای اشتراک فعال', 'uadm:active:i:d:1')],
            [self::button('🫂 کاربران دارای زیرمجموعه', 'uadm:ref:i:d:1')],
            [self::button('💳 پرداخت کارت‌به‌کارت فعال', 'uadm:card:i:d:1')],
            [self::button('🚫 کاربران مسدودشده', 'uadm:block:i:d:1')],
            [self::button('💼 کاربران دارای موجودی', 'uadm:credit:b:d:1')],
            [AdminBackButton::button('adm_hub_main')],
        ];
    }

    public static function handle(PDO $pdo, $chat, string $callback, array $update, array $user): bool
    {
        $legacy = match ($callback) {
            'alllistusers' => 'uadm:all:i:d:1',
            'agentlistusers', 'agenttypshowlist_all' => 'uadm:agent:i:d:1',
            'agenttypshowlist_n' => 'uadm:n:i:d:1',
            'agenttypshowlist_n2' => 'uadm:n2:i:d:1',
            'zerobalance' => 'uadm:debt:b:a:1',
            'balanceuserlist' => 'uadm:credit:b:d:1',
            'activesubuserlist' => 'uadm:active:i:d:1',
            'listrefral' => 'uadm:ref:i:d:1',
            'cartuserlist' => 'uadm:card:i:d:1',
            'searchuser' => 'uadm_find',
            'searchorder' => 'oadm_find',
            'admin_invoices' => 'oadm:receipts:t:d:1',
            default => $callback,
        };
        $mode = $legacy === 'uadm_find' ? 'u' : ($legacy === 'oadm_find' ? 'o' : null);
        $step = (string) ($user['step'] ?? '');
        if ($mode !== null) {
            self::prompt($pdo, $chat, $mode);
            return true;
        }
        if ($legacy === '' && isset($update['message']) && in_array($step, ['admin_find_users', 'admin_find_orders'], true)) {
            $mode = $step === 'admin_find_users' ? 'u' : 'o';
            $message = $update['message'];
            $query = trim(ServiceSearch::asciiDigits((string) ($message['text'] ?? '')));
            if ($mode === 'u' && (isset($message['forward_origin']) || isset($message['forward_from']))) {
                $query = \Faoxima\Admin\Users\UserSearch::telegramId($pdo, $query, $message) ?? '';
            }
            $query = trim(preg_replace($mode === 'u' ? '/^(?:\/user\s+|\/id\s+|@)/i' : '/^(?:order:\s*|#)/i', '', $query));
            if ($mode === 'u') {
                $query = ServiceSearch::telegramUsername($query) ?? $query;
            }
            if ($query === '' || strlen($query) > 160) {
                self::prompt($pdo, $chat, $mode, 'عبارت جستجو باید بین ۱ تا ۱۶۰ بایت باشد.');
                return true;
            }
            $token = bin2hex(random_bytes(5));
            $user['Processing_value'] = json_encode(['admin_lookup' => [$mode, $token, $query, time()]], JSON_THROW_ON_ERROR);
            Db::update('user', 'Processing_value', $user['Processing_value'], 'id', $chat);
            $legacy = $mode === 'u' ? "uadm:q$token:i:d:1" : "oadm:q$token:t:d:1";
        }
        if (preg_match('/^' . self::USER_LIST . '$/D', $legacy, $selection)) {
            self::showUsers($pdo, $chat, $selection, $user);
            return true;
        }
        return AdminOrderDirectory::handle($pdo, $chat, $legacy, $update, $user);
    }

    public static function userReturn(string $callback): string
    {
        return preg_match('/^(?:manageuser_|updateinfouser_)[0-9]{1,20}:(' . self::USER_LIST . ')$/D', $callback, $match)
            ? $match[1]
            : 'admin_usershub';
    }

    public static function query(array $user, string $mode, string $filter): ?string
    {
        $state = json_decode((string) ($user['Processing_value'] ?? ''), true);
        $lookup = $state['admin_lookup'] ?? null;
        return is_array($lookup) && ($lookup[0] ?? null) === $mode && 'q' . ($lookup[1] ?? '') === $filter
            && is_string($lookup[2] ?? null) && (int) ($lookup[3] ?? 0) > time() - 1800 ? $lookup[2] : null;
    }

    public static function pattern(string $query): string
    {
        return strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    private static function prompt(PDO $pdo, $chat, string $mode, string $error = ''): void
    {
        $users = $mode === 'u';
        Steps::step($users ? 'admin_find_users' : 'admin_find_orders', $chat, $pdo);
        NavParents::rxNavSetState($chat, $users ? 'usershub' : 'orders');
        $tip = $users
            ? 'نام کاربری، شناسهٔ عددی یا یک پیام فورواردشده از کاربر را بفرستید.'
            : 'کد سفارش، نام اشتراک یا شناسهٔ عددی تلگرام مشتری را بفرستید.';
        Replies::nm_adminInstantReply($chat, '🔎 <b>' . ($users ? 'جستجوی کاربر' : 'جستجوی سفارش') . "</b>\n\n"
            . ($error === '' ? '' : "$error\n") . $tip, ['inline_keyboard' => [[AdminBackButton::button($users ? 'admin_usershub' : 'adm_orders')]]], 'HTML');
    }

    private static function showUsers(PDO $pdo, $chat, array $selection, array $user): void
    {
        [, $filter, $sort, $direction, $page] = $selection;
        $query = isset(self::USERS[$filter]) ? null : self::query($user, 'u', $filter);
        if (!isset(self::USERS[$filter]) && $query === null) {
            self::prompt($pdo, $chat, 'u', 'برای دیدن نتایج، دوباره عبارت جستجو را بفرستید.');
            return;
        }
        $scope = match ($filter) {
            'agent' => "u.agent IN ('n','n2')",
            'n' => "u.agent = 'n'",
            'n2' => "u.agent = 'n2'",
            'debt' => 'u.Balance < 0',
            'credit' => 'u.Balance > 0',
            'active' => "EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = CONVERT(u.id USING utf8mb4) COLLATE utf8mb4_unicode_ci AND i.Status IN ('active','sendedwarn')
                AND (" . ServiceSearch::cachedListStateSql() . ") IN ('active','sendedwarn')
                AND COALESCE(i.name_product,'') <> 'سرویس تست')",
            'ref' => "u.affiliatescount REGEXP '^[0-9]+$' AND CAST(u.affiliatescount AS UNSIGNED) > 0",
            'card' => "u.cardpayment = '1'",
            'block' => "u.User_Status = 'block'",
            'all' => '1=1',
            default => "(u.id = ? OR u.username LIKE ? ESCAPE '!')",
        };
        $params = $query === null ? [] : [$query, self::pattern($query)];
        $order = match ($sort) {
            'n' => 'u.username', 'b' => 'u.Balance', default => 'CAST(u.id AS UNSIGNED)',
        };
        [$rows, $total, $page, $pages] = self::page($pdo, 'u.id, u.username, u.Balance, u.User_Status', "user u WHERE $scope",
            $params, $order, $direction, 'u.id DESC', (int) $page);
        $prefix = "uadm:$filter";
        $table = [self::headers($prefix, $sort, $direction, ['n'=>'نام کاربری', 'i'=>'شناسه', 'b'=>'موجودی'])];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $username = trim((string) $row['username']);
            $name = in_array(strtolower($username), ['', 'none', 'not_username'], true) ? 'بدون نام' : '@' . $username;
            $target = "manageuser_{$id}:$prefix:$sort:$direction:$page";
            $table[] = [
                self::cell((strtolower((string) $row['User_Status']) === 'block' ? '🔴 ' : '🟢 ') . $name, $target),
                self::cell($id, $target),
                self::cell(number_format((int) $row['Balance']), $target, (int) $row['Balance'] < 0),
            ];
        }
        self::pagination($table, "$prefix:$sort:$direction", $page, $pages);
        if (in_array($filter, ['agent', 'n', 'n2'], true)) {
            $levels = array_diff_key(['agent'=>'🤝 همهٔ نمایندگان', 'n'=>'▫️ سطح n', 'n2'=>'▫️ سطح n2'], [$filter => true]);
            $table[] = array_map(static fn($key, $label) => self::button($label, "uadm:$key:i:d:1"), array_keys($levels), $levels);
        }
        $table[] = [self::button('🔎 جستجوی کاربر', 'uadm_find')];
        $table[] = [AdminBackButton::button('admin_usershub')];
        Steps::step('home', $chat, $pdo);
        NavParents::rxNavSetState($chat, 'usershub');
        $title = self::USERS[$filter] ?? 'نتایج جستجوی کاربر';
        $caption = "👥 <b>$title</b>\n\n" . self::caption($total, $page, $pages, 'کاربر');
        if ($total > 0) {
            $caption .= "\nموجودی به تومان · برای جزئیات روی ردیف بزنید.";
        }
        if ($filter === 'active') {
            $caption .= "\nبر اساس آخرین وضعیت ثبت‌شدهٔ اشتراک‌ها.";
        }
        Replies::nm_adminInstantReply($chat, $caption, ['inline_keyboard' => $table], 'HTML');
    }

    public static function page(PDO $pdo, string $columns, string $from, array $params, string $sort, string $direction, string $tie, int $page): array
    {
        $count = $pdo->prepare("SELECT COUNT(*) FROM $from");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($page, $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE;
        $order = $direction === 'a' ? 'ASC' : 'DESC';
        $select = $pdo->prepare("SELECT $columns FROM $from ORDER BY $sort $order, $tie LIMIT $limit OFFSET $offset");
        $select->execute($params);
        return [$select->fetchAll(PDO::FETCH_ASSOC), $total, $page, $pages];
    }

    public static function caption(int $total, int $page, int $pages, string $label): string
    {
        return $total === 0 ? 'موردی در این فهرست نیست.' : "$total $label · صفحهٔ $page از $pages\nبرای مرتب‌سازی روی سرستون بزنید.";
    }

    public static function headers(string $prefix, string $sort, string $direction, array $labels): array
    {
        $buttons = [];
        foreach ($labels as $key => $label) {
            $active = $key === $sort;
            $default = in_array($key, ['n', 's'], true) ? 'a' : 'd';
            $next = $active ? ($direction === 'a' ? 'd' : 'a') : $default;
            $buttons[] = self::button($label . ($active ? ($direction === 'a' ? ' ↑' : ' ↓') : ' ↕'), "$prefix:$key:$next:1");
        }
        return $buttons;
    }

    public static function pagination(array &$rows, string $prefix, int $page, int $pages): void
    {
        $buttons = [];
        if ($page > 1) {
            $buttons[] = self::button('◀️ قبلی', "$prefix:" . ($page - 1));
        }
        if ($page < $pages) {
            $buttons[] = self::button('بعدی ▶️', "$prefix:" . ($page + 1));
        }
        if ($buttons !== []) {
            $rows[] = $buttons;
        }
    }

    public static function button(string $label, string $callback): array
    {
        return SubscriptionTable::button($label, $callback);
    }

    public static function cell(string $label, string $callback, bool $danger = false): array
    {
        $button = ['text' => mb_strimwidth($label, 0, 40, '…', 'UTF-8'), 'callback_data' => $callback];
        return $button + ($danger ? ['style' => 'danger', '_rxkeep' => true] : ['_rxap' => true]);
    }
}
