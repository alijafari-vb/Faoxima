<?php

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Core\Support\Formatting;

$activityDirectory = $activityDirectory ?? false;
$activityFixedSource = $activityFixedSource ?? null;
$activityInput = $activityFixedSource === null ? $_GET : ['activity_source' => $activityFixedSource] + $_GET;
$activity = $activityDirectory ? ActivityHistory::directory($pdo, $activityInput) : ActivityHistory::page($pdo, $activityUser, $activityInvoice, $activityInput);
$activityFilters = $activity['filters'];
$escapeActivity = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$activityUrl = static function (array $extras = []) use ($activityPath, $activityScope): string {
    $query = http_build_query($activityScope + $extras, '', '&', PHP_QUERY_RFC3986);
    return $activityPath . ($query === '' ? '' : '?' . $query) . '#activity-history';
};
$activityKinds = ActivityHistory::kinds();
$activityStates = [
    'done' => 'انجام‌شده', 'waiting' => 'در انتظار', 'retry' => 'در انتظار تلاش دوباره',
    'uncertain' => 'نتیجه نامشخص', 'cancel' => 'لغوشده', 'reversed' => 'برگشت داده شد', 'active' => 'فعال', 'Active' => 'فعال', 'block' => 'مسدود',
    'verified' => 'تأییدشده', 'processing' => 'در حال انجام', 'pending' => 'در انتظار', 'unpaid' => 'پرداخت‌نشده',
    'paid' => 'پرداخت‌شده', 'accept' => 'پذیرفته‌شده', 'accepted' => 'پذیرفته‌شده', 'approved' => 'تأییدشده', 'applied' => 'اعمال‌شده',
    'completed' => 'تکمیل‌شده', 'reject' => 'ردشده', 'rejected' => 'ردشده', 'failed' => 'ناموفق', 'cancelled' => 'لغوشده',
    'canceled' => 'لغوشده', 'disabled' => 'غیرفعال', 'disablebyadmin' => 'غیرفعال توسط مدیر',
    'review' => 'در انتظار بررسی', 'manual_review' => 'نیازمند بررسی', 'on_hold' => 'در انتظار اولین اتصال',
    'send_on_hold' => 'در انتظار اولین اتصال', 'end_of_volume' => 'اتمام حجم', 'end_of_time' => 'اتمام زمان',
    'expired' => 'منقضی', 'removebyuser' => 'حذف‌شده', 'removebyadmin' => 'حذف‌شده توسط مدیر', 'refunded' => 'عودت داده‌شده',
];
$activityFieldLabels = [
    'username' => 'نام اشتراک', 'panel' => 'پنل', 'plan' => 'نام پلن', 'volume' => 'حجم', 'volume_unit' => 'واحد حجم',
    'old_volume' => 'حجم قبلی', 'days' => 'روز', 'balance' => 'ماندهٔ کیف پول', 'category' => 'دستهٔ مالی',
    'method' => 'روش', 'operation' => 'نوع', 'policy' => 'سیاست تمدید', 'tracking' => 'شمارهٔ تیکت',
    'trigger' => 'شرط اجرا', 'trigger_at' => 'زمان اجرا', 'wallet_amount' => 'سهم کیف پول', 'external_amount' => 'پرداخت مستقیم',
    'before_bytes' => 'حجم قبلی', 'after_bytes' => 'حجم جدید یا هدف', 'before_expiry' => 'انقضای قبلی', 'after_expiry' => 'انقضای جدید یا هدف',
    'remaining' => 'سهمیهٔ باقی‌مانده', 'enabled' => 'فعال', 'payment_id' => 'شناسهٔ پرداخت', 'referrer' => 'معرف',
    'invitee' => 'کاربر معرفی‌شده', 'Status' => 'وضعیت اشتراک', 'User_Status' => 'وضعیت حساب', 'agent' => 'سطح کاربری',
    'Balance' => 'ماندهٔ کیف پول', 'name_product' => 'نام پلن', 'Volume' => 'حجم', 'Volume_unit' => 'واحد حجم',
    'Service_time' => 'روز', 'Service_location' => 'پنل', 'id_user' => 'شناسهٔ مالک', 'pricediscount' => 'تخفیف',
    'ip_limit' => 'سقف IP', 'hwid_limit' => 'سقف دستگاه', 'register' => 'تاریخ ثبت‌نام', 'limit_usertest' => 'سهمیهٔ تست',
    'expire' => 'انقضای نمایندگی', 'maxbuyagent' => 'سقف بدهی نماینده', 'limitchangeloc' => 'سقف تغییر پنل',
    'status_cron' => 'وضعیت اعلان', 'verify' => 'احراز هویت', 'roll_Status' => 'پذیرش قوانین', 'score' => 'امتیاز',
    'cardpayment' => 'پرداخت کارتی', 'card_verify_bypass' => 'معاف از تأیید کارت', 'auth_exempt' => 'معاف از احراز هویت',
    'symbolic_limit_enabled' => 'محدودیت کاربر', 'symbolic_limit_users' => 'سقف کاربر',
    'rule' => 'سطح مدیریت', 'value' => 'مقدار', 'limit' => 'سقف استفاده', 'limituse' => 'سقف استفاده', 'limitDiscount' => 'سقف استفاده',
    'section' => 'بخش', 'value_type' => 'روش محاسبه', 'price' => 'مقدار',
];
$activityValue = static function (string $key, mixed $value) use ($activityStates): string {
    if (in_array($key, ['before_bytes', 'after_bytes'], true) && is_numeric($value)) {
        return (int) $value === 0 ? 'نامحدود' : Formatting::formatBytes($value);
    }
    if (in_array($key, ['before_expiry', 'after_expiry', 'trigger_at'], true) && is_numeric($value)) {
        return (int) $value === 0 ? 'نامحدود' : jdate('Y/m/d H:i', (int) $value);
    }
    if (in_array($key, ['balance', 'Balance', 'wallet_amount', 'external_amount'], true) && is_numeric($value)) {
        return Pagination::fx_persian_num(number_format((int) $value)) . ' تومان';
    }
    if (($key === 'register' || $key === 'expire') && is_numeric($value) && (int) $value >= 1000000000) {
        return jdate('Y/m/d H:i', (int) $value);
    }
    if (is_bool($value)) {
        return $value ? 'بله' : 'خیر';
    }
    if ($key === 'agent') {
        return ['f' => 'مشتری', 'n' => 'نماینده', 'n2' => 'نمایندهٔ پیشرفته'][(string) $value] ?? (string) $value;
    }
    return ($key === 'Status' || $key === 'User_Status' ? ($activityStates[strtolower((string) $value)] ?? null) : null) ?? (string) $value;
};
$activityChoices = [
    'activity_kind' => ['نوع اقدام', $activityKinds],
    'activity_group' => ['دسته', array_map(static fn (array $entry): string => $entry[0], ActivityHistory::GROUPS)],
    'activity_actor' => ['انجام‌دهنده', ActivityHistory::ACTORS],
    'activity_channel' => ['مسیر ثبت', ActivityHistory::CHANNELS],
    'activity_state' => ['نتیجه', array_map(static fn (array $entry): string => $entry[0], ActivityHistory::OUTCOMES)],
    'activity_source' => ['منبع ثبت', ActivityHistory::SOURCES],
    'activity_phase' => ['مرحله', ActivityHistory::PHASES],
];
$advancedFilters = array_diff_key($activityFilters, array_flip(['activity_q', 'activity_sort']));
if ($activityFixedSource !== null) {
    unset($advancedFilters['activity_source'], $activityChoices['activity_source']);
}
$directoryScope = $activityDirectory ? array_intersect_key($advancedFilters, array_flip(['activity_user', 'activity_order'])) : [];
$filterInput = static function (string $key) use ($activityFilters, $activity, $escapeActivity): string {
    $raw = $_GET[$key] ?? '';
    return $escapeActivity(isset($activity['invalid_filters'][$key]) && is_string($raw)
        ? mb_substr($raw, 0, 200)
        : ($activityFilters[$key] ?? ''));
};
$directoryFilters = $activityFilters;
if ($activityInvoice !== '') {
    $directoryFilters['activity_order'] = $activityInvoice;
} elseif ($activityUser !== '') {
    $directoryFilters['activity_user'] = $activityUser;
}
$directoryUrl = 'activity.php?' . http_build_query($directoryFilters, '', '&', PHP_QUERY_RFC3986) . '#activity-history';
$activityTitle = match (true) {
    $activityDirectory => 'فهرست رویدادها',
    $activityFixedSource === 'wallet_ledger' => 'گردش کیف پول',
    $activityInvoice === '' => 'سوابق فعالیت کاربر',
    default => 'سوابق فعالیت اشتراک',
};
$groupIcons = ['subscription' => 'package', 'finance' => 'coins', 'account' => 'user', '' => 'clock'];
$kindGroups = [];
foreach (ActivityHistory::GROUPS as $key => [, $kinds]) {
    $kindGroups += array_fill_keys(array_keys($kinds), $key);
}
?>
<section class="fx-activity subscription-surface" id="activity-history" aria-labelledby="activity-heading">
    <header class="fx-activity__head">
        <div class="fx-activity__heading">
            <span class="fx-activity__symbol"><?= Icons::icon('clock') ?></span>
            <div>
                <?php if ($activityDirectory): ?>
                    <h1 id="activity-heading" class="fx-activity__page-title"><?= $activityTitle ?></h1>
                <?php else: ?>
                    <h2 id="activity-heading"><?= $activityTitle ?></h2>
                <?php endif; ?>
                <?php if ($activity['available'] && !$activity['invalid_search'] && $activity['invalid_filters'] === []): ?>
                    <p>نمایش <?= Pagination::fx_persian_num(count($activity['items'])) ?> از <?= Pagination::fx_persian_num(number_format($activity['total'])) ?> رویداد</p>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!$activityDirectory): ?>
            <a class="btn btn-outline" href="<?= $escapeActivity($directoryUrl) ?>"><?= Icons::icon('list') ?> فهرست و جست‌وجو</a>
        <?php endif; ?>
    </header>
    <?php if (!$activity['available']): ?>
        <p class="fx-activity__empty" role="status">دریافت سوابق فعلاً امکان‌پذیر نیست.</p>
    <?php else: ?>
        <form class="fx-activity__form" method="get" action="<?= $escapeActivity($activityPath) ?>#activity-history" role="search" aria-label="جست‌وجوی سوابق فعالیت">
            <?php foreach ($activityScope as $key => $value): ?>
                <input type="hidden" name="<?= $escapeActivity($key) ?>" value="<?= $escapeActivity($value) ?>">
            <?php endforeach; ?>
            <div class="fx-activity__toolbar">
                <label class="fx-activity__search">
                    <span>جست‌وجو در سوابق</span>
                    <span><?= Icons::icon('search') ?><input type="search" name="activity_q" maxlength="100" dir="auto"
                        placeholder="شناسه، نام اشتراک یا نوع اقدام" value="<?= $escapeActivity($activityFilters['activity_q'] ?? '') ?>"></span>
                </label>
                <label><span>ترتیب</span>
                    <select name="activity_sort" data-native-select>
                        <?php foreach (ActivityHistory::SORTS as $key => $label): ?>
                            <option value="<?= $key ?>" <?= ($activityFilters['activity_sort'] ?? 'newest') === $key ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="btn btn-primary" type="submit"><?= Icons::icon('search') ?> جست‌وجو</button>
            </div>
            <details class="fx-activity__filter-panel" <?= $activity['invalid_filters'] === [] ? '' : 'open' ?>>
                <summary><?= Icons::icon('filter') ?> فیلترهای بیشتر
                    <?php if ($advancedFilters !== []): ?><span class="fx-activity__count"><?= Pagination::fx_persian_num(count($advancedFilters)) ?> فعال</span><?php endif; ?>
                </summary>
                <div class="fx-activity__filters">
                    <?php foreach ($activityChoices as $key => [$label, $choices]): ?>
                        <label><span><?= $label ?></span><select name="<?= $key ?>" data-native-select>
                            <option value="">همه</option>
                            <?php foreach ($choices as $value => $text): ?>
                                <option value="<?= $escapeActivity($value) ?>" <?= ($activityFilters[$key] ?? '') === $value ? 'selected' : '' ?>><?= $escapeActivity($text) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                    <?php endforeach; ?>
                    <label><span>شناسهٔ انجام‌دهنده</span><input name="activity_by" inputmode="numeric" maxlength="20" value="<?= $filterInput('activity_by') ?>" dir="ltr"></label>
                    <?php if ($activityDirectory): ?>
                        <label><span>شناسهٔ تلگرام کاربر</span><input name="activity_user" inputmode="numeric" maxlength="20" value="<?= $filterInput('activity_user') ?>" dir="ltr"></label>
                    <?php endif; ?>
                    <?php if ($activityInvoice === ''): ?>
                        <label><span>شماره سفارش اشتراک</span><input name="activity_order" maxlength="200" value="<?= $filterInput('activity_order') ?>" dir="ltr"></label>
                    <?php endif; ?>
                    <?php foreach (['activity_from' => 'از تاریخ', 'activity_to' => 'تا تاریخ'] as $key => $label): ?>
                        <?php $day = isset($activityFilters[$key]) ? jdate('Y/m/d', strtotime($activityFilters[$key] . ' 12:00:00 Asia/Tehran')) : ''; ?>
                        <label><span><?= $label ?></span><input name="<?= $key ?>" maxlength="10" placeholder="۱۴۰۵/۰۹/۰۱" value="<?= $day === '' ? $filterInput($key) : $escapeActivity($day) ?>" dir="ltr"></label>
                    <?php endforeach; ?>
                    <div class="fx-activity__filter-buttons">
                        <button class="btn btn-primary" type="submit">اعمال فیلترها</button>
                        <a class="btn btn-outline" href="<?= $escapeActivity($activityUrl()) ?>">پاک‌کردن فیلترها</a>
                    </div>
                </div>
            </details>
            <?php if ($directoryScope !== []): ?>
                <ul class="fx-activity__scope" aria-label="محدودهٔ فهرست">
                    <?php foreach ($directoryScope as $key => $value): ?>
                        <li><?= $key === 'activity_user' ? 'کاربر' : 'شمارهٔ سفارش اشتراک' ?> <bdi><?= $escapeActivity($value) ?></bdi></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </form>
        <?php if ($activity['invalid_search']): ?>
            <p class="fx-activity__empty" role="status">برای جست‌وجو از نام، شناسه یا شمارهٔ سفارش استفاده کنید.</p>
        <?php elseif ($activity['invalid_filters'] !== []): ?>
            <p class="fx-activity__empty" role="status">مقدار فیلترهای «<?= $escapeActivity(implode('، ', $activity['invalid_filters'])) ?>» را اصلاح کنید.</p>
        <?php elseif ($activity['items'] === []): ?>
            <p class="fx-activity__empty" role="status"><?= $advancedFilters === [] && empty($activityFilters['activity_q']) ? 'هنوز رویدادی ثبت نشده است.' : 'رویدادی مطابق جست‌وجو یا فیلترهای انتخاب‌شده پیدا نشد.' ?></p>
        <?php else: ?>
            <ol class="fx-activity__list">
                <?php foreach ($activity['items'] as $entry):
                    $actor = ActivityHistory::ACTORS[$entry['actor_kind']] ?? 'نامشخص';
                    $channel = ActivityHistory::CHANNELS[$entry['channel']] ?? 'نامشخص';
                    $details = json_decode((string) $entry['details'], true);
                    $details = is_array($details) ? $details : [];
                    $before = is_array($details['before'] ?? null) ? $details['before'] : [];
                    $after = is_array($details['after'] ?? null) ? $details['after'] : [];
                    $changes = [];
                    foreach (array_keys(array_intersect_key($before + $after, $activityFieldLabels)) as $field) {
                        $old = $before[$field] ?? null;
                        $new = $after[$field] ?? null;
                        if ($old !== $new && ($old === null || is_scalar($old)) && ($new === null || is_scalar($new))) {
                            $changes[$field] = [$old, $new];
                        }
                    }
                    $details = array_filter(array_intersect_key($details, $activityFieldLabels), static fn ($value): bool => is_scalar($value) && $value !== '');
                    $subscription = $entry['subscription'] ?? null;
                    if ($subscription !== null) {
                        if ($entry['invoice_id'] === $activityInvoice && isset($activityCurrentPanelId)) {
                            $subscription['current_panel_user_id'] = $activityCurrentPanelId;
                        }
                        unset($details['username'], $details['panel']);
                    }
                    $activityTime = $entry['occurred_at'] === null ? 'زمان نامشخص' : jdate('Y/m/d · H:i:s', (int) $entry['occurred_at']);
                    $activityState = $activityStates[strtolower((string) $entry['state'])] ?? ($entry['state'] ?: 'ثبت نشده');
                    $amount = $entry['amount'] === null ? null : (int) $entry['amount'];
                    $outcome = '';
                    foreach (ActivityHistory::OUTCOMES as $key => [, $states]) {
                        if (in_array(strtolower((string) $entry['state']), $states, true)) {
                            $outcome = $key;
                            break;
                        }
                    }
                    $group = $kindGroups[$entry['kind']] ?? '';
                ?>
                <li class="fx-activity__event" data-kind-group="<?= $escapeActivity($group) ?>">
                    <div class="fx-activity__event-main">
                        <span class="fx-activity__event-icon"><?= Icons::icon($groupIcons[$group]) ?></span>
                        <div>
                            <div class="fx-activity__title">
                                <strong><?= $escapeActivity($activityKinds[$entry['kind']] ?? 'عملیات ثبت‌شده') ?></strong>
                                <?php if ($entry['state'] !== null): ?><span class="fx-activity__state" data-result="<?= $escapeActivity($outcome) ?>"><?= $escapeActivity($activityState) ?></span><?php endif; ?>
                            </div>
                            <div class="fx-activity__meta">
                                <?php if ($activityDirectory && $entry['user_id'] !== ''): ?>
                                    <a href="user.php?id=<?= rawurlencode($entry['user_id']) ?>&amp;profile_view=history#activity-history">کاربر <bdi><?= $escapeActivity($entry['user_id']) ?></bdi></a>
                                <?php endif; ?>
                                <span><?= $escapeActivity($actor) ?><?php if ($entry['actor_id'] !== null): ?> <bdi><?= $escapeActivity($entry['actor_id']) ?></bdi><?php endif; ?></span>
                                <span><?= $escapeActivity($channel) ?></span>
                                <?php if ($activityInvoice === '' && $subscription !== null): ?>
                                    <a href="subscriptions.php?id=<?= rawurlencode($entry['invoice_id']) ?>&amp;detail_view=history#activity-history">اشتراک <bdi><?= $escapeActivity($subscription['username'] ?: $entry['invoice_id']) ?></bdi></a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <div class="fx-activity__event-side">
                        <?php if ($entry['occurred_at'] !== null): ?><time datetime="<?= gmdate('c', (int) $entry['occurred_at']) ?>"><?= $escapeActivity($activityTime) ?></time>
                        <?php else: ?><span><?= $escapeActivity($activityTime) ?></span><?php endif; ?>
                        <?php if ($amount !== null): ?><span class="fx-activity__amount"><bdi><?= Pagination::fx_persian_num(number_format($amount)) ?></bdi> تومان</span><?php endif; ?>
                    </div>
                    <?php require __DIR__ . '/event-details.php'; ?>
                </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
        <?php if ($activity['pages'] > 1): ?>
            <nav class="fx-activity__pagination" aria-label="صفحه‌بندی سوابق">
                <?php if ($activity['page'] > 1): ?><a class="btn btn-outline btn-sm" rel="prev" href="<?= $escapeActivity($activityUrl($activityFilters + ['activity_page' => $activity['page'] - 1])) ?>">صفحهٔ قبل</a><?php endif; ?>
                <span>صفحهٔ <?= Pagination::fx_persian_num($activity['page']) ?> از <?= Pagination::fx_persian_num($activity['pages']) ?></span>
                <?php if ($activity['page'] < $activity['pages']): ?><a class="btn btn-outline btn-sm" rel="next" href="<?= $escapeActivity($activityUrl($activityFilters + ['activity_page' => $activity['page'] + 1])) ?>">صفحهٔ بعد</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
