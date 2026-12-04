<?php

namespace Faoxima\Admin\Keyboard;

use Faoxima\Admin\Telegram\Handlers\ManualSaleConversation;
use Faoxima\Telegram\Keyboard\LayoutFunctions;

final class AdminDashboardMenu
{
    public static function build($role, array $textbotlang, ?array $_rx_adm_styles, ?array $_rx_rol_styles): ?string
    {
        if ($role === "administrator") {
            return LayoutFunctions::rx_kb_encode([
                [['text' => '🧾 فروش دستی', 'callback_data' => ManualSaleConversation::CALLBACK_PREFIX . 'menu',
                    'style' => 'success', '_rxkeep' => true]],
                [self::button('👥 مدیریت کاربران', 'admin_usershub', $_rx_adm_styles)],
                [
                    self::button('📦 مدیریت اشتراک‌ها', 'subadmin', $_rx_adm_styles),
                    self::button('🧾 مدیریت سفارش‌ها', 'adm_orders', $_rx_adm_styles),
                ],
                [self::button('🖥 مدیریت پنل‌ها و سرورها', 'admin_panels', $_rx_adm_styles)],
                [
                    self::button('📊 آمار ربات', 'admin_status', $_rx_adm_styles),
                    self::button('⚙️ تنظیمات ربات', 'adm_settings_hub', $_rx_adm_styles),
                ],
                [AdminBackButton::button('backuser')],
            ], true);
        }
        if ($role === "Seller") {
            return \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_encode([
                [\Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $textbotlang['Admin']['Status']['btn'], 'callback_data' => 'seller_status'], 'seller_status', $_rx_rol_styles)],
                [\Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => "👤 مدیریت کاربر", 'callback_data' => 'seller_users'], 'seller_users', $_rx_rol_styles)],
                [\Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $textbotlang['users']['backbtn'], 'callback_data' => 'seller_back'], 'seller_back', $_rx_rol_styles)]
            ]);
        }
        if ($role === "support") {
            return \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_encode([
                [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => "👤 مدیریت کاربر", 'callback_data' => 'support_users'], 'support_users', $_rx_rol_styles),
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => "👁‍🗨 جستجو کاربر", 'callback_data' => 'support_search'], 'support_search', $_rx_rol_styles)
                ],
                [\Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $textbotlang['users']['backbtn'], 'callback_data' => 'support_back'], 'support_back', $_rx_rol_styles)]
            ]);
        }
        return null;
    }

    public static function settings(): string
    {
        return LayoutFunctions::rx_kb_encode([
            [self::button('🚦 آمادگی فروش', 'admin_readiness')],
            [self::button('💳 تنظیمات مالی', 'admin_finance'), self::button('🛒 تنظیمات فروشگاه', 'admin_shop')],
            [self::button('📚 تنظیمات آموزش', 'admin_help'), self::button('🎧 تنظیمات پشتیبانی', 'admin_support')],
            [self::button('📢 تنظیمات کانال', 'admin_channelhub')],
            [self::button('🛠 تنظیمات فنی و ربات', 'admin_settings')],
            [self::button('👮 تنظیمات ادمین', 'set_adminmgr')],
            [AdminBackButton::button('adm_hub_main')],
        ], true);
    }

    public static function section(string $callback): ?string
    {
        return match ($callback) {
            'adm_settings_hub' => 'settings_hub',
            'admin_status', 'adm_stats_home' => 'statistics',
            'admin_usershub', 'admin_users', 'backlistuser' => 'usershub',
            'adm_orders' => 'orders',
            'subadmin' => 'subscriptions',
            'admin_panels' => 'panels',
            'admin_finance' => 'finance',
            'admin_shop' => 'shop',
            'admin_help' => 'help',
            'admin_support' => 'support',
            'admin_channelhub' => 'channelhub',
            'admin_settings' => 'settings',
            default => null,
        };
    }

    private static function button(string $label, string $callback, ?array $styles = null): array
    {
        return LayoutFunctions::rx_kb_style(['text' => $label, 'callback_data' => $callback], $callback, $styles);
    }
}
