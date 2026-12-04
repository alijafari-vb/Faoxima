<?php

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Services\Renewal\Plans;
use Faoxima\Services\Renewal\ReservationCriteria;
use Faoxima\Services\Renewal\Reservations;
use Faoxima\Services\Renewal\RenewalText;

$operationIcons = ['vol' => 'gift', 'days' => 'clock', 'expiry' => 'clock', 'renew' => 'refresh', 'reserve' => 'hourglass', 'active' => 'circle-check', 'disabled' => 'xmark'];
$canRenew = isset($actions['renew']) || isset($actions['reserve']);
$triggerAvailability = isset($actions['reserve']) ? ReservationCriteria::reservationTriggerAvailability($snapshot) : [];
$triggerOptions = array_filter(SubscriptionActions::TRIGGERS, static fn (string $key): bool => !empty($triggerAvailability[$key]['available']), ARRAY_FILTER_USE_KEY);
?>
<?php if ($actions !== [] || $preview !== null || $previewError !== ''): ?>
<section class="subscription-surface subscription-actions" id="subscription-operations" aria-labelledby="subscription-actions-heading">
    <div class="subscription-section-head">
        <h2 id="subscription-actions-heading"><?= Icons::icon('sliders') ?> عملیات اشتراک</h2>
        <?php if ($history['reservations'] !== []): ?><a class="text-link" href="#subscription-reservations">سوابق رزرو</a><?php endif; ?>
    </div>
    <?php if ($preview !== null): ?>
        <div class="subscription-form subscription-preview">
            <div class="subscription-preview__title">
                <h3><?= Icons::icon($operationIcons[$preview['action']]) ?> پیش‌نمایش <?= $subscriptionEscape(SubscriptionActions::LABELS[$preview['action']]) ?></h3>
                <?php if ($preview['draft'] !== null): ?><span class="subscription-status" data-tone="good">رایگان</span><?php endif; ?>
            </div>
            <?php
            if ($preview['draft'] !== null) {
                $plan = $preview['plan'];
                $comparison = [
                    'حجم باقی‌مانده' => [
                        RenewalText::rxRenewalFormatBytes($plan['before_remaining'], false),
                        RenewalText::rxRenewalFormatBytes($plan['target_remaining'], false),
                    ],
                    'انقضا' => [$expiry($plan['before_expire'], $plan['before_pending_duration'], $snapshot['pending']),
                        $expiry($plan['expire'], $plan['target_pending_duration'], $plan['target_pending'])],
                ];
            } else {
                $comparison = ['وضعیت' => [$liveLabels[$preview['before']] ?? 'نامشخص', $liveLabels[$preview['after']] ?? 'نامشخص']];
            }
            ?>
            <?php if (isset($preview['reservation'])): ?>
                <p class="subscription-operation-note"><?= Icons::icon('hourglass') ?>
                    <span><?= $subscriptionEscape(Reservations::rxReservationActivationText($preview['reservation']['conditions'], $preview['reservation']['trigger_at'])) ?>
                        مقادیر زیر برآورد فعلی‌اند و هنگام اجرا دوباره محاسبه می‌شوند.</span>
                </p>
            <?php endif; ?>
            <div class="subscription-comparison">
                <?php foreach ($comparison as $label => [$before, $after]): ?>
                    <div><strong><?= $subscriptionEscape($label) ?></strong></div>
                    <div><span>قبل</span><bdi><?= $subscriptionEscape($before) ?></bdi></div>
                    <div data-changed="<?= $before !== $after ? 'true' : 'false' ?>"><span>پس از اجرا</span><bdi><?= $subscriptionEscape($after) ?></bdi></div>
                <?php endforeach; ?>
            </div>
            <?php if ($preview['draft'] !== null): ?>
                <div class="subscription-preview__policy">
                    <strong><?= $subscriptionEscape(RenewalText::rxRenewalPolicyLabel($plan['policy'], short: true)) ?></strong>
                    <span><?= $plan['reset_usage'] ? 'مصرف دوره برای حجم جدید صفر می‌شود.' : 'مصرف ثبت‌شده حفظ می‌شود.' ?></span>
                </div>
            <?php endif; ?>
            <dl class="subscription-reason"><dt>دلیل عملیات</dt><dd><bdi><?= $subscriptionEscape($preview['reason']) ?></bdi></dd></dl>
            <form class="subscription-buttons" method="post" action="<?= $subscriptionEscape($detailUrl) ?>">
                <?= Csrf::fx_csrf_field() ?>
                <input type="hidden" name="preview" value="<?= $subscriptionEscape($preview['token']) ?>">
                <button type="submit" name="action" value="confirm" class="btn <?= $preview['action'] === 'disabled' ? 'btn-soft-danger' : 'btn-primary' ?>"><?= isset($preview['reservation']) ? 'تأیید و ثبت رزرو' : 'تأیید و اجرا' ?></button>
                <button type="submit" name="action" value="cancel" class="btn btn-outline">انصراف</button>
            </form>
        </div>
    <?php elseif ($actions !== []): ?>
        <form class="subscription-form" method="post" action="<?= $subscriptionEscape($detailUrl) ?>#subscription-operations" data-subscription-action>
            <?= Csrf::fx_csrf_field() ?>
            <input type="hidden" name="action" value="preview">
            <?php if ($previewError !== ''): ?><div class="alert alert-error" role="alert"><?= $subscriptionEscape($previewError) ?></div><?php endif; ?>
            <fieldset class="subscription-operation-picker">
                <legend>نوع عملیات</legend>
                <div>
                    <?php foreach ($actions as $value => $label): ?>
                        <label><input type="radio" name="operation" value="<?= $subscriptionEscape($value) ?>" required
                            <?= (array_key_exists($selectedAction, $actions) ? $selectedAction : array_key_first($actions)) === $value ? 'checked' : '' ?>>
                            <span><?= Icons::icon($operationIcons[$value]) ?> <?= $subscriptionEscape($label) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <div class="subscription-operation-fields">
                <?php if (isset($actions['expiry'])): ?>
                    <label data-expiry-field>تاریخ انقضا (شمسی، ساعت تهران)
                        <input type="text" dir="ltr" name="expiry_date" maxlength="24" class="form-control" value="<?= $subscriptionEscape($renewalFields['expiry_date']) ?>" placeholder="<?= $subscriptionEscape($date(time() + 30 * 86400)) ?>">
                    </label>
                <?php endif; ?>
                <?php if ($canRenew || isset($actions['vol']) || isset($actions['days'])): ?>
                    <label data-subscription-amount><span>مقدار (گیگابایت یا روز)</span>
                        <input type="text" dir="ltr" inputmode="decimal" name="amount" maxlength="8" class="form-control" value="<?= $subscriptionEscape($amount) ?>" placeholder="۰">
                        <span class="subscription-presets" data-subscription-presets aria-label="مقادیر سریع"><?php foreach ([1, 5, 10, 30] as $preset): ?><button type="button" class="btn btn-outline" data-amount-preset="<?= $preset ?>"><?= $subscriptionNum($preset) ?></button><?php endforeach; ?></span>
                    </label>
                <?php endif; ?>
                <?php if ($canRenew): ?>
                    <?php if (is_numeric($invoice['Volume'] ?? null) && is_numeric($invoice['Service_time'] ?? null) && (float)$invoice['Volume'] > 0 && (float)$invoice['Service_time'] > 0 && (float)$invoice['Volume'] <= 10000 && (float)$invoice['Service_time'] <= 3650): ?>
                        <div data-renewal-preset><button class="btn btn-outline" type="button" data-plan-volume="<?= $subscriptionEscape((string)round((float)$invoice['Volume'], 2)) ?>" data-plan-days="<?= $subscriptionEscape((string)round((float)$invoice['Service_time'], 2)) ?>">استفاده از حجم و مدت خرید قبلی</button></div>
                    <?php endif; ?>
                    <label data-renewal-field>مدت تمدید (روز)
                        <input type="text" dir="ltr" inputmode="decimal" name="days" maxlength="8" class="form-control" value="<?= $subscriptionEscape($renewalFields['days']) ?>">
                        <span class="subscription-presets" aria-label="مدت سریع"><?php foreach ([7, 15, 30, 60, 90] as $preset): ?><button type="button" class="btn btn-outline" data-days-preset="<?= $preset ?>"><?= $subscriptionNum($preset) ?></button><?php endforeach; ?></span>
                    </label>
                    <label data-renewal-field>روش برخورد با ماندهٔ قبلی
                        <select name="policy" class="form-control">
                            <?php foreach (Plans::renewalAdminBasePolicies() as $policy): ?>
                                <option value="<?= $subscriptionEscape($policy) ?>" <?= $renewalFields['policy'] === $policy ? 'selected' : '' ?>><?= $subscriptionEscape(RenewalText::rxRenewalPolicyLabel($policy, short: true)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php if (isset($actions['reserve'])): ?>
                        <label data-reservation-field>شرط اجرا
                            <select name="trigger" class="form-control">
                                <?php foreach ($triggerOptions as $key => $label): ?>
                                    <option value="<?= $key ?>" <?= $renewalFields['trigger'] === $key ? 'selected' : '' ?>><?= $subscriptionEscape($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label data-reservation-date>تاریخ و ساعت تهران (شمسی)
                            <input dir="ltr" type="text" name="date" class="form-control" autocomplete="off" maxlength="24"
                                   value="<?= $subscriptionEscape($renewalFields['date']) ?>" placeholder="<?= $subscriptionEscape($date(time() + 172800)) ?>">
                        </label>
                    <?php endif; ?>
                <?php endif; ?>
                <label class="subscription-operation-reason">دلیل عملیات
                    <input type="text" name="reason" required maxlength="200" placeholder="مثلاً جبران قطعی سرویس" class="form-control" value="<?= $subscriptionEscape($reason) ?>">
                </label>
            </div>
            <p class="subscription-data-note">تغییرات تنها پس از بررسی پیش‌نمایش و تأیید نهایی اعمال می‌شوند.</p>
            <button type="submit" class="btn btn-primary">پیش‌نمایش <?= Icons::icon('chevron-left') ?></button>
        </form>
    <?php else: ?>
        <div class="subscription-form"><div class="alert alert-error" role="alert"><?= $subscriptionEscape($previewError) ?></div></div>
    <?php endif; ?>
</section>
<?php endif; ?>
