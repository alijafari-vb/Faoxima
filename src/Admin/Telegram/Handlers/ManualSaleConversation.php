<?php

declare(strict_types=1);

namespace Faoxima\Admin\Telegram\Handlers;

use CURLFile;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Security\TelegramAccess;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Services\Delivery\ServiceDelivery;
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
    private const LISTS = ['all' => 'همهٔ فروش‌ها', 'unpaid' => 'پرداخت‌نشده‌ها', 'review' => 'نیازمند بررسی ساخت'];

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
        $text = $update['message']['text'] ?? null;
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
            self::reply($admin, 'فروش دستی پس از نصب ساختار پایگاه داده در دسترس قرار می‌گیرد.');
            return true;
        }
        $draft = ($user['step'] ?? '') === self::STEP ? json_decode((string) ($user['Processing_value'] ?? ''), true) : null;
        $draft = is_array($draft) && (int) ($draft['expires'] ?? 0) >= time() ? $draft : [];
        try {
            if ($ownsCallback) {
                self::callback($pdo, $admin, $callback, $draft);
            } elseif (is_string($text)) {
                self::input($pdo, $admin, $text, $draft);
            } else {
                self::reply($admin, 'لطفاً مقدار خواسته‌شده را به‌صورت متن بفرستید.', [[['بازگشت به فروش دستی', self::CALLBACK_PREFIX . 'menu']]]);
            }
        } catch (InvalidArgumentException $exception) {
            if (in_array($draft['stage'] ?? '', ['preview', 'name', 'volume', 'days', 'price', 'payment'], true)) {
                self::prompt($admin, $draft, self::escape($exception->getMessage()) . "\n\n");
            } else {
                self::reply($admin, self::escape($exception->getMessage()), [[['بازگشت به فروش دستی', self::CALLBACK_PREFIX . 'menu']]]);
            }
        } catch (Throwable $exception) {
            $reference = (string) ($draft['id'] ?? '');
            error_log('[manual sale] ' . $reference . ' ' . $exception::class . ' ' . $exception->getCode());
            $buttons = preg_match('/\A[a-f0-9]{16}\z/', $reference) ? [[['بررسی سفارش', self::CALLBACK_PREFIX . 'view:' . $reference]]] : [];
            $buttons[] = [['فروش دستی', self::CALLBACK_PREFIX . 'menu']];
            self::reply($admin, 'پردازش فروش دستی کامل نشد. وضعیت سفارش را بررسی کنید.', $buttons);
        }
        return true;
    }

    private static function callback(PDO $pdo, string $admin, string $callback, array $draft): void
    {
        [, $operation, $key, $arg] = array_pad(explode(':', $callback, 4), 4, '');
        switch ($operation) {
            case 'menu':
                self::store($pdo, $admin);
                self::reply($admin, "🧾 <b>فروش دستی اشتراک</b>\nسفارش‌های خارج از ربات و وضعیت دریافت وجه را مدیریت کنید.", [
                    [['➕ ثبت فروش خارج از ربات', self::CALLBACK_PREFIX . 'new']],
                    [['پرداخت‌نشده‌ها', self::CALLBACK_PREFIX . 'list:unpaid:0'], ['همهٔ فروش‌ها', self::CALLBACK_PREFIX . 'list:all:0']],
                    [['نیازمند بررسی ساخت', self::CALLBACK_PREFIX . 'list:review:0'], ['جستجوی کد سفارش', self::CALLBACK_PREFIX . 'search']],
                    [['بازگشت به مدیریت', 'adm_hub_main']],
                ]);
                return;
            case 'new':
                if ($key !== '' && (!preg_match('/\A[0-9]{1,19}\z/', $key) || !ManualSales::customerExists($pdo, $key))) {
                    throw new InvalidArgumentException('کاربر انتخاب‌شده یافت نشد.');
                }
                $panels = ManualSales::panels($pdo);
                if ($panels === []) {
                    throw new InvalidArgumentException('موقعیت فعال برای صدور اشتراک در دسترس نیست.');
                }
                $preferred = ManualSales::recentPanel($pdo, $admin);
                $panel = array_column($panels, null, 'code_panel')[$preferred ?? ''] ?? (count($panels) === 1 ? $panels[0] : null);
                $draft = ['id' => bin2hex(random_bytes(8)), 'customer' => $key !== '' ? $key : null,
                    'stage' => $panel === null ? 'panel' : 'name', 'panel' => $panel['code_panel'] ?? null,
                    'panel_name' => $panel['name_panel'] ?? null];
                self::store($pdo, $admin, $draft);
                if ($panel === null) {
                    self::panelPicker($admin, $draft['id'], $panels, 0);
                } else {
                    self::prompt($admin, $draft);
                }
                return;
            case 'list':
                if (!isset(self::LISTS[$key]) || !preg_match('/\A[0-9]{1,3}\z/', $arg)) {
                    break;
                }
                self::store($pdo, $admin);
                self::listing($pdo, $admin, $key, (int) $arg);
                return;
            case 'search':
                self::store($pdo, $admin, ['stage' => 'search']);
                self::reply($admin, 'کد سفارش فروش دستی را بفرستید.', [[['لغو', self::CALLBACK_PREFIX . 'menu']]]);
                return;
            case 'view':
            case 'verify':
            case 'setpaid':
            case 'pay':
            case 'fix':
                $sale = preg_match('/\A[a-f0-9]{16}\z/', $key) ? ManualSales::find($pdo, $key) : null;
                if ($sale === null) {
                    throw new InvalidArgumentException('سفارش فروش دستی پیدا نشد.');
                }
                $sendQr = false;
                if ($operation === 'verify') {
                    $sendQr = $sale['state'] !== 'delivered';
                    $sale = ManualSales::verifyDelivery($pdo, self::provider(), $key);
                } elseif (in_array($operation, ['pay', 'setpaid', 'fix'], true)) {
                    if (!ctype_digit($arg) || (int) $arg !== (int) $sale['payment_revision']
                        || ($operation === 'fix') !== ($sale['paid_at'] !== null)) {
                        self::detail($pdo, $admin, $sale);
                        return;
                    }
                    if ($operation === 'pay') {
                        self::reply($admin, 'دریافت ' . self::money($sale['amount']) . ' تومان برای سفارش <code>' . $key . '</code> ثبت شود؟',
                            [[['تأیید دریافت وجه', self::CALLBACK_PREFIX . 'setpaid:' . $key . ':' . $arg]], [['بازگشت به سفارش', self::CALLBACK_PREFIX . 'view:' . $key]]]);
                        return;
                    }
                    if ($operation === 'fix') {
                        self::store($pdo, $admin, ['stage' => 'reason', 'id' => $key, 'revision' => (int) $arg]);
                        self::reply($admin, 'دلیل اصلاح ثبت پرداخت را بفرستید. پس از ثبت، سفارش دوباره پرداخت‌نشده خواهد شد.',
                            [[['لغو اصلاح', self::CALLBACK_PREFIX . 'view:' . $key]]]);
                        return;
                    }
                    $sale = ManualSales::changePayment($pdo, $key, $admin, (int) $arg, true);
                }
                self::store($pdo, $admin);
                self::detail($pdo, $admin, $sale, $sendQr);
                return;
        }

        if ($operation === 'finish' && preg_match('/\A[a-f0-9]{16}\z/', $key)) {
            $saved = ManualSales::find($pdo, $key);
            if ($saved && $saved['admin_id'] === $admin) {
                self::detail($pdo, $admin, $saved);
                return;
            }
        }
        if ($draft === [] || ($draft['id'] ?? '') !== $key) {
            throw new InvalidArgumentException('این پیش‌نویس منقضی شده یا تغییر کرده است. فروش دستی را دوباره باز کنید.');
        }

        if ($operation === 'panels' && in_array($draft['stage'], ['panel', 'name', 'preview'], true) && ctype_digit($arg)) {
            self::panelPicker($admin, $key, ManualSales::panels($pdo), max(0, min(999, (int) $arg)));
            return;
        }
        if ($operation === 'loc' && in_array($draft['stage'], ['panel', 'name', 'preview'], true) && ctype_digit($arg)) {
            $panel = array_column(ManualSales::panels($pdo), null, 'id')[(int) $arg] ?? null;
            if ($panel === null) {
                throw new InvalidArgumentException('موقعیت انتخاب‌شده در دسترس نیست.');
            }
            $draft['panel'] = $panel['code_panel'];
            $draft['panel_name'] = $panel['name_panel'];
            $draft['stage'] = 'name';
        } elseif ($operation === 'auto' && $draft['stage'] === 'name') {
            $draft['username'] = 'u' . bin2hex(random_bytes(5));
            $draft['stage'] = 'volume';
        } elseif ($operation === 'name' && in_array($draft['stage'], ['name', 'preview'], true)) {
            $draft['stage'] = 'name';
        } elseif ($operation === 'status' && in_array($draft['stage'], ['payment', 'preview'], true) && in_array($arg, ['paid', 'unpaid'], true)) {
            $draft['paid'] = $arg === 'paid' || $draft['price'] === 0;
            $draft['stage'] = 'preview';
        } elseif ($operation === 'finish' && $draft['stage'] === 'preview') {
            $sale = ManualSales::create($pdo, self::provider(), $admin, $draft);
            self::store($pdo, $admin);
            self::detail($pdo, $admin, $sale, sendQr: true);
            return;
        } else {
            throw new InvalidArgumentException('این دکمه به مرحلهٔ فعلی سفارش تعلق ندارد.');
        }
        self::store($pdo, $admin, $draft);
        self::prompt($admin, $draft);
    }

    private static function input(PDO $pdo, string $admin, string $text, array $draft): void
    {
        $stage = $draft['stage'] ?? '';
        if ($stage === 'reason') {
            $sale = ManualSales::changePayment($pdo, $draft['id'], $admin, $draft['revision'], false, $text);
            self::store($pdo, $admin);
            self::detail($pdo, $admin, $sale);
            return;
        }
        if ($stage === 'search') {
            $id = strtolower(trim($text, " \n\r\t#"));
            $sale = preg_match('/\A[a-f0-9]{16}\z/', $id) ? ManualSales::find($pdo, $id) : null;
            if ($sale === null) {
                throw new InvalidArgumentException('سفارش پیدا نشد. کد سفارش را دوباره بفرستید.');
            }
            self::store($pdo, $admin);
            self::detail($pdo, $admin, $sale);
            return;
        }
        if ($stage === 'name') {
            $draft['username'] = ManualSales::username($text)
                ?? throw new InvalidArgumentException('نام معتبر باید ۳ تا ۳۲ نویسهٔ انگلیسی داشته باشد و با حرف یا رقم شروع و تمام شود.');
            $draft['stage'] = 'volume';
        } elseif (in_array($stage, ['volume', 'days', 'price'], true)) {
            [$min, $max, $next] = match ($stage) {
                'volume' => [1, 100000, 'days'],
                'days' => [1, 3650, 'price'],
                'price' => [0, 999999999999, 'payment'],
            };
            $draft[$stage] = ManualSales::number($text, $min, $max)
                ?? throw new InvalidArgumentException('یک عدد صحیح در بازهٔ مجاز وارد کنید.');
            $draft['stage'] = $next;
        } elseif ($stage === '') {
            self::store($pdo, $admin);
            self::reply($admin, 'پیش‌نویس منقضی شده است.', [[['فروش دستی', self::CALLBACK_PREFIX . 'menu']]]);
            return;
        } else {
            self::prompt($admin, $draft);
            return;
        }
        self::store($pdo, $admin, $draft);
        self::prompt($admin, $draft);
    }

    private static function store(PDO $pdo, string $admin, ?array $state = null): void
    {
        if ($state === null) {
            $pdo->prepare("UPDATE user SET step='home', Processing_value='0' WHERE id=? AND step=?")
                ->execute([$admin, self::STEP]);
        } else {
            $state['expires'] = time() + 1800;
            $pdo->prepare('UPDATE user SET step=?, Processing_value=? WHERE id=?')
                ->execute([self::STEP, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $admin]);
        }
        SelectCache::clearSelectCacheRow('user', 'id', $admin);
    }

    private static function prompt(string $admin, array $draft, string $prefix = ''): void
    {
        $id = $draft['id'];
        $location = self::escape($draft['panel_name'] ?? '');
        $actions = [];
        $text = match ($draft['stage']) {
            'name' => "موقعیت <b>$location</b>\nنام اشتراک را وارد کنید یا ساخت خودکار را بزنید.",
            'volume' => 'حجم اشتراک را به گیگابایت بفرستید.',
            'days' => 'اعتبار اشتراک را به روز بفرستید.',
            'price' => 'قیمت نهایی را به تومان بفرستید. مبلغ صفر برای اشتراک رایگان است.',
            'payment' => 'آیا وجه این سفارش دریافت شده است؟',
            'preview' => "🧾 <b>تأیید فروش دستی</b>\n"
                . 'نام <code>' . self::escape($draft['username']) . "</code>\nموقعیت $location\n"
                . 'مشتری ' . self::escape($draft['customer'] ?? 'خارج از ربات') . "\n"
                . $draft['volume'] . ' گیگ · ' . $draft['days'] . ' روز · ' . self::money($draft['price']) . " تومان\n"
                . 'وضعیت ' . ($draft['paid'] ? 'پرداخت‌شده' : 'پرداخت‌نشده'),
            default => 'موقعیت ساخت اشتراک را از فهرست انتخاب کنید.',
        };
        if ($draft['stage'] === 'name') {
            $actions[] = [['🎲 ساخت نام خودکار', self::CALLBACK_PREFIX . 'auto:' . $id], ['تغییر موقعیت', self::CALLBACK_PREFIX . 'panels:' . $id . ':0']];
        } elseif ($draft['stage'] === 'payment' || $draft['stage'] === 'preview') {
            if ($draft['stage'] === 'preview') {
                $actions[] = [['✅ ثبت و ساخت اشتراک', self::CALLBACK_PREFIX . 'finish:' . $id]];
                $actions[] = [['ویرایش مشخصات', self::CALLBACK_PREFIX . 'name:' . $id], ['تغییر موقعیت', self::CALLBACK_PREFIX . 'panels:' . $id . ':0']];
            }
            if ($draft['price'] === 0) {
                $actions[] = [['ثبت رایگان', self::CALLBACK_PREFIX . 'status:' . $id . ':paid']];
            } else {
                $actions[] = [['پرداخت‌شده', self::CALLBACK_PREFIX . 'status:' . $id . ':paid'], ['پرداخت‌نشده', self::CALLBACK_PREFIX . 'status:' . $id . ':unpaid']];
            }
        }
        $actions[] = [['لغو', self::CALLBACK_PREFIX . 'menu']];
        self::reply($admin, $prefix . $text, $actions);
    }

    private static function panelPicker(string $admin, string $id, array $panels, int $page): void
    {
        $rows = [];
        foreach (array_slice($panels, $page * 8, 8) as $panel) {
            $rows[] = [[mb_substr($panel['name_panel'], 0, 50), self::CALLBACK_PREFIX . 'loc:' . $id . ':' . $panel['id']]];
        }
        if ($page > 0) {
            $rows[] = [['قبلی', self::CALLBACK_PREFIX . 'panels:' . $id . ':' . ($page - 1)]];
        }
        if (count($panels) > ($page + 1) * 8) {
            $rows[] = [['بعدی', self::CALLBACK_PREFIX . 'panels:' . $id . ':' . ($page + 1)]];
        }
        $rows[] = [['لغو', self::CALLBACK_PREFIX . 'menu']];
        self::reply($admin, 'موقعیت ساخت اشتراک را انتخاب کنید.', $rows);
    }

    private static function listing(PDO $pdo, string $admin, string $filter, int $page): void
    {
        $sales = ManualSales::listing($pdo, $filter, $page);
        $rows = [];
        foreach (array_slice($sales, 0, 6) as $sale) {
            $rows[] = [[($sale['paid_at'] === null ? '◯ ' : '✓ ') . $sale['username'] . ' · ' . self::money($sale['amount']) . ' تومان', self::CALLBACK_PREFIX . 'view:' . $sale['id']]];
        }
        $pages = [];
        if ($page > 0) {
            $pages[] = ['قبلی', self::CALLBACK_PREFIX . 'list:' . $filter . ':' . ($page - 1)];
        }
        if (count($sales) > 6 && $page < 999) {
            $pages[] = ['بعدی', self::CALLBACK_PREFIX . 'list:' . $filter . ':' . ($page + 1)];
        }
        if ($pages !== []) {
            $rows[] = $pages;
        }
        $rows[] = [['فروش دستی', self::CALLBACK_PREFIX . 'menu']];
        self::reply($admin, '<b>' . self::LISTS[$filter] . '</b>' . ($sales === [] ? "\nسفارشی در این صفحه نیست." : ''), $rows);
    }

    private static function detail(PDO $pdo, string $admin, array $sale, bool $sendQr = false): void
    {
        $id = $sale['id'];
        $delivered = $sale['state'] === 'delivered';
        $paid = $sale['paid_at'] !== null;
        $text = "🧾 <b>فروش دستی</b> <code>$id</code>\n"
            . 'اشتراک <code>' . self::escape($sale['username']) . '</code> · ' . self::escape($sale['panel_name']) . "\n"
            . 'مشتری ' . self::escape($sale['customer_id'] ?? 'خارج از ربات') . ' · ' . date('Y/m/d H:i', (int) $sale['created_at']) . "\n"
            . $sale['gigabytes'] . ' گیگ · ' . $sale['days'] . ' روز · ' . self::money($sale['amount']) . " تومان\n"
            . 'ساخت ' . ($delivered ? 'انجام شد' : ($sale['state'] === 'review' ? 'نیازمند بررسی' : 'در حال پردازش')) . "\n"
            . 'پرداخت ' . ($paid ? 'پرداخت‌شده' : 'پرداخت‌نشده');
        $link = $delivered ? ManualSales::connection($pdo, $id) : null;
        if ($link !== null && (!$sendQr || !self::sendSubscriptionQr($admin, $link))) {
            $text .= "\n\nاطلاعات اتصال\n<code>" . self::escape($link) . '</code>';
        }
        foreach (array_slice(ManualSales::history($pdo, $id), 0, 3) as $event) {
            $text .= "\n\n" . ($event['action'] === 'received' ? 'ثبت دریافت' : 'اصلاح دریافت')
                . ' · مدیر <code>' . self::escape($event['actor_id']) . '</code> · ' . date('Y/m/d H:i', (int) $event['occurred_at'])
                . "\n" . self::escape($event['reason']);
        }
        $rows = [];
        if (!$delivered) {
            $rows[] = [['استعلام ساخت از پنل', self::CALLBACK_PREFIX . 'verify:' . $id]];
        }
        if ((int) $sale['amount'] > 0) {
            $rows[] = [[($paid ? 'اصلاح ثبت پرداخت' : 'ثبت دریافت وجه'),
                self::CALLBACK_PREFIX . ($paid ? 'fix' : 'pay') . ':' . $id . ':' . $sale['payment_revision']]];
        }
        $rows[] = [['فهرست فروش دستی', self::CALLBACK_PREFIX . 'menu']];
        self::reply($admin, $text, $rows);
    }

    private static function sendSubscriptionQr(string $admin, string $link): bool
    {
        if (!ServiceDelivery::rxValidSubscriptionUrl($link) || InfoCardRenderer::isQrDisabled()) {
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
            $caption = "🔗 <b>لینک اشتراک</b>\n<code>" . self::escape($link) . '</code>';
            sendphoto($admin, $photo, $caption, $delivery);
            return ($delivery['delivery_status'] ?? null) === 'completed';
        } catch (Throwable $error) {
            error_log('[manual sale] QR delivery failed: ' . $error::class);
            return false;
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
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
        $keyboard = array_map(static fn (array $row): array => array_map(
            static fn (array $button): array => ['text' => $button[0], 'callback_data' => $button[1]], $row), $rows);
        Replies::nm_adminInstantReply($admin, $text, ['inline_keyboard' => $keyboard], 'HTML');
    }
}
