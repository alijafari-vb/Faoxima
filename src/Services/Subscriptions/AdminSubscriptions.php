<?php

namespace Faoxima\Services\Subscriptions;

use Faoxima\Admin\Keyboard\AdminBackButton;
use Faoxima\Telegram\Navigation\NavParents;
use Faoxima\Telegram\Navigation\Steps;
use Faoxima\Telegram\Support\Replies;
use PDO;

final class AdminSubscriptions
{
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
