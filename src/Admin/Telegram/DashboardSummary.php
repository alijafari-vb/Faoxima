<?php

declare(strict_types=1);

namespace Faoxima\Admin\Telegram;

use DateTimeImmutable;
use DateTimeZone;
use Faoxima\Admin\Reporting\PanelReport;
use PDO;

final class DashboardSummary
{
    public static function periods(DateTimeImmutable $now): array
    {
        require_once dirname(__DIR__, 3) . '/jdf.php';
        $day = $now->setTimezone(new DateTimeZone('Asia/Tehran'))->setTime(0, 0);
        [$year, $month] = gregorian_to_jalali((int) $day->format('Y'), (int) $day->format('n'), (int) $day->format('j'));
        [$gy, $gm, $gd] = jalali_to_gregorian($year, $month, 1);
        return [
            'day' => $day,
            'week' => $day->modify('-' . (((int) $day->format('w') + 1) % 7) . ' days'),
            'month' => $day->setDate($gy, $gm, $gd),
        ];
    }

    public static function message(?PDO $pdo, string $role, bool $isPrivate, ?DateTimeImmutable $now = null): string
    {
        if ($role !== 'administrator') {
            return $role === 'Seller' ? '👤 <b>مدیریت نمایندگی</b>' : '🎧 <b>مدیریت پشتیبانی</b>';
        }
        if (!$isPrivate) {
            return '📊 <b>مدیریت ربات</b>' . "\n" . 'خلاصه عملکرد در گفت‌وگوی خصوصی با ربات در دسترس است.';
        }
        $title = '📊 <b>خلاصه عملکرد ربات</b>';
        if ($pdo === null) {
            return $title . "\n" . 'در حال حاضر آمار در دسترس نیست.';
        }
        $now = ($now ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('Asia/Tehran'));
        $periods = self::periods($now);
        $summary = PanelReport::dashboardSummary($pdo, array_map(static fn (DateTimeImmutable $day): int => $day->getTimestamp(), $periods),
            $now->getTimestamp() + 1);
        $headings = ['day' => '☀️ امروز', 'week' => '🗓 این هفته', 'month' => '📆 این ماه'];
        $blocks = [$title];
        foreach ($headings as $key => $label) {
            $period = $summary[$key];
            $start = jdate('j F', $periods[$key]->getTimestamp());
            $blocks[] = "<b>$label</b>" . ($key === 'day' ? '' : ' · از ' . $start)
                . "\n👥 کاربران جدید " . self::number($period['users'])
                . '  ·  🛍 فروش ' . self::number($period['purchases']) . '  ·  🔄 تمدید ' . self::number($period['renewals'])
                . "\n💰 فروش خالص ربات " . self::number($period['net_sales'], true)
                . "\n💳 دریافت ثبت‌شده " . self::number($period['payments'], true)
                . "\n🧾 خالص وصول دستی " . self::number($period['manual_collected'], true);
        }
        return "\u{200F}" . str_replace("\n", "\n\u{200F}", implode("\n\n", $blocks));
    }

    private static function number(mixed $value, bool $toman = false): string
    {
        return $value === null ? '—' : '<b>' . tr_num(number_format((float) $value), 'fa') . '</b>' . ($toman ? ' تومان' : '');
    }
}
