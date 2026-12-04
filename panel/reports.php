<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
require_once dirname(__DIR__) . '/jdf.php';

$error = '';
$data = null;
try {
    $filter = PanelReport::filters($_GET);
    $showRecords = ($_GET['view'] ?? '') === 'records' && !isset($_GET['download']);
    $recordPage = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT);
    $data = PanelReport::load($pdo, $filter, $showRecords ? max(1, (int) $recordPage) : null);
    if (($_GET['download'] ?? null) === 'csv') {
        PanelReport::downloadCsv($filter, $data);
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
    $filter = PanelReport::filters(array_intersect_key($_GET, ['tab' => true]));
} catch (Throwable $exception) {
    error_log('[panel reports] ' . $exception->getMessage());
    $error = 'دریافت گزارش ممکن نشد. دوباره تلاش کنید.';
    $filter = $filter ?? PanelReport::filters([]);
}
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$number = static fn ($value): string => Pagination::fx_persian_num(number_format((float) $value));
$day = static fn (DateTimeImmutable $value): string => jdate('Y/m/d', $value->getTimestamp());
$displayPeriod = $error !== '' && ($_GET['period'] ?? null) === 'custom' ? 'custom' : $filter['period'];
$activeFilters = ['tab' => $filter['tab'], 'kind' => $filter['kind'], 'dimension' => $filter['dimension']];
if ($filter['tab'] === 'manual_sales') {
    $activeFilters['manual_view'] = $filter['manual_view'];
}
$unit = ($data['amountLabel'] ?? '') !== '';
$rangeLabel = $day($filter['from']) . ' تا ' . $day($filter['to']);
$periodLinks = ['period' => $filter['period'], 'from' => $filter['from']->format('Y-m-d'), 'to' => $filter['to']->format('Y-m-d')];
$reportLink = static fn (array $extra): string => 'reports.php?' . http_build_query($extra + $periodLinks);
$overview = [
    ['تعداد ثبت‌ها', $data['all']['quantity'] ?? 0, 'list', false],
    ['کاربران یکتا', $data['all']['members'] ?? 0, 'users', false],
];
if ($unit) {
    $overview[] = [$data['amountLabel'], $data['all']['net'], 'wallet', true];
    if (in_array($filter['tab'], ['sales', 'wallet'], true) || (int) $data['all']['outgoing'] > 0) {
        $overview[] = ['مبالغ کاهشی', $data['all']['outgoing'], 'arrow-down', true];
    }
}
$trend = [];
if ($data !== null) {
    $monthly = $filter['from']->diff($filter['to'])->days > 45;
    $interval = new DateInterval($monthly ? 'P1M' : 'P1D');
    $start = $monthly ? $filter['from']->modify('first day of this month') : $filter['from'];
    $length = $monthly ? 12 + 1 : 46;
    for ($cursor = $start; $cursor <= $filter['to'] && count($trend) < $length; $cursor = $cursor->add($interval)) {
        $trend[$cursor->format($monthly ? 'Y-m' : 'Y-m-d')] = ['date' => $cursor, 'count' => 0, 'amount' => 0];
    }
    foreach ($data['trend'] as $entry) {
        $key = $monthly ? substr($entry['bucket'], 0, 7) : $entry['bucket'];
        if (isset($trend[$key])) {
            $trend[$key]['count'] += (int) $entry['quantity'];
            $trend[$key]['amount'] += (float) $entry['amount'];
        }
    }
}
$peak = $trend === [] ? 1 : max(1, max(array_column($trend, 'count')));
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>گزارش‌ها و تحلیل | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=workspace1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=4">
    <script src="js/theme.js?v=workspace1" defer></script>
    <script src="js/admin-workspace.js?v=1" defer></script>
</head>
<body>
<div id="container">
    <?php require __DIR__ . '/header.php'; ?>
    <main id="main-content"><div class="wrapper aw">
        <header class="aw-hero">
            <div class="aw-hero__identity"><span class="aw-hero__mark"><?= Icons::icon('chart-bar') ?></span>
                <div><h1>گزارش‌ها و تحلیل</h1><p>عملکرد فروش، پرداخت‌ها و کاربران در بازهٔ انتخابی</p></div>
            </div>
            <div class="aw-filter__actions">
                <div class="aw-hero__meta"><?= Icons::icon('clock') ?><bdi><?= $escape($rangeLabel) ?></bdi></div>
                <?php if ($data !== null): ?>
                    <a class="btn btn-outline" href="<?= $escape($reportLink(['download' => 'csv'] + $activeFilters)) ?>"><?= Icons::icon('download') ?> خروجی CSV</a>
                <?php endif; ?>
            </div>
        </header>
        <nav class="aw-tabs" aria-label="نوع گزارش">
            <?php foreach (PanelReport::TABS as $key => $label): ?>
                <a href="<?= $escape($reportLink(['tab' => $key])) ?>"<?= $filter['tab'] === $key ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </nav>

        <form class="aw-card aw-filter" method="get" action="reports.php" aria-label="فیلترهای گزارش">
            <input type="hidden" name="tab" value="<?= $escape($filter['tab']) ?>">
            <?php if ($filter['tab'] === 'manual_sales'): ?>
                <label>نوع گزارش فروش دستی
                    <select name="manual_view" data-native-select>
                        <?php foreach (PanelReport::MANUAL_VIEWS as $key => $label): ?>
                            <option value="<?= $escape($key) ?>"<?= $filter['manual_view'] === $key ? ' selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <label>بازهٔ گزارش
                <select name="period" data-report-period data-native-select>
                    <?php foreach (PanelReport::PRESETS as $key => $label): ?>
                    <option value="<?= $escape($key) ?>"<?= $displayPeriod === (string) $key ? ' selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label data-report-custom>از تاریخ <input name="from" dir="ltr" maxlength="10" value="<?= $escape(is_string($_GET['from'] ?? null) && $error !== '' ? $_GET['from'] : $day($filter['from'])) ?>" placeholder="۱۴۰۵/۰۹/۰۱"></label>
            <label data-report-custom>تا تاریخ <input name="to" dir="ltr" maxlength="10" value="<?= $escape(is_string($_GET['to'] ?? null) && $error !== '' ? $_GET['to'] : $day($filter['to'])) ?>" placeholder="۱۴۰۵/۰۹/۳۰"></label>
            <?php if ($data !== null): ?>
                <?php if ($filter['tab'] !== 'users'): ?>
                    <label><?= $escape($data['kindLabel']) ?>
                        <select name="kind" data-native-select>
                            <option value="">همه</option>
                            <?php foreach ($data['kindOptions'] as $key => $label): ?>
                                <option value="<?= $escape($key) ?>"<?= $filter['kind'] === (string) $key ? ' selected' : '' ?>><?= $escape($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <label><?= $escape($data['dimensionLabel']) ?>
                    <select name="dimension" data-native-select>
                        <option value="">همه</option>
                        <?php foreach ($data['options'] as $option): ?>
                            <option value="<?= $escape($option['dimension']) ?>"<?= $filter['dimension'] === $option['dimension'] ? ' selected' : '' ?>><?= $escape($option['dimension']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <div class="aw-filter__actions"><button type="submit" class="btn btn-primary"><?= Icons::icon('filter') ?> اعمال فیلتر</button>
                <a class="btn btn-outline" href="reports.php?tab=<?= $escape($filter['tab']) ?>">پاک‌کردن</a></div>
        </form>

        <?php if ($error !== ''): ?>
            <p class="aw-notice aw-notice--error" role="alert"><?= $escape($error) ?></p>
        <?php elseif ($data !== null): ?>
            <div class="aw-metrics">
                <?php foreach ($overview as [$label, $value, $icon, $money]): ?>
                    <div class="aw-card aw-metric"><span class="aw-metric__icon"><?= Icons::icon($icon) ?></span>
                        <div><span class="aw-metric__label"><?= $escape($label) ?></span>
                            <strong><bdi><?= $number($value) ?></bdi><?php if ($money): ?> <small>تومان</small><?php endif; ?></strong></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ((int) $data['all']['quantity'] === 0): ?>
                <p class="aw-notice" role="status">برای بازه و فیلتر انتخاب‌شده داده‌ای ثبت نشده است.</p>
            <?php else: ?>
                <?php if ($data['records'] === null): ?>
                    <a class="btn btn-outline" href="<?= $escape($reportLink(['view' => 'records'] + $activeFilters)) ?>#report-records"><?= Icons::icon('list') ?> ردیف‌های تشکیل‌دهندهٔ گزارش</a>
                <?php else: $records = $data['records']; ?>
                    <section class="aw-card aw-report-card" id="report-records">
                        <header class="aw-card__head"><h2>ردیف‌های گزارش</h2>
                            <a class="text-link" href="<?= $escape($reportLink($activeFilters)) ?>">بستن جزئیات</a></header>
                        <div class="aw-table-wrap"><table class="aw-table aw-records">
                            <thead><tr><th>زمان</th><th>نوع و مرجع ثبت</th><th>کاربر</th><?php if ($unit): ?><th>مبلغ (تومان)</th><?php endif; ?></tr></thead>
                            <tbody><?php foreach ($records['rows'] as $entry):
                                $reference = (string) $entry['reference'];
                                $source = match ($filter['tab']) {
                                    'sales' => in_array($entry['kind'], ['purchase','refund'], true)
                                        ? 'invoice.php?q=' . rawurlencode('order:' . $reference)
                                        : 'service.php?q=' . rawurlencode('operation:' . $reference),
                                    'payments' => 'payment.php?q=' . rawurlencode('payment:' . $reference),
                                    'users' => 'user.php?id=' . rawurlencode($reference),
                                    default => '',
                                };
                            ?>
                                <tr><td data-label="زمان"><bdi><?= $escape(jdate('Y/m/d H:i', (int) $entry['event_at'])) ?></bdi></td>
                                    <td data-label="نوع و مرجع"><?= $escape($data['kindOptions'][$entry['kind']] ?? $entry['kind']) ?> · <?php if ($source !== '' && $reference !== ''): ?>
                                        <a href="<?= $escape($source) ?>"><bdi><?= $escape($reference) ?></bdi></a>
                                    <?php else: ?><bdi><?= $escape($reference ?: '—') ?></bdi><?php endif; ?></td>
                                    <td data-label="کاربر"><?php if (ctype_digit((string) $entry['member_id'])): ?>
                                        <a href="user.php?id=<?= rawurlencode($entry['member_id']) ?>"><bdi><?= $escape($entry['member_id']) ?></bdi></a>
                                    <?php else: ?>—<?php endif; ?></td>
                                    <?php if ($unit): ?><td data-label="تومان"><bdi><?= $number($entry['amount']) ?></bdi></td><?php endif; ?></tr>
                            <?php endforeach; ?></tbody>
                        </table></div>
                        <?= Pagination::fx_pager_html($records['page'], $records['pages'], (int) $data['all']['quantity'], count($records['rows']), 'reports.php', ['view' => 'records'] + $activeFilters + $periodLinks, pageSize: $records['pageSize']) ?>
                    </section>
                <?php endif; ?>
                <section class="aw-card aw-report-card" aria-labelledby="trend-title">
                    <div class="aw-card__head"><div><h2 id="trend-title">روند <?= $monthly ? 'ماهانهٔ میلادی' : 'روزانه' ?></h2>
                        <p>تعداد ثبت‌ها در هر <?= $monthly ? 'ماه' : 'روز' ?>، بر اساس زمان تهران</p></div></div>
                    <div class="aw-chart" aria-hidden="true">
                        <?php foreach ($trend as $point): ?>
                            <span class="aw-chart__column" title="<?= $escape($day($point['date'])) ?> • <?= $number($point['count']) ?>" style="--level:<?= round($point['count'] / $peak * 100, 2) ?>%"><i></i></span>
                        <?php endforeach; ?>
                    </div>
                    <div class="aw-chart__axis" aria-hidden="true"><span><bdi><?= $escape($day($filter['from'])) ?></bdi></span><span><bdi><?= $escape($day($filter['to'])) ?></bdi></span></div>
                    <details class="aw-trend-data"><summary>جدول روند</summary>
                        <div class="aw-table-wrap"><table class="aw-table">
                            <thead><tr><th>تاریخ</th><th>تعداد</th><?php if ($unit): ?><th>گردش مبلغ (تومان)</th><?php endif; ?></tr></thead>
                            <tbody><?php foreach ($trend as $point): ?><tr><td><bdi><?= $escape($monthly ? $point['date']->format('Y-m') : $day($point['date'])) ?></bdi></td><td><?= $number($point['count']) ?></td>
                                <?php if ($unit): ?><td><bdi><?= $number($point['amount']) ?></bdi></td><?php endif; ?></tr><?php endforeach; ?></tbody>
                        </table></div>
                    </details>
                </section>
                <div class="aw-report-grid">
                    <?php foreach ([['تفکیک گزارش', $data['groups'], 'label'], [$data['dimensionLabel'], $data['details'], 'dimension']] as [$title, $rows, $column]): ?>
                    <section class="aw-card aw-report-card">
                        <div class="aw-card__head"><h2><?= $escape($title) ?></h2></div>
                        <div class="aw-table-wrap"><table class="aw-table">
                            <thead><tr><th>عنوان</th><th>تعداد</th><?php if ($unit): ?><th>مبلغ (تومان)</th><?php endif; ?></tr></thead>
                            <tbody>
                            <?php foreach ($rows as $item): ?><tr>
                                <td><?php if ($column === 'dimension' && $item[$column] !== null): ?>
                                    <a href="<?= $escape($reportLink(['dimension' => $item[$column]] + $activeFilters)) ?>"><?= $escape($item[$column]) ?></a>
                                    <?php elseif ($column === 'label' && $filter['tab'] !== 'users'): ?>
                                    <a href="<?= $escape($reportLink(['kind' => $item['kind']] + $activeFilters)) ?>"><?= $escape($item[$column]) ?></a>
                                    <?php else: ?><?= $escape($item[$column] ?? 'ثبت‌نشده') ?><?php endif; ?>
                                </td>
                                <td><?= $number($item['quantity']) ?></td>
                                <?php if ($unit): ?><td><bdi><?= $number($item['amount']) ?></bdi></td><?php endif; ?>
                            </tr><?php endforeach; ?>
                            </tbody>
                        </table></div>
                    </section>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($filter['tab'] === 'sales'): ?>
                <p class="aw-note">فروش خالص حاصل خرید، تمدید و خرید حجم و زمان پس از کسر بازگشت وجه است. فیلتر موقعیت از موقعیت فعلی اشتراک استفاده می‌کند و موقعیتِ سفارش‌های حذف‌شده ممکن است ثبت نشده باشد.</p>
            <?php elseif ($filter['tab'] === 'payments'): ?>
                <p class="aw-note">مبلغ دریافت فقط پرداخت‌های تأییدشدهٔ ثبت‌شده است. این مبلغ با فروش اشتراک یا گردش کیف پول جمع نمی‌شود.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div></main>
</div>
</body>
</html>
