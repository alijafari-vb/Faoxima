<?php

declare(strict_types=1);

namespace Faoxima\Admin\Telegram\Handlers;

use CURLFile;
use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Security\TelegramAccess;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Services\Panels\PanelSetup;
use Faoxima\Telegram\Support\InfoCardRenderer;
use Faoxima\Telegram\Support\QrAndKeys;
use Faoxima\Telegram\Support\Replies;
use InvalidArgumentException;
use PDO;
use Throwable;

final class ManualSaleConversation
{
    public const CALLBACK_PREFIX = 'adminsale:';
    private const STEP = 'admin_manual_sale';

    public static function ownsCallback(string $callback): bool
    {
        return str_starts_with($callback, self::CALLBACK_PREFIX)
            || preg_match('/\Ams:(?:menu|new(?::[0-9]{1,19})?)\z/', $callback) === 1;
    }

    public static function handle(?PDO $pdo, TelegramAccess $access, string $role, array $update, array $user): bool
    {
        $callback = (string) ($update['callback_query']['data'] ?? '');
        $message = $update['message'] ?? $update['callback_query']['message'] ?? [];
        $ownsCallback = self::ownsCallback($callback);
        $inFlow = ($user['step'] ?? '') === self::STEP && $callback === '' && isset($update['message']);
        if (!$ownsCallback && !$inFlow) {
            return false;
        }
        if ($role !== 'administrator' || ($message['chat']['type'] ?? '') !== 'private'
            || (string) ($message['chat']['id'] ?? '') !== (string) $access->senderId) {
            if ($ownsCallback && !empty($update['callback_query']['id'])) {
                telegram('answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id'],
                    'text' => 'این بخش در گفت‌وگوی خصوصی مدیران در دسترس است.', 'show_alert' => true]);
            }
            return true;
        }
        $admin = (string) $access->senderId;
        if ($pdo === null || !ManualSales::available($pdo)) {
            self::reply($admin, 'جدول‌های فروش دستی مدیریت باید از طریق نصب‌کننده آماده شوند.');
            return true;
        }
        $draft = ($user['step'] ?? '') === self::STEP ? json_decode((string) ($user['Processing_value'] ?? ''), true) : null;
        $draft = is_array($draft) && (int) ($draft['expires'] ?? 0) >= time() ? $draft : [];
        try {
            if ($ownsCallback) {
                self::callback($pdo, $admin, $callback, $draft);
            } elseif (is_string($message['text'] ?? null)) {
                self::input($pdo, $admin, $message['text'], $draft);
            } else {
                self::reply($admin, 'لطفاً مقدار خواسته‌شده را به‌صورت متن بفرستید.', [self::home()]);
            }
        } catch (InvalidArgumentException $error) {
            $buttons = isset($draft['order']) ? [[['جزئیات سفارش', 'view:' . $draft['order']]], self::home()] : [self::home()];
            if (in_array($draft['stage'] ?? '', ['name', 'volume', 'days', 'price', 'payment', 'preview'], true)) {
                self::prompt($admin, $draft, self::escape($error->getMessage()) . "\n\n");
            } else {
                self::reply($admin, self::escape($error->getMessage()), $buttons);
            }
        } catch (Throwable $error) {
            error_log('[manual management] Telegram ' . $error::class . ' ' . $error->getCode());
            self::reply($admin, 'عملیات کامل نشد. وضعیت سفارش را در فهرست بررسی کنید.', [[['سفارش‌های دستی', 'orders:all:0']], self::home()]);
        }
        return true;
    }

    private static function callback(PDO $pdo, string $admin, string $callback, array $draft): void
    {
        [, $operation, $key, $arg] = array_pad(explode(':', $callback, 4), 4, '');
        $page = ctype_digit($arg) ? min(9999, (int) $arg) : 0;
        switch ($operation) {
            case 'menu':
                self::store($pdo, $admin);
                self::reply($admin, "🧾 <b>فروش دستی مدیریت</b>", [
                    [['➕ فروش دستی', 'new'], ['🔄 تمدید دستی', 'lookup:renew']],
                    [['📋 سفارش‌های دستی', 'orders:all:0'], ['📦 اشتراک‌های دستی', 'subs:recent:0']],
                    [['بازگشت به مدیریت', 'adm_hub_main']],
                ]);
                return;
            case 'new':
                $panels = ManualSaleProvisioning::panels($pdo);
                if ($panels === []) {
                    throw new InvalidArgumentException('موقعیت فعال برای صدور اشتراک در دسترس نیست.');
                }
                $only = count($panels) === 1 ? $panels[0] : null;
                $draft = ['id' => bin2hex(random_bytes(8)), 'stage' => $only === null ? 'panel' : 'name',
                    'panel' => $only['code_panel'] ?? null, 'panel_name' => $only['name_panel'] ?? null];
                self::store($pdo, $admin, $draft);
                $only === null ? self::panelPicker($admin, $draft['id'], $panels, 0) : self::prompt($admin, $draft);
                return;
            case 'lookup':
                if (!in_array($key, ['orders', 'unpaid', 'subs', 'renew'], true)) {
                    break;
                }
                self::store($pdo, $admin, ['stage' => 'lookup', 'lookup' => $key]);
                self::reply($admin, in_array($key, ['orders', 'unpaid'], true) ? 'کد سفارش، شناسه یا نام اشتراک را بفرستید.'
                    : 'نام، شناسه یا لینک اشتراک را بفرستید.', [self::home()]);
                return;
            case 'orders':
                self::orders($pdo, $admin, $key, $page, $draft);
                return;
            case 'subs':
                self::subscriptions($pdo, $admin, $key, $page, $draft);
                return;
            case 'matches':
                if (($draft['stage'] ?? '') !== 'matches' || $key !== $draft['id']) {
                    break;
                }
                self::renewalMatches($pdo, $admin, $draft, $page);
                return;
            case 'pick':
                if (($draft['stage'] ?? '') !== 'matches' || $key !== $draft['id'] || !isset($draft['matches'][$page])) {
                    break;
                }
                $selected = $draft['matches'][$page];
                self::startRenewal($pdo, $admin, $selected['key'], $selected['username'], $selected['panel']);
                return;
            case 'sub':
            case 'renew':
                $sub = self::subscription($pdo, $key);
                if ($operation === 'renew') {
                    self::startRenewal($pdo, $admin, $sub['id'], $sub['username'], $sub['panel_name']);
                    return;
                }
                self::store($pdo, $admin);
                self::showSubscription($pdo, $admin, $sub);
                return;
            case 'view':
            case 'verify':
            case 'share':
            case 'history':
            case 'pay':
            case 'amount':
                self::orderAction($pdo, $admin, $operation, $key, $page);
                return;
            case 'finish':
                $saved = ManualSales::validId($key) ? ManualSales::find($pdo, $key) : null;
                if ($saved !== null && $saved['admin_id'] === $admin) {
                    self::showOrder($pdo, $admin, $saved);
                    return;
                }
                if (($draft['id'] ?? '') === $key && ($draft['stage'] ?? '') === 'preview') {
                    $order = ManualSaleProvisioning::submit($pdo, self::provider(), $admin, $draft);
                    self::store($pdo, $admin);
                    self::showOrder($pdo, $admin, $order, true);
                    return;
                }
                break;
            case 'panels':
            case 'loc':
                if (($draft['id'] ?? '') !== $key || ($draft['stage'] ?? '') !== 'panel') {
                    break;
                }
                $panels = ManualSaleProvisioning::panels($pdo);
                if ($operation === 'panels') {
                    self::panelPicker($admin, $key, $panels, $page);
                    return;
                }
                $panel = ctype_digit($arg) ? array_column($panels, null, 'id')[(int) $arg] ?? null : null;
                if ($panel === null) {
                    throw new InvalidArgumentException('موقعیت انتخاب‌شده دیگر در دسترس نیست.');
                }
                $draft = array_replace($draft, ['stage' => 'name', 'panel' => $panel['code_panel'], 'panel_name' => $panel['name_panel']]);
                self::store($pdo, $admin, $draft);
                self::prompt($admin, $draft);
                return;
            case 'status':
                if (($draft['id'] ?? '') === $key && in_array($draft['stage'] ?? '', ['payment', 'preview'], true)
                    && in_array($arg, ['paid', 'unpaid'], true)) {
                    $draft['paid'] = $arg === 'paid' || $draft['price'] === 0;
                    $draft['stage'] = 'preview';
                    self::store($pdo, $admin, $draft);
                    self::prompt($admin, $draft);
                    return;
                }
                break;
        }
        throw new InvalidArgumentException('این دکمه قدیمی است. صفحه را دوباره از منوی فروش دستی باز کنید.');
    }

    private static function orderAction(PDO $pdo, string $admin, string $operation, string $id, int $page): void
    {
        $order = ManualSales::validId($id) ? ManualSales::find($pdo, $id) : null;
        if ($order === null) {
            throw new InvalidArgumentException('سفارش پیدا نشد.');
        }
        if ($operation === 'verify') {
            $verified = ManualSaleProvisioning::verify($pdo, self::provider(), $id);
            self::showOrder($pdo, $admin, $verified, $order['state'] !== 'delivered');
            return;
        }
        if ($operation === 'history') {
            $events = ManualSales::history($pdo, $id, $page);
            $text = "<b>سوابق مالی سفارش</b> <code>$id</code>";
            foreach (array_slice($events, 0, 8) as $event) {
                $text .= "\n\n" . self::eventText($event);
            }
            $nav = self::pagination('history:' . $id, $page, count($events));
            $nav[] = [['جزئیات سفارش', 'view:' . $id]];
            self::reply($admin, $text . ($events === [] ? "\nسابقه‌ای ثبت نشده است." : ''), $nav);
            return;
        }
        if ($operation === 'pay' || $operation === 'amount') {
            if ($order['state'] !== 'delivered' || ($operation === 'pay' && (int) $order['amount'] === 0)) {
                throw new InvalidArgumentException('این سفارش قابل اصلاح نیست.');
            }
            $edit = ['stage' => $operation === 'pay' ? 'pay_note' : 'edit_amount', 'order' => $id,
                'revision' => (int) $order['payment_revision'], 'paid' => $order['paid_at'] === null];
            self::store($pdo, $admin, $edit);
            $text = $operation === 'amount' ? 'مبلغ جدید را به تومان بفرستید. تغییر مبلغِ سفارش پرداخت‌شده، ثبت دریافت قبلی را با سند اصلاحی باطل می‌کند.'
                : ($edit['paid'] ? 'شمارهٔ پیگیری یا توضیح دریافت را بفرستید. برای ثبت بدون توضیح «-» بفرستید.' : 'دلیل ابطال ثبت دریافت را بفرستید.');
            self::reply($admin, $text, [[['لغو', 'view:' . $id]]]);
            return;
        }
        self::store($pdo, $admin);
        self::showOrder($pdo, $admin, $order, $operation === 'share');
    }

    private static function input(PDO $pdo, string $admin, string $text, array $draft): void
    {
        $stage = $draft['stage'] ?? '';
        if ($stage === 'lookup') {
            $term = trim($text);
            if ($term === '' || strlen($term) > 4000) {
                throw new InvalidArgumentException('عبارت جست‌وجو معتبر نیست.');
            }
            $draft['term'] = $term;
            $draft['stage'] = 'browse';
            self::store($pdo, $admin, $draft);
            if ($draft['lookup'] === 'renew') {
                $draft['id'] = bin2hex(random_bytes(8));
                self::renewalMatches($pdo, $admin, $draft, 0);
            } elseif ($draft['lookup'] === 'subs') {
                self::subscriptions($pdo, $admin, 'recent', 0, $draft);
            } else {
                self::orders($pdo, $admin, 'search', 0, $draft);
            }
            return;
        }
        if ($stage === 'pay_note' || $stage === 'edit_reason') {
            $order = $stage === 'pay_note' ? ManualSales::changePayment($pdo, $draft['order'], $admin, $draft['revision'], $draft['paid'],
                trim($text) === '-' && $draft['paid'] ? '' : $text)
                : ManualSales::changeAmount($pdo, $draft['order'], $admin, $draft['revision'], $draft['new_amount'], $text);
            self::store($pdo, $admin);
            self::showOrder($pdo, $admin, $order);
            return;
        }
        if ($stage === 'edit_amount') {
            $draft['new_amount'] = ManualSales::number($text, 0, ManualSales::MAX_PRICE)
                ?? throw new InvalidArgumentException('مبلغ جدید را به‌صورت عدد صحیح بفرستید.');
            $draft['stage'] = 'edit_reason';
            self::store($pdo, $admin, $draft);
            self::reply($admin, 'دلیل اصلاح مبلغ ' . self::money($draft['new_amount']) . ' تومان را بفرستید.', [[['لغو', 'view:' . $draft['order']]]]);
            return;
        }
        if ($stage === 'name') {
            $draft['username'] = ManualSales::username($text)
                ?? throw new InvalidArgumentException('نام باید ۳ تا ۳۲ نویسهٔ انگلیسی داشته باشد و با حرف یا رقم شروع و تمام شود.');
            $draft['stage'] = 'volume';
        } elseif (in_array($stage, ['volume', 'days', 'price'], true)) {
            [$min, $max, $next] = match ($stage) {
                'volume' => [1, 100000, 'days'], 'days' => [1, 3650, 'price'], 'price' => [0, ManualSales::MAX_PRICE, 'payment'],
            };
            $draft[$stage] = ManualSales::number($text, $min, $max)
                ?? throw new InvalidArgumentException('یک عدد صحیح در بازهٔ مجاز وارد کنید.');
            $draft['stage'] = $next;
        } else {
            if ($stage !== 'browse' && $stage !== 'matches') {
                self::store($pdo, $admin);
            }
            self::reply($admin, 'از دکمه‌های همین بخش برای ادامه استفاده کنید.', [self::home()]);
            return;
        }
        self::store($pdo, $admin, $draft);
        self::prompt($admin, $draft);
    }

    private static function store(PDO $pdo, string $admin, ?array $state = null): void
    {
        if ($state === null) {
            $pdo->prepare("UPDATE user SET step='home', Processing_value='0' WHERE id=? AND step=?")->execute([$admin, self::STEP]);
        } else {
            $state['expires'] = time() + 1800;
            $pdo->prepare('UPDATE user SET step=?, Processing_value=? WHERE id=?')
                ->execute([self::STEP, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $admin]);
        }
        SelectCache::clearSelectCacheRow('user', 'id', $admin);
    }

    private static function startRenewal(PDO $pdo, string $admin, string $target, string $name, string $panel): void
    {
        $draft = ['id' => bin2hex(random_bytes(8)), 'target' => $target, 'username' => $name, 'panel_name' => $panel, 'stage' => 'volume'];
        self::store($pdo, $admin, $draft);
        self::prompt($admin, $draft);
    }

    private static function prompt(string $admin, array $draft, string $prefix = ''): void
    {
        $id = $draft['id'];
        $renew = !empty($draft['target']);
        $name = self::escape($draft['username'] ?? '');
        $panel = self::escape($draft['panel_name'] ?? '');
        $title = $renew ? '🔄 تمدید کامل' : '➕ فروش دستی';
        $text = match ($draft['stage']) {
            'name' => "موقعیت <b>$panel</b>\nنام اشتراک را به انگلیسی بفرستید.",
            'volume' => "<b>$title</b> <code>$name</code>\nحجم را به گیگابایت بفرستید.",
            'days' => 'مدت اعتبار را به روز بفرستید.',
            'price' => 'قیمت نهایی را به تومان بفرستید. برای سفارش رایگان، صفر وارد کنید.',
            'payment' => 'آیا وجه این سفارش دریافت شده است؟',
            'preview' => "<b>$title</b> <code>$name</code>\nموقعیت $panel\n"
                . $draft['volume'] . ' گیگ · ' . $draft['days'] . ' روز · ' . self::money($draft['price']) . " تومان\n"
                . ($draft['paid'] ? 'پرداخت‌شده' : 'پرداخت‌نشده')
                . ($renew ? "\nدوره و حجم تازه جایگزین ماندهٔ قبلی می‌شوند. لینک اشتراک حفظ می‌شود." : ''),
            default => 'موقعیت صدور را انتخاب کنید.',
        };
        $rows = [];
        if ($draft['stage'] === 'preview') {
            $rows[] = [['✅ ' . ($renew ? 'تأیید تمدید' : 'تأیید و ساخت'), 'finish:' . $id]];
        }
        if (in_array($draft['stage'], ['payment', 'preview'], true)) {
            $rows[] = $draft['price'] === 0 ? [['رایگان', 'status:' . $id . ':paid']]
                : [['✅ پرداخت‌شده', 'status:' . $id . ':paid'], ['○ پرداخت‌نشده', 'status:' . $id . ':unpaid']];
        }
        $rows[] = self::home('لغو');
        self::reply($admin, $prefix . $text, $rows);
    }

    private static function panelPicker(string $admin, string $id, array $panels, int $page): void
    {
        $slice = array_slice($panels, $page * 8, 9);
        $rows = [];
        foreach (array_slice($slice, 0, 8) as $panel) {
            $rows[] = [[mb_substr($panel['name_panel'], 0, 50), 'loc:' . $id . ':' . $panel['id']]];
        }
        self::reply($admin, 'موقعیت ساخت اشتراک را انتخاب کنید.', array_merge($rows, self::pagination('panels:' . $id, $page, count($slice)), [self::home()]));
    }

    private static function renewalMatches(PDO $pdo, string $admin, array $draft, int $page): void
    {
        $matches = ManualSaleProvisioning::renewalCandidates($pdo, $draft['term'], $page);
        $draft['stage'] = 'matches';
        $draft['id'] = bin2hex(random_bytes(8));
        $draft['matches'] = array_slice($matches, 0, 8);
        self::store($pdo, $admin, $draft);
        $rows = [];
        foreach ($draft['matches'] as $index => $match) {
            $label = $match['username'] . ' · ' . $match['panel'] . ' · ' . $match['id'];
            $rows[] = [[mb_substr($label, 0, 72), 'pick:' . $draft['id'] . ':' . $index]];
        }
        self::reply($admin, $rows === [] ? 'اشتراک قابل انتخاب پیدا نشد.' : 'اشتراک مورد نظر برای تمدید کامل را انتخاب کنید.',
            array_merge($rows, self::pagination('matches:' . $draft['id'], $page, count($matches)), [[['جست‌وجوی دوباره', 'lookup:renew']], self::home()]));
    }

    private static function orders(PDO $pdo, string $admin, string $key, int $page, array $draft): void
    {
        $subId = ManualSales::validId($key) ? $key : '';
        $search = $key === 'search' && isset($draft['term']) && in_array($draft['lookup'] ?? '', ['orders', 'unpaid'], true);
        $filter = $search ? ($draft['lookup'] === 'unpaid' ? 'unpaid' : 'all') : (isset(ManualSales::FILTERS[$key]) ? $key : 'all');
        $rows = [];
        $orders = ManualSales::listing($pdo, $filter, $page, $search ? $draft['term'] : '', $subId);
        foreach (array_slice($orders, 0, 8) as $order) {
            $state = $order['state'] !== 'delivered' ? '⏳' : ($order['paid_at'] === null ? '○' : '✅');
            $kind = $order['order_kind'] === 'renew' ? '🔄' : '➕';
            $rows[] = [[$kind . $state . ' ' . $order['id'] . ' · ' . mb_substr($order['username'], 0, 24)
                . ' · ' . self::money($order['amount']), 'view:' . $order['id']]];
        }
        array_push($rows, ...self::pagination('orders:' . $key, $page, count($orders)));
        if ($subId === '') {
            $rows[] = [['همه', 'orders:all:0'], ['پرداخت‌نشده‌ها', 'orders:unpaid:0'], ['پرداخت‌شده‌ها', 'orders:paid:0']];
            $rows[] = [['🔎 جست‌وجوی سفارش', 'lookup:' . ($filter === 'unpaid' ? 'unpaid' : 'orders')], ['در انتظار بررسی', 'orders:review:0']];
        } else {
            $rows[] = [['جزئیات اشتراک', 'sub:' . $subId]];
        }
        $rows[] = self::home();
        self::reply($admin, '<b>سفارش‌های دستی</b> · ' . ($search ? 'نتایج جست‌وجو' : ManualSales::FILTERS[$filter])
            . "\n➕ فروش · 🔄 تمدید · مبلغ به تومان" . ($orders === [] ? "\nسفارشی در این صفحه نیست." : ''), $rows);
    }

    private static function subscriptions(PDO $pdo, string $admin, string $sort, int $page, array $draft): void
    {
        $sort = isset(ManualSales::SORTS[$sort]) ? $sort : 'recent';
        $term = ($draft['lookup'] ?? '') === 'subs' ? ($draft['term'] ?? '') : '';
        $subs = ManualSales::subscriptions($pdo, $term, $sort, $page);
        $rows = [];
        foreach (array_slice($subs, 0, 8) as $sub) {
            $rows[] = [[$sub['provider_id'] ?? $sub['id'], 'sub:' . $sub['id']],
                [mb_substr($sub['username'], 0, 32), 'sub:' . $sub['id']], [self::money($sub['debt']), 'sub:' . $sub['id']]];
        }
        array_push($rows, ...self::pagination('subs:' . $sort, $page, count($subs)));
        $rows[] = [['شناسه', 'subs:id:0'], ['نام', 'subs:name:0'], ['بدهی', 'subs:debt:0']];
        $rows[] = [['🔎 جست‌وجوی اشتراک دستی', 'lookup:subs'], ['تازه‌ترین', 'subs:recent:0']];
        $rows[] = self::home();
        self::reply($admin, "<b>اشتراک‌های دستی</b>\nشناسه · نام · بدهی (تومان)" . ($subs === [] ? "\nاشتراکی در این صفحه نیست." : ''), $rows);
    }

    private static function subscription(PDO $pdo, string $id): array
    {
        return (ManualSales::validId($id) ? ManualSales::subscription($pdo, $id) : null)
            ?? throw new InvalidArgumentException('اشتراک دستی پیدا نشد.');
    }

    private static function showSubscription(PDO $pdo, string $admin, array $sub): void
    {
        $live = ManualSaleProvisioning::live($pdo, self::provider(), $sub);
        $snap = $live ?? (json_decode((string) $sub['snapshot'], true) ?: []);
        $name = self::escape($sub['username']);
        $total = (int) ($snap['data_limit'] ?? 0) > 0 ? round($snap['data_limit'] / RX_PF_GIB, 2) . ' گیگ'
            : ($snap === [] ? 'نامشخص' : 'نامحدود');
        $remaining = isset($snap['data_limit']) && (int) $snap['data_limit'] > 0
            ? round(max(0, $snap['data_limit'] - $snap['used_traffic']) / RX_PF_GIB, 2) . ' گیگ' : ($snap === [] ? 'نامشخص' : 'نامحدود');
        $days = ($snap['expire'] ?? 0) > 0 ? (int) ceil(max(0, $snap['expire'] - time()) / 86400) . ' روز'
            : (isset($snap['pending_duration']) ? ceil($snap['pending_duration'] / 86400) . ' روز از اولین اتصال' : ($snap === [] ? 'نامشخص' : 'نامحدود'));
        $text = "📦 <b>اشتراک دستی</b> <code>$name</code>\nشناسه <code>{$sub['id']}</code> · " . self::escape($sub['panel_name'])
            . (!empty($sub['provider_id']) ? "\nشناسهٔ پنل <code>" . self::escape($sub['provider_id']) . '</code>' : '')
            . "\nحجم کل $total · حجم مانده $remaining\nاعتبار $days" . ($live === null ? "\nوضعیت زنده در دسترس نیست." : '')
            . "\n\nجمع سفارش‌ها " . self::money($sub['booked']) . ' · وصول ' . self::money($sub['collected'])
            . "\n<b>بدهی " . self::money($sub['debt']) . ' تومان</b>';
        $link = $live['link'] ?? $sub['link'];
        if ($link !== null) {
            $text .= "\n\n<code>" . self::escape($link) . '</code>';
        }
        self::reply($admin, $text, [[['🔄 تمدید کامل', 'renew:' . $sub['id']], ['سفارش‌های این اشتراک', 'orders:' . $sub['id'] . ':0']],
            [['فهرست اشتراک‌ها', 'subs:recent:0']], self::home()]);
    }

    private static function showOrder(PDO $pdo, string $admin, array $order, bool $deliver = false): void
    {
        $id = $order['id'];
        $sub = self::subscription($pdo, $order['subscription_id']);
        $delivered = $order['state'] === 'delivered';
        $paid = $order['paid_at'] !== null;
        $kind = $order['order_kind'] === 'renew' ? '🔄 تمدید دستی' : '➕ فروش دستی';
        $terms = $order['gigabytes'] . ' گیگ · ' . $order['days'] . ' روز';
        $name = self::escape($order['username']);
        $caption = "📦 <b>اشتراک $name</b>\nشناسه <code>{$sub['id']}</code>\n$terms";
        $text = "<b>$kind</b> <code>$id</code>\nنام <code>$name</code> · " . self::escape($order['panel_name'])
            . "\nشناسهٔ اشتراک <code>{$sub['id']}</code>\n$terms · " . self::money($order['amount']) . ' تومان · <b>' . ManualSales::status($order) . '</b>'
            . "\nمدیر <code>" . self::escape($order['admin_id']) . '</code> · ' . date('Y/m/d H:i', (int) $order['created_at']);
        $link = $delivered ? $sub['link'] : null;
        if ($link !== null && (!$deliver || !self::sendSubscriptionQr($admin, $link, $caption))) {
            $text .= "\n\n<code>" . self::escape($link) . '</code>';
        }
        $rows = [];
        if (in_array($order['state'], ['review', 'provisioning'], true)) {
            $rows[] = [['بررسی نتیجه از پنل', 'verify:' . $id]];
        }
        if ($delivered) {
            $changes = [['تغییر مبلغ', 'amount:' . $id]];
            if ((int) $order['amount'] > 0) {
                $changes[] = [$paid ? 'ابطال دریافت' : 'ثبت دریافت وجه', 'pay:' . $id];
            }
            $rows[] = $changes;
            $rows[] = [['سوابق مالی', 'history:' . $id . ':0'], ['جزئیات اشتراک', 'sub:' . $sub['id']]];
            if ($link !== null) {
                $rows[] = [['ارسال لینک و QR', 'share:' . $id]];
            }
        }
        $rows[] = [['همهٔ سفارش‌ها', 'orders:all:0']];
        $rows[] = self::home();
        self::reply($admin, $text, $rows);
    }

    private static function eventText(array $event): string
    {
        $title = match ($event['action']) {
            'received' => 'ثبت دریافت ' . self::money($event['amount']),
            'reversed' => 'ابطال دریافت ' . self::money(abs((int) $event['amount'])),
            default => 'اصلاح مبلغ از ' . self::money($event['old_amount']) . ' به ' . self::money($event['new_amount']),
        };
        return $title . ' تومان · مدیر <code>' . self::escape($event['actor_id']) . '</code> · ' . date('Y/m/d H:i', (int) $event['occurred_at'])
            . "\n" . self::escape($event['reason']);
    }

    private static function sendSubscriptionQr(string $admin, string $link, string $caption): bool
    {
        if (InfoCardRenderer::isQrDisabled()) {
            return false;
        }
        $file = null;
        try {
            $qr = QrAndKeys::createqrcode($link, margin: 100);
            if ($qr === null || ($file = @tmpfile()) === false) {
                return false;
            }
            $png = $qr->getString();
            if (@fwrite($file, $png) !== strlen($png)) {
                return false;
            }
            $photo = new CURLFile(stream_get_meta_data($file)['uri'], 'image/png', 'subscription-qr.png');
            $caption .= "\n\n<code>" . self::escape($link) . '</code>';
            sendphoto($admin, $photo, $caption, $delivery);
            return ($delivery['delivery_status'] ?? null) === 'completed';
        } catch (Throwable $error) {
            error_log('[manual management] QR delivery failed ' . $error::class);
            return false;
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    private static function pagination(string $route, int $page, int $count): array
    {
        $row = [];
        if ($page > 0) {
            $row[] = ['قبلی', $route . ':' . ($page - 1)];
        }
        if ($count > 8 && $page < 9999) {
            $row[] = ['بعدی', $route . ':' . ($page + 1)];
        }
        return $row === [] ? [] : [$row];
    }

    private static function home(string $text = 'فروش دستی مدیریت'): array
    {
        return [[$text, 'menu']];
    }

    private static function provider(): object
    {
        return PanelSetup::rxEnsureManagePanel() ?? throw new InvalidArgumentException('اتصال به سامانهٔ ساخت اشتراک در دسترس نیست.');
    }

    private static function money(int|string $amount): string
    {
        return number_format((int) $amount);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function reply(string $admin, string $text, array $rows = []): void
    {
        $keyboard = array_map(static fn (array $row): array => array_map(static fn (array $button): array => [
            'text' => $button[0], 'callback_data' => $button[1] === 'adm_hub_main' ? $button[1] : self::CALLBACK_PREFIX . $button[1],
        ], $row), $rows);
        Replies::nm_adminInstantReply($admin, $text, ['inline_keyboard' => $keyboard], 'HTML');
    }
}
