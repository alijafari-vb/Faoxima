<?php

namespace Faoxima\Services\Subscriptions;

use Faoxima\Admin\Keyboard\AdminBackButton;
use Faoxima\Admin\Security\TelegramAccess;
use Faoxima\Services\Delivery\ServiceDelivery;
use Faoxima\Services\Panels\PanelSetup;
use Faoxima\Telegram\Navigation\NavParents;
use Faoxima\Telegram\Navigation\Steps;
use Faoxima\Telegram\Support\InfoCardRenderer;
use Faoxima\Telegram\Support\Replies;
use Faoxima\Telegram\Support\SubscriptionQr;
use PDO;
use Throwable;

final class AdminSubscriptions
{
    private const LINK_PREFIX = 'sadm_link:';

    public static function linkCallback(string $invoiceId): string
    {
        $key = preg_match('/^[A-Za-z0-9_-]{1,54}$/D', $invoiceId)
            ? $invoiceId : '~' . substr(hash('sha256', $invoiceId), 0, 24);
        return self::LINK_PREFIX . $key;
    }

    public static function handleLink(?PDO $pdo, TelegramAccess $access, string $role, array $update): bool
    {
        $callback = $update['callback_query'] ?? [];
        $data = (string) ($callback['data'] ?? '');
        if (!str_starts_with($data, self::LINK_PREFIX)) {
            return false;
        }

        $chat = (string) $access->senderId;
        if ($role !== 'administrator' || !AdminBackButton::isPrivateChat($chat, $update)) {
            telegram('answerCallbackQuery', ['callback_query_id' => $callback['id'],
                'text' => 'دریافت لینک در گفت‌وگوی خصوصی مدیران در دسترس است.', 'show_alert' => true]);
            return true;
        }

        telegram('answerCallbackQuery', ['callback_query_id' => $callback['id']]);
        $key = substr($data, strlen(self::LINK_PREFIX));
        if ($pdo === null || !preg_match('/^(?:[A-Za-z0-9_-]{1,54}|~[0-9a-f]{24})$/D', $key)) {
            sendmessage($chat, 'دریافت لینک ممکن نشد. جزئیات اشتراک را دوباره باز کنید.');
            return true;
        }

        $lookup = $key[0] === '~' ? 'LEFT(SHA2(id_invoice, 256), 24) = ?' : 'id_invoice = ? AND BINARY id_invoice = ?';
        $query = $pdo->prepare("SELECT id_invoice, username, Service_location FROM invoice WHERE $lookup AND "
            . ServiceSearch::ADMIN_STATUS . ' LIMIT 2');
        $query->execute($key[0] === '~' ? [substr($key, 1)] : [$key, $key]);
        $invoices = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($invoices) !== 1) {
            sendmessage($chat, 'اشتراک در دسترس نیست یا حذف شده است.');
            return true;
        }

        $invoice = $invoices[0];
        if (empty($invoice['username']) || empty($invoice['Service_location'])) {
            sendmessage($chat, 'اطلاعات اتصال این اشتراک ثبت نشده است.');
            return true;
        }

        try {
            $live = PanelSetup::rxEnsureManagePanel()?->DataUser(
                $invoice['Service_location'], $invoice['username'], 'links', $invoice['id_invoice']
            );
        } catch (Throwable $error) {
            error_log('[admin subscription link] Panel lookup failed ' . $error::class);
            $live = null;
        }
        $link = ServiceDelivery::rxNormalizeSubscriptionUrl(trim((string) ($live['subscription_url'] ?? '')));
        if (empty($live['status']) || $live['status'] === 'Unsuccessful' || !ServiceDelivery::rxValidSubscriptionUrl($link)) {
            sendmessage($chat, 'لینک فعلی از پنل دریافت نشد. جزئیات اشتراک را به‌روزرسانی و دوباره تلاش کنید.');
            return true;
        }

        $name = htmlspecialchars($invoice['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $caption = "\u{200F}🔗 <b>لینک اشتراک</b>\n\u{200F}👤 <code>$name</code>\n\n<code>"
            . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>';
        $qrDisabled = InfoCardRenderer::isQrDisabled();
        if ($qrDisabled || !SubscriptionQr::send($chat, $link, $caption, $delivery)) {
            $notice = $qrDisabled ? 'کیوآرکد در تنظیمات ربات غیرفعال است.' : 'ارسال کیوآرکد کامل نشد. می‌توانید دوباره تلاش کنید.';
            $fallback = ($delivery['text_state'] ?? null) === 'confirmed' ? $notice : $caption . "\n\n\u{200F}" . $notice;
            sendmessage($chat, $fallback, null, 'HTML');
        }
        return true;
    }

    public static function showMenu($chat): void
    {
        Steps::step('home', $chat);
        NavParents::rxNavSetState($chat, 'subscriptions');
        Replies::nm_adminInstantReply($chat, '📦 <b>مدیریت اشتراک‌ها</b>', ['inline_keyboard' => [
            [SubscriptionTable::button('🔎 جستجوی اشتراک', 'subadmin_search')],
            [
                SubscriptionTable::button('📋 فهرست اشتراک‌ها', 'sadm:all:recent:d:1'),
                SubscriptionTable::button('🎁 حجم یا زمان همگانی', 'voloume_or_day_all'),
            ],
            [SubscriptionTable::button('🟢 اشتراک‌های آنلاین', 'sadm:online:recent:d:1')],
            [SubscriptionTable::button('⌛ اشتراک‌های رو به اتمام', 'sadm:ending:days_remaining:a:1')],
            [SubscriptionTable::button('🔴 اشتراک‌های منقضی‌شده', 'sadm:expired:recent:d:1')],
            [AdminBackButton::button('adm_hub_main')],
        ]], 'HTML');
    }

    public static function handle(PDO $pdo, $chat, $message, string $callback): bool
    {
        $back = [AdminBackButton::button('subadmin')];
        if ($callback === 'subadmin') {
            self::showMenu($chat);
            return true;
        }
        if ($callback === 'subadmin_search') {
            Steps::step('subscription_search', $chat);
            Editmessagetext($chat, $message, 'نام اشتراک، شناسهٔ اشتراک یا لینک اشتراک را بفرستید.', json_encode(['inline_keyboard' => [$back]]), 'HTML');
            return true;
        }
        if (!preg_match('/^sadm:(all|online|ending|expired):(recent|username|remaining_bytes|days_remaining):[ad]:[1-9][0-9]{0,6}$/D', $callback, $match)) {
            return false;
        }
        $filter = $match[1];
        $title = match ($filter) {
            'online' => 'اشتراک‌های آنلاین',
            'ending' => 'اشتراک‌های رو به اتمام',
            'expired' => 'اشتراک‌های منقضی‌شده',
            default => 'همهٔ اشتراک‌ها',
        };
        [$scope, $params, $unavailable] = $filter === 'online'
            ? ServiceSearch::onlineScope($pdo)
            : [ServiceSearch::adminListScope($filter), [], 0];
        $summary = match (true) {
            $unavailable > 0 => "\nوضعیت اتصال $unavailable پنل در دسترس نیست.",
            $filter === 'ending' => "\nاشتراک فعال با حداکثر ۵ روز یا کمتر از ۱ گیگابایت مانده.",
            $filter === 'expired' => "\nاشتراک‌هایی که زمان یا حجمشان تمام شده است.",
            default => '',
        };
        Steps::step('home', $chat);
        NavParents::rxNavSetState($chat, 'subscriptions');
        SubscriptionTable::show($pdo, $chat, $message, $callback, 'sadm:' . $filter, $title, $scope, $params,
            static fn(array $row, string $returnTo): string => SubscriptionTable::adminDetails($row['id_invoice'], $returnTo),
            [[SubscriptionTable::button('🔎 جستجوی اشتراک', 'subadmin_search')], $back], true, true, $summary);
        return true;
    }
}
