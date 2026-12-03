<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Support;

final class PanelNavigation
{
    private const GROUPS = [
        ['کاربران و پشتیبانی', 'users', [
            ['users.php', 'کاربران', 'users'], ['tickets.php', 'تیکت‌ها', 'message'],
            ['engagement.php', 'عضویت و پشتیبانی', 'users'],
            ['broadcast.php', 'ارسال پیام همگانی', 'paper-plane'], ['discounts.php', 'تخفیف و هدیه', 'gift'],
        ]],
        ['اشتراک و فروش', 'package', [
            ['subscriptions.php', 'اشتراک‌ها', 'package'], ['invoice.php', 'سفارش‌های خرید', 'receipt'],
            ['service.php', 'عملیات اشتراک', 'sliders'], ['cancelService.php', 'درخواست‌ها و بازگشت وجه', 'rotate-left'],
            ['product.php', 'پلن‌ها و قیمت‌گذاری', 'cart-shopping'], ['category.php', 'دسته‌بندی پلن‌ها', 'folder'],
            ['manual_service.php', 'موجودی فروش دستی', 'cart-check'], ['stock.php', 'انبار شبکهٔ ملی', 'package'],
        ]],
        ['مالی و پرداخت', 'wallet', [
            ['manual_sales.php', 'فروش دستی مدیریت', 'cart-check'], ['finance.php', 'تنظیمات پرداخت', 'wallet'],
            ['payment.php', 'تراکنش‌ها', 'credit-card'], ['receipts.php', 'رسیدهای پرداخت', 'receipt'],
            ['forapp.php', 'تطبیق فوراپ', 'credit-card'],
        ]],
        ['گزارش‌ها', 'chart-bar', [
            ['reports.php', 'گزارش‌ها و تحلیل', 'chart-bar'], ['activity.php', 'سوابق فعالیت‌ها', 'clock'],
            ['logviewer.php', 'گزارش خطاها', 'folder'],
        ]],
        ['زیرساخت و امنیت', 'shield-halved', [
            ['providers.php', 'موقعیت‌ها و پنل‌ها', 'server'], ['service_health.php', 'سلامت موقعیت‌ها', 'chart-bar'],
            ['inbound.php', 'اینباندها', 'list'], ['seeting_x_ui.php', 'پیکربندی X-UI', 'sliders'],
            ['operators.php', 'حساب‌های مدیریتی', 'user-shield'],
            ['trust_channel.php', 'کانال اعتماد', 'shield-halved'],
        ]],
        ['ربات و مینی‌اپ', 'gear', [
            ['settings.php', 'تنظیمات عمومی', 'gear'], ['shopsettings.php', 'قابلیت‌های فروشگاه', 'cart-shopping'],
            ['textbot.php', 'متن‌های ربات', 'text'], ['keyboard.php', 'کیبورد اصلی', 'keyboard'],
            ['account_layout.php', 'چیدمان حساب', 'wallet'], ['service_keyboard.php', 'دکمه‌های اشتراک', 'palette'],
            ['appearance.php', 'ظاهر مینی‌اپ و ربات', 'sparkles'], ['banner.php', 'بنر شروع', 'image'],
            ['filenaming.php', 'نام‌گذاری فایل‌ها', 'folder'],
        ]],
    ];

    public static function groups(array $admin, int|string|null $owner): array
    {
        $groups = [];
        foreach (self::GROUPS as [$label, $icon, $items]) {
            $visible = array_filter($items, static fn (array $item): bool => PanelAccess::allows($admin, $item[0], 'GET', $owner));
            if ($visible !== []) {
                $groups[] = [$label, $icon, $visible];
            }
        }
        return $groups;
    }

    public static function search(array $admin, int|string|null $owner, string $query): array
    {
        $query = self::searchText($query);
        if ($query === '') {
            return [];
        }
        $matches = [];
        foreach (self::groups($admin, $owner) as [$group, $icon, $items]) {
            foreach ($items as [$url, $title]) {
                if (str_contains(self::searchText($group . ' ' . $title . ' ' . $url), $query)) {
                    $matches[] = ['title' => $title, 'sub' => $group, 'url' => $url];
                    if (count($matches) === 6) {
                        return $matches;
                    }
                }
            }
        }
        return $matches;
    }

    private static function searchText(string $value): string
    {
        return trim(preg_replace('/[\s‌]+/u', ' ', strtr(strtolower($value), ['ي' => 'ی', 'ك' => 'ک'])) ?? '');
    }

    public static function selected(string $page, string $link): bool
    {
        $parent = ['user.php' => 'users.php', 'productedit.php' => 'product.php', 'miscsettings.php' => 'settings.php'];
        return ($parent[$page] ?? $page) === strtolower($link);
    }

    public static function title(string $page): string
    {
        foreach (self::GROUPS as [$group, $icon, $items]) {
            foreach ($items as [$link, $label]) {
                if (self::selected($page, $link)) {
                    return $label;
                }
            }
        }
        return 'نمای کلی';
    }
}
