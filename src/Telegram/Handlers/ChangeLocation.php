<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Handlers;

use Faoxima\Core\Database\Db;
use Faoxima\Services\Subscriptions\RelocationPolicy;
use Faoxima\Services\Subscriptions\SubscriptionRelocation;
use PDO;

final class ChangeLocation
{
    public static function handle(object $provider, PDO $pdo, array $match, string $actor, int|string|null $messageId,
        string $route, array $user, array $setting): void
    {
        $user['id'] = $actor;
        $draft = json_decode((string) ($user['Processing_value_one'] ?? ''), true);
        $order = $route === 'location_start' ? ($match[1] ?? '') : ($draft['invoice'] ?? '');
        $select = $pdo->prepare('SELECT * FROM invoice WHERE id_invoice = ? AND id_user = ?');
        $select->execute([$order, $actor]);
        $invoice = $select->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) {
            sendmessage($actor, 'اشتراک پیدا نشد. از فهرست اشتراک‌ها دوباره شروع کنید.', null, 'HTML');
            return;
        }
        $source = Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select', ['cache' => false]);
        $back = [['text' => 'بازگشت به اشتراک', 'callback_data' => 'product_' . $order]];
        $reply = static function (string $text, array $buttons = []) use ($actor, $messageId, $back): void {
            $buttons[] = $back;
            $markup = json_encode(['inline_keyboard' => $buttons], JSON_UNESCAPED_UNICODE);
            if ($messageId === null) {
                sendmessage($actor, $text, $markup, 'HTML');
                return;
            }
            Editmessagetext($actor, $messageId, $text, $markup, 'HTML');
        };
        if (!is_array($source) || RelocationPolicy::quote($setting, $user, [])['limit_left'] === 0) {
            $reply('تغییر موقعیت برای این اشتراک در دسترس نیست یا سهمیهٔ شما تمام شده است.');
            return;
        }
        if ($route === 'location_start') {
            $destinations = RelocationPolicy::destinations($pdo, $source, $user, false);
            $buttons = array_map(static fn (array $panel): array => [[
                'text' => $panel['name_panel'] . ' · ' . self::price(RelocationPolicy::quote($setting, $user, $panel)['price']),
                'callback_data' => 'changelocselectlo-' . $panel['code_panel'],
            ]], $destinations);
            Db::update('user', 'Processing_value_one', json_encode(['invoice' => $order, 'issued' => time()], JSON_THROW_ON_ERROR), 'id', $actor);
            $reply($buttons === [] ? 'موقعیت قابل انتقال پیدا نشد.' : 'موقعیت جدید اشتراک را انتخاب کنید.', $buttons);
            return;
        }
        if (!is_array($draft) || ($draft['invoice'] ?? '') !== $order || time() - (int) ($draft['issued'] ?? 0) > 600) {
            $reply('این درخواست منقضی شد. از جزئیات اشتراک جابه‌جایی را دوباره شروع کنید.');
            return;
        }

        $code = $route === 'location_select' ? $match[1] : ($draft['code'] ?? '');
        $target = Db::select('marzban_panel', '*', 'code_panel', $code, 'select', ['cache' => false]);
        if (!is_array($target) || !RelocationPolicy::allows($source, $target, $user, false)) {
            $reply('این موقعیت برای جابه‌جایی در دسترس نیست.');
            return;
        }
        $quote = RelocationPolicy::quote($setting, $user, $target);
        if ($route === 'location_select') {
            $draft['code'] = $code;
            $draft['price'] = $quote['price'];
            $draft['source'] = $source['name_panel'];
            $draft['confirmation'] = bin2hex(random_bytes(8));
            Db::update('user', 'Processing_value_one', json_encode($draft, JSON_THROW_ON_ERROR), 'id', $actor);
            $reply('مقصد ' . htmlspecialchars($target['name_panel'], ENT_QUOTES, 'UTF-8') . "\n"
                . 'هزینهٔ نهایی ' . self::price($quote['price']) . "\n"
                . 'پس از انتقال، کانفیگ جدید را از جزئیات اشتراک دریافت کنید.', [[
                    ['text' => 'تأیید تغییر موقعیت', 'callback_data' => 'confirmchangeloccha_' . $draft['confirmation']],
                ]]);
            return;
        }
        if (!hash_equals((string) ($draft['confirmation'] ?? ''), (string) ($match[1] ?? ''))
            || ($draft['price'] ?? null) !== $quote['price'] || ($draft['source'] ?? '') !== $source['name_panel']) {
            $reply('موقعیت یا هزینه تغییر کرده است. از جزئیات اشتراک دوباره پیش‌نمایش بگیرید.');
            return;
        }
        $remote = $provider->DataUser($source['name_panel'], $invoice['username'], 'links', $order);
        $payload = RelocationPolicy::provisioning($pdo, $invoice, $user, $target, is_array($remote) ? $remote : []);
        if (isset($payload['error'])) {
            $reply($payload['error']);
            return;
        }
        $result = SubscriptionRelocation::move($pdo, $provider, $invoice, $user, $source, $target, $payload, $quote['price'], $setting);
        if (isset($result['error'])) {
            $buttons = [];
            if (!isset($result['operation_id']) && $result['error'] === SubscriptionRelocation::INSUFFICIENT) {
                $buttons[] = [['text' => 'شارژ کیف پول', 'callback_data' => 'Add_Balance']];
            }
            $reply($result['error'], $buttons);
            return;
        }
        $completed = 'موقعیت اشتراک تغییر کرد. شمارهٔ پیگیری <code>' . $result['operation_id'] . '</code>.';
        $links = [];
        $subscription = $result['result']['subscription_url'] ?? '';
        if (($target['sublink'] ?? '') === 'onsublink' && \Faoxima\Services\Delivery\ServiceDelivery::rxValidSubscriptionUrl($subscription)) {
            $links[] = $subscription;
        }
        if (($target['config'] ?? '') === 'onconfig' && is_array($result['result']['configs'] ?? null)) {
            $links = array_merge($links, array_filter($result['result']['configs'], 'is_string'));
        }
        $connections = htmlspecialchars(implode("\n", array_unique($links)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($connections !== '' && mb_strlen($connections) < 3000) {
            $completed .= "\n\n<code>" . $connections . '</code>';
        } else {
            $completed .= ' برای دریافت کانفیگ به جزئیات اشتراک برگردید.';
        }
        $reply($completed);
    }

    private static function price(int $amount): string
    {
        return $amount === 0 ? 'رایگان' : number_format($amount) . ' تومان';
    }
}
