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
            [SubscriptionTable::button('همهٔ اشتراک‌ها', 'sadm:all:recent:d:1')],
            [SubscriptionTable::button('اشتراک‌های آنلاین', 'sadm:online:recent:d:1')],
            [SubscriptionTable::button('جستجوی اشتراک', 'subadmin_search')],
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
        if (!preg_match('/^sadm:(all|online):(recent|username|remaining_bytes|days_remaining):[ad]:[1-9][0-9]{0,6}$/D', $callback, $match)) {
            return false;
        }
        $online = $match[1] === 'online';
        [$scope, $params, $unavailable] = $online ? ServiceSearch::onlineScope($pdo) : [ServiceSearch::ADMIN_STATUS, [], 0];
        $summary = $unavailable > 0 ? "\nوضعیت اتصال $unavailable پنل در دسترس نیست." : '';
        $back[] = SubscriptionTable::button('جستجوی اشتراک', 'subadmin_search');
        Steps::step('home', $chat);
        SubscriptionTable::show($pdo, $chat, $message, $callback, 'sadm:' . $match[1],
            $online ? 'اشتراک‌های آنلاین' : 'همهٔ اشتراک‌ها', $scope, $params,
            static fn(array $row, string $returnTo): string => SubscriptionTable::adminDetails($row['id_invoice'], $returnTo),
            [$back], true, true, $summary);
        return true;
    }
}
