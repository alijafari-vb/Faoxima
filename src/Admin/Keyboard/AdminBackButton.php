<?php

declare(strict_types=1);

namespace Faoxima\Admin\Keyboard;

final class AdminBackButton
{
    public static function button(string $callback = 'backmenu'): array
    {
        return ['text' => '↩️ بازگشت', 'callback_data' => $callback, 'style' => 'primary', '_rxkeep' => true];
    }

    public static function inScope(mixed $chatId): bool
    {
        return isset($GLOBALS['fx_admin_navigation_chat']) && (string) $chatId === $GLOBALS['fx_admin_navigation_chat'];
    }

    public static function isPrivateChat(mixed $chatId, array $update): bool
    {
        $chat = $update['callback_query']['message']['chat'] ?? $update['message']['chat'] ?? [];
        return ($chat['type'] ?? '') === 'private' && (string) ($chat['id'] ?? '') === (string) $chatId;
    }

    public static function isBack(array $button): bool
    {
        if (isset($button['url']) || isset($button['web_app']) || isset($button['login_url'])) {
            return false;
        }
        $callback = (string) ($button['callback_data'] ?? '');
        if (in_array($callback, ['backmenu', 'backadmin', 'adm_backmenu', 'adm_hub_main', 'backuser', 'admin_back'], true)
            || preg_match('/(?:^|[_:])(?:backmenu|backadmin|stepback)(?:$|[_:])/', $callback) === 1) {
            return true;
        }
        $text = (string) ($button['text'] ?? '');
        return preg_match('/\A[^\p{L}\p{N}]*(?:بازگشت(?=\s*(?:$|به\s|مرحله\s))|برگشت(?=\s*(?:$|به\s))|مرحله\S*\s+قبل|منوی مدیریت\s*$)/u', $text) === 1;
    }

    public static function ensure(array $keyboard): array
    {
        $inline = array_key_exists('inline_keyboard', $keyboard);
        $key = $inline ? 'inline_keyboard' : 'keyboard';
        if (empty($keyboard[$key]) || !is_array($keyboard[$key])) {
            return $keyboard;
        }
        foreach ($keyboard[$key] as $row) {
            foreach ((array) $row as $button) {
                if (!is_array($button) || !self::isBack($button)) {
                    continue;
                }
                $callback = (string) ($button['callback_data'] ?? '');
                $text = (string) ($button['text'] ?? '');
                // A dashboard shortcut can coexist with the return to the parent screen.
                if (!(in_array($callback, ['', 'backadmin', 'adm_hub_main'], true)
                    && str_contains($text, 'مدیریت'))) {
                    return $keyboard;
                }
            }
        }
        $keyboard[$key][] = [$inline ? self::button() : ['text' => $GLOBALS['textbotlang']['Admin']['backmenu'] ?? '▶️ بازگشت به منوی قبل']];
        return $keyboard;
    }
}
