<?php

use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Services\Subscriptions\PlanLabel;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Cron\Monitoring\PanelHealth;
use Faoxima\Services\Subscriptions\SubscriptionTable;

$live = $snapshot['state'] === 'live';
$liveState = $live ? $snapshot['status'] : $snapshot['state'];
$liveLabel = match ($liveState) {
    'missing' => 'ناموجود در پنل',
    'ambiguous' => 'هویت اشتراک نامشخص',
    'unsupported' => 'وضعیت زنده در دسترس نیست',
    'unavailable' => 'خطا در ارتباط با پنل',
    default => $liveLabels[$liveState] ?? 'وضعیت نامشخص',
};
?>
<div class="subscription-detail-grid">
    <section class="subscription-surface subscription-live">
        <div class="subscription-section-head">
            <h2><?= Icons::icon('server') ?> وضعیت زندهٔ پنل</h2>
            <span class="subscription-status" data-tone="<?= SubscriptionsPage::statusTone($liveState) ?>"><span class="subscription-dot"></span><?= $subscriptionEscape($liveLabel) ?></span>
        </div>
        <?php if ($live):
            $limit = $snapshot['data_limit'];
            $used = $snapshot['used_traffic'];
            $remaining = max(0, $limit - $used);
            $percent = $limit > 0 ? (int) round(min(100, $used / $limit * 100)) : 0;
            $onlineAt = ctype_digit($snapshot['online_at']) ? (int) $snapshot['online_at'] : (int) strtotime($snapshot['online_at']);
        ?>
            <div class="subscription-live__metrics">
                <div class="subscription-usage">
                    <div class="subscription-usage__total">
                        <span>حجم باقی‌مانده</span>
                        <strong><bdi><?= $subscriptionEscape($limit === 0 ? 'نامحدود' : SubscriptionTable::formatTraffic($remaining)) ?></bdi></strong>
                    </div>
                    <?php if ($limit > 0): ?>
                        <progress max="100" value="<?= $percent ?>" class="subscription-progress" data-tone="<?= $remaining === 0 ? 'danger' : ($remaining < 1024 ** 3 ? 'warn' : 'good') ?>" aria-label="درصد حجم مصرف‌شده"><?= $percent ?>٪</progress>
                    <?php endif; ?>
                    <div class="subscription-usage__legend">
                        <span>مصرف <bdi><?= $subscriptionEscape(SubscriptionTable::formatTraffic($used)) ?></bdi></span>
                        <?php if ($limit > 0): ?><span>حجم کل <bdi><?= $subscriptionEscape($traffic($limit)) ?></bdi></span><?php endif; ?>
                    </div>
                </div>
                <div class="subscription-quick-metrics">
                    <div><span>درصد مصرف</span><strong><bdi><?= $limit > 0 ? $subscriptionNum($percent) . '٪' : 'نامحدود' ?></bdi></strong></div>
                    <?php $daysLeft = max(0, (int) ceil(($snapshot['expire'] - time()) / 86400)); ?>
                    <div<?= !$snapshot['pending'] && $snapshot['expire'] > 0 && $daysLeft <= 3 ? ' data-tone="warn"' : '' ?>><span>اعتبار باقی‌مانده</span><strong><?= $snapshot['pending'] ? 'شروع نشده' : ($snapshot['expire'] > 0 ? $subscriptionNum($daysLeft) . ' روز' : 'نامحدود') ?></strong></div>
                </div>
                <dl class="subscription-data">
                    <div><dt><?= Icons::icon('clock') ?> انقضا</dt><dd><?= $subscriptionEscape($expiry($snapshot['expire'], $snapshot['pending_duration'], $snapshot['pending'])) ?></dd></div>
                    <div><dt>آخرین اتصال</dt><dd><bdi dir="ltr"><?= $subscriptionEscape($date($onlineAt)) ?></bdi></dd></div>
                    <div><dt>آخرین بررسی</dt><dd><bdi dir="ltr"><?= $subscriptionEscape($date($snapshot['checked_at'])) ?></bdi></dd></div>
                </dl>
            </div>
            <?php if ($snapshot['link'] !== ''): ?>
                <div class="subscription-link">
                    <label for="subscription-url"><?= Icons::icon('link') ?> لینک اشتراک</label>
                    <div>
                        <input id="subscription-url" class="form-control" type="text" dir="ltr" readonly value="<?= $subscriptionEscape($snapshot['link']) ?>">
                        <button type="button" class="btn btn-outline" data-copy-subscription><?= Icons::icon('copy') ?> <span>کپی</span></button>
                    </div>
                    <span class="subscription-copy-notice" role="status" data-copy-notice></span>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="subscription-notice subscription-live-error" data-tone="warn">
                <?= Icons::icon('circle-exclamation') ?>
                <p><?= $subscriptionEscape(match ($snapshot['state']) {
                    'missing' => 'پنل در دسترس است، اما این اشتراک را پیدا نکرد.',
                    'ambiguous' => 'بیش از یک سفارش به همین نام در این پنل متصل است. هویت اشتراک باید بررسی شود.',
                    'unsupported' => 'این نوع اشتراک جزئیات زنده در پنل وب ندارد.',
                    default => 'وضعیت زنده از پنل دریافت نشد. اتصال پنل را بررسی کنید.',
                }) ?></p>
            </div>
            <?php if ($snapshot['state'] === 'unavailable'):
                $cached = json_decode((string) ($invoice['user_info'] ?? ''), true);
                $sampleTime = (int) ($cached['traffic_sample']['checked_at'] ?? 0);
                $stored = ServiceSearch::usage($invoice, time());
                $remaining = $stored['remaining_bytes'];
                $displayExpiry = match (true) {
                    $stored['expires_at'] === 0 => 'نامحدود',
                    $stored['expires_at'] !== null && $stored['expires_at'] <= time() => 'اتمام اعتبار',
                    $stored['expires_at'] !== null => $date($stored['expires_at']),
                    in_array($invoice['Status'], ['on_hold', 'send_on_hold'], true) => 'در انتظار اولین اتصال',
                    default => 'داده در دسترس نیست',
                };
            ?>
                <dl class="subscription-data">
                    <div><dt>منبع</dt><dd>آخرین دادهٔ ثبت‌شدهٔ پنل<?= $sampleTime > 0 && time() - $sampleTime > PanelHealth::FRESH_SECONDS ? ' · نیاز به بررسی' : '' ?></dd></div>
                    <div><dt>زمان نمونهٔ مصرف</dt><dd><bdi><?= $subscriptionEscape($sampleTime > 0 ? $date($sampleTime) : 'زمان ثبت نشده') ?></bdi></dd></div>
                    <div><dt>حجم باقی‌مانده در نمونه</dt><dd><bdi><?= $subscriptionEscape(match ($remaining) {
                        null => 'داده در دسترس نیست', -1 => 'نامحدود', 0 => 'اتمام حجم', default => SubscriptionTable::formatTraffic($remaining),
                    }) ?></bdi></dd></div>
                    <div><dt>اعتبار ثبت‌شده</dt><dd><bdi><?= $subscriptionEscape($displayExpiry) ?></bdi></dd></div>
                </dl>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="subscription-surface subscription-identity">
        <div class="subscription-section-head"><h2><?= Icons::icon('circle-info') ?> اطلاعات ثبت‌شده</h2></div>
        <dl class="subscription-data">
            <div><dt>شناسهٔ اشتراک</dt><dd><bdi><?= $subscriptionEscape($panelId ?? '—') ?></bdi></dd></div>
            <div><dt>شماره سفارش</dt><dd><a class="text-link" href="invoice.php?q=<?= $subscriptionEscape(rawurlencode('order:' . $id)) ?>"><bdi><?= $subscriptionEscape($id) ?></bdi></a></dd></div>
            <div><dt>شناسهٔ تلگرام کاربر</dt><dd><a class="text-link" href="user.php?id=<?= $subscriptionEscape(rawurlencode($invoice['id_user'])) ?>"><bdi><?= $subscriptionEscape($invoice['id_user']) ?></bdi></a></dd></div>
            <div><dt>موقعیت</dt><dd><?= $subscriptionEscape($invoice['Service_location']) ?></dd></div>
            <div><dt>نام پلن</dt><dd><?= PlanLabel::escapedDisplay($invoice) ?></dd></div>
            <div><dt>وضعیت ثبت‌شده</dt><dd><span class="subscription-status" data-tone="<?= SubscriptionsPage::statusTone($invoice['Status']) ?>"><span class="subscription-dot"></span><?= $subscriptionEscape($statusLabels[$invoice['Status']] ?? 'نامشخص') ?></span></dd></div>
        </dl>
        <div class="subscription-detail-tools">
            <a class="btn btn-outline" href="subscriptions.php?owner=<?= $subscriptionEscape(rawurlencode($invoice['id_user'])) ?>"><?= Icons::icon('package') ?> سایر اشتراک‌های کاربر</a>
            <a class="btn btn-outline" href="subscriptions.php?panel=<?= $subscriptionEscape(rawurlencode($invoice['Service_location'])) ?>"><?= Icons::icon('server') ?> اشتراک‌های این پنل</a>
        </div>
    </section>
</div>
