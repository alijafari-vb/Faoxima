<?php

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Core\Support\Formatting;

$activity = ActivityHistory::page($pdo, $activityUser, $activityInvoice, $_GET);
$activityFilters = $activity['filters'];
$escapeActivity = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$activityUrl = static fn (array $extras = []): string => $activityPath . '?' . http_build_query($activityScope + $extras, '', '&', PHP_QUERY_RFC3986) . '#activity-history';
$activityKinds = ActivityHistory::kinds();
$activitySources = [
    'invoice' => 'سفارش اشتراک', 'user' => 'حساب کاربر', 'service_other' => 'عملیات اشتراک',
    'wallet_ledger' => 'دفتر کیف پول', 'Payment_report' => 'پرداخت', 'checkout_order' => 'تسویهٔ سفارش',
    'payment_fulfillment' => 'اجرای پرداخت', 'renewal_operation' => 'اجرای تمدید', 'queued_renewal' => 'رزرو تمدید',
    'cancel_service' => 'درخواست بازگشت وجه', 'support_message' => 'پشتیبانی', 'Requestagent' => 'درخواست نمایندگی',
    'Discount' => 'هدیه', 'DiscountSell' => 'تخفیف', 'Giftcodeconsumed' => 'مصرف کد', 'admin' => 'مدیریت دسترسی',
];
$activityStates = [
    'done' => 'انجام‌شده', 'active' => 'فعال', 'Active' => 'فعال', 'block' => 'مسدود',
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
    'expire' => 'انقضای نمایندگی', 'maxbuyagent' => 'سقف خرید نماینده', 'limitchangeloc' => 'سقف تغییر پنل',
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
    if ($key === 'agent') {
        return ['f' => 'مشتری', 'n' => 'نماینده', 'n2' => 'نمایندهٔ پیشرفته'][(string) $value] ?? (string) $value;
    }
    return ($key === 'Status' || $key === 'User_Status' ? ($activityStates[strtolower((string) $value)] ?? null) : null) ?? (string) $value;
};
$activityChoices = [
    ['activity_kind', 'نوع اقدام', $activityKinds, 'همهٔ اقدام‌ها'],
    ['activity_group', 'دسته', array_map(static fn (array $entry): string => $entry[0], ActivityHistory::GROUPS), 'همهٔ دسته‌ها'],
    ['activity_actor', 'انجام‌دهنده', ActivityHistory::ACTORS, 'همه'],
    ['activity_channel', 'مسیر ثبت', ActivityHistory::CHANNELS, 'همهٔ مسیرها'],
    ['activity_state', 'نتیجه', array_map(static fn (array $entry): string => $entry[0], ActivityHistory::OUTCOMES), 'همهٔ وضعیت‌ها'],
    ['activity_sort', 'ترتیب', ActivityHistory::SORTS, null],
];
?>
<section class="fx-activity subscription-surface" id="activity-history" aria-labelledby="activity-heading">
    <div class="subscription-section-head fx-activity__head">
        <h2 id="activity-heading"><?= Icons::icon('clock') ?> <?= $activityInvoice === '' ? 'سوابق فعالیت کاربر' : 'سوابق این اشتراک' ?></h2>
        <?php if ($activity['available']): ?><span class="fx-activity__count"><?= Pagination::fx_persian_num(number_format($activity['total'])) ?> رویداد</span><?php endif; ?>
    </div>
    <?php if (!$activity['available']): ?>
        <p class="fx-activity__empty" role="status">دریافت سوابق فعلاً امکان‌پذیر نیست.</p>
    <?php else: ?>
        <details class="fx-activity__filter-panel">
        <summary><?= Icons::icon('filter') ?> فیلتر و ترتیب
            <?php if ($activityFilters !== []): ?><span class="fx-activity__count">· فعال</span><?php endif; ?>
        </summary>
        <form class="fx-activity__filters" method="get" action="<?= $escapeActivity($activityPath) ?>#activity-history">
            <?php foreach ($activityScope as $key => $value): ?>
                <input type="hidden" name="<?= $escapeActivity($key) ?>" value="<?= $escapeActivity($value) ?>">
            <?php endforeach; ?>
            <?php foreach ($activityChoices as [$key, $label, $choices, $all]): ?>
                <label<?= $key === 'activity_kind' ? ' class="fx-activity__type"' : '' ?>><span id="label-<?= $escapeActivity($key) ?>"><?= $escapeActivity($label) ?></span>
                    <select name="<?= $escapeActivity($key) ?>" aria-labelledby="label-<?= $escapeActivity($key) ?>" data-native-select>
                        <?php if ($all !== null): ?><option value=""><?= $escapeActivity($all) ?></option><?php endif; ?>
                        <?php if ($key === 'activity_kind'): ?>
                            <?php foreach (ActivityHistory::GROUPS as [$groupName, $types]): ?>
                                <optgroup label="<?= $escapeActivity($groupName) ?>">
                                    <?php foreach ($types as $value => $text): ?><option value="<?= $escapeActivity($value) ?>" <?= ($activityFilters[$key] ?? '') === $value ? 'selected' : '' ?>><?= $escapeActivity($text) ?></option><?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <?php foreach ($choices as $value => $text): ?><option value="<?= $escapeActivity($value) ?>" <?= ($activityFilters[$key] ?? '') === $value ? 'selected' : '' ?>><?= $escapeActivity($text) ?></option><?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </label>
            <?php endforeach; ?>
            <label><span>شناسهٔ انجام‌دهنده</span><input name="activity_by" inputmode="numeric" maxlength="20" value="<?= $escapeActivity($activityFilters['activity_by'] ?? '') ?>" dir="ltr"></label>
            <?php if ($activityInvoice === ''): ?>
                <label><span>شماره سفارش</span><input name="activity_order" maxlength="200" value="<?= $escapeActivity($activityFilters['activity_order'] ?? '') ?>" dir="ltr"></label>
            <?php endif; ?>
            <?php foreach (['activity_from' => 'از تاریخ', 'activity_to' => 'تا تاریخ'] as $key => $label): ?>
                <?php $enteredDate = isset($activityFilters[$key]) ? jdate('Y/m/d', strtotime($activityFilters[$key] . ' 12:00:00 Asia/Tehran')) : ''; ?>
                <label><span><?= $label ?></span><input name="<?= $key ?>" type="text" maxlength="10" placeholder="۱۴۰۵/۰۹/۰۱" value="<?= $escapeActivity($enteredDate) ?>" dir="ltr"></label>
            <?php endforeach; ?>
            <div class="fx-activity__filter-buttons">
                <button class="btn btn-primary" type="submit"><?= Icons::icon('filter') ?> اعمال فیلتر</button>
                <?php if ($activityFilters !== []): ?><a class="btn btn-outline" href="<?= $escapeActivity($activityUrl()) ?>">پاک‌کردن فیلترها</a><?php endif; ?>
            </div>
        </form>
        </details>
        <?php if ($activity['items'] === []): ?>
            <p class="fx-activity__empty" role="status"><?= $activityFilters === [] ? 'هنوز سابقه‌ای ثبت نشده است.' : 'رویدادی با این فیلترها پیدا نشد.' ?></p>
        <?php else: ?>
            <div class="fx-activity__list">
                <?php foreach ($activity['items'] as $entry):
                    $actor = ActivityHistory::ACTORS[$entry['actor_kind']] ?? 'نامشخص';
                    $channel = ActivityHistory::CHANNELS[$entry['channel']] ?? 'نامشخص';
                    $details = json_decode((string) $entry['details'], true);
                    $details = is_array($details) ? $details : [];
                    $changes = [];
                    foreach (is_array($details['before'] ?? null) ? $details['before'] : [] as $field => $before) {
                        $after = $details['after'][$field] ?? null;
                        if ($before !== $after) {
                            $changes[$field] = [$before, $after];
                        }
                    }
                    unset($details['before'], $details['after']);
                    $details = array_filter(array_intersect_key($details, $activityFieldLabels), static fn ($value): bool => is_scalar($value) && $value !== '');
                    $subscription = $entry['subscription'] ?? null;
                    if ($subscription !== null) {
                        if ($entry['invoice_id'] === $activityInvoice && isset($activityCurrentPanelId)) {
                            $subscription['current_panel_user_id'] = $activityCurrentPanelId;
                        }
                        unset($details['username'], $details['panel']);
                    }
                    $activityTime = $entry['occurred_at'] === null ? 'زمان نامشخص' : jdate('Y/m/d · H:i:s', (int) $entry['occurred_at']);
                    $activityState = $activityStates[$entry['state'] ?? ''] ?? 'نامشخص';
                    $amount = $entry['amount'] === null ? null : (int) $entry['amount'];
                    $outcome = '';
                    foreach (ActivityHistory::OUTCOMES as $key => [, $states]) {
                        if (in_array($entry['state'], $states, true)) {
                            $outcome = $key;
                            break;
                        }
                    }
                ?>
                <article class="fx-activity__event">
                    <div class="fx-activity__event-main">
                        <div class="fx-activity__title">
                            <strong><?= $escapeActivity($activityKinds[$entry['kind']] ?? 'عملیات ثبت‌شده') ?></strong>
                            <?php if ($entry['state'] !== null): ?><span class="fx-activity__state" data-result="<?= $escapeActivity($outcome) ?>"><?= $escapeActivity($activityState) ?></span><?php endif; ?>
                        </div>
                        <div class="fx-activity__meta">
                            <span><?= $escapeActivity($actor) ?><?php if ($entry['actor_id'] !== null): ?> <bdi><?= $escapeActivity($entry['actor_id']) ?></bdi><?php endif; ?></span>
                            <span><?= $escapeActivity($channel) ?></span>
                            <?php if ($activityInvoice === '' && $subscription !== null): ?>
                                <?php if (!empty($subscription['username'])): ?><span><bdi><?= $escapeActivity($subscription['username']) ?></bdi></span><?php endif; ?>
                                <span>سفارش <bdi><?= $escapeActivity($entry['invoice_id']) ?></bdi></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="fx-activity__event-side">
                        <?php if ($entry['occurred_at'] !== null): ?><time datetime="<?= gmdate('c', (int) $entry['occurred_at']) ?>"><?= $escapeActivity($activityTime) ?></time>
                        <?php else: ?><span><?= $escapeActivity($activityTime) ?></span><?php endif; ?>
                        <?php if ($amount !== null && $amount !== 0): ?><span class="fx-activity__amount"><bdi><?= Pagination::fx_persian_num(number_format($amount)) ?></bdi> تومان</span><?php endif; ?>
                    </div>
                    <?php require __DIR__ . '/event-details.php'; ?>
                </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($activity['pages'] > 1): ?>
            <nav class="fx-activity__pagination" aria-label="صفحه‌بندی سوابق">
                <?php if ($activity['page'] > 1): ?><a class="btn btn-outline" href="<?= $escapeActivity($activityUrl($activityFilters + ['activity_page' => $activity['page'] - 1])) ?>">قبلی</a><?php endif; ?>
                <span>صفحهٔ <?= Pagination::fx_persian_num($activity['page']) ?> از <?= Pagination::fx_persian_num($activity['pages']) ?></span>
                <?php if ($activity['page'] < $activity['pages']): ?><a class="btn btn-outline" href="<?= $escapeActivity($activityUrl($activityFilters + ['activity_page' => $activity['page'] + 1])) ?>">بعدی</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
