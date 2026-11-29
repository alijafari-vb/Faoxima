<?php

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;

$operationIcons = ['vol' => 'gift', 'days' => 'clock', 'active' => 'circle-check', 'disabled' => 'xmark'];
?>
<?php if ($actions !== [] || $preview !== null): ?>
<section class="subscription-surface subscription-actions" id="subscription-operations" aria-labelledby="subscription-actions-heading">
    <div class="subscription-section-head"><h2 id="subscription-actions-heading"><?= Icons::icon('sliders') ?> عملیات اشتراک</h2></div>
    <?php if ($preview !== null): ?>
        <div class="subscription-form subscription-preview">
            <h3><?= Icons::icon($operationIcons[$preview['action']]) ?> پیش‌نمایش <?= $subscriptionEscape(SubscriptionActions::LABELS[$preview['action']]) ?></h3>
            <?php
            if ($preview['draft'] !== null) {
                $plan = $preview['plan'];
                $comparison = [
                    'حجم کل' => [$traffic($plan['before_data_limit']), $traffic($plan['data_limit'])],
                    'انقضا' => [$expiry($plan['before_expire'], $plan['before_pending_duration'], $snapshot['pending']),
                        $expiry($plan['expire'], $plan['target_pending_duration'], $plan['target_pending'])],
                ];
            } else {
                $comparison = ['وضعیت' => [$liveLabels[$preview['before']] ?? 'نامشخص', $liveLabels[$preview['after']] ?? 'نامشخص']];
            }
            ?>
            <div class="subscription-comparison">
                <?php foreach ($comparison as $label => [$before, $after]): ?>
                    <div><strong><?= $subscriptionEscape($label) ?></strong></div>
                    <div><span>قبل</span><bdi><?= $subscriptionEscape($before) ?></bdi></div>
                    <div data-changed="<?= $before !== $after ? 'true' : 'false' ?>"><span>پس از اجرا</span><bdi><?= $subscriptionEscape($after) ?></bdi></div>
                <?php endforeach; ?>
            </div>
            <dl class="subscription-reason"><dt>دلیل عملیات</dt><dd><bdi><?= $subscriptionEscape($preview['reason']) ?></bdi></dd></dl>
            <form class="subscription-buttons" method="post" action="<?= $subscriptionEscape($detailUrl) ?>">
                <?= Csrf::fx_csrf_field() ?>
                <input type="hidden" name="preview" value="<?= $subscriptionEscape($preview['token']) ?>">
                <button type="submit" name="action" value="confirm" class="btn <?= $preview['action'] === 'disabled' ? 'btn-soft-danger' : 'btn-primary' ?>">تأیید و اجرا</button>
                <button type="submit" name="action" value="cancel" class="btn btn-outline">انصراف</button>
            </form>
        </div>
    <?php else: ?>
        <form class="subscription-form" method="post" action="<?= $subscriptionEscape($detailUrl) ?>#subscription-operations" data-subscription-action>
            <?= Csrf::fx_csrf_field() ?>
            <input type="hidden" name="action" value="preview">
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
                <?php if (isset($actions['vol']) || isset($actions['days'])): ?>
                    <label data-subscription-amount><span>مقدار (گیگابایت یا روز)</span>
                        <input type="text" dir="ltr" inputmode="decimal" name="amount" maxlength="8" class="form-control" value="<?= $subscriptionEscape($amount) ?>" placeholder="۰">
                    </label>
                <?php endif; ?>
                <label>دلیل عملیات
                    <input type="text" name="reason" required maxlength="200" class="form-control" value="<?= $subscriptionEscape($reason) ?>">
                </label>
            </div>
            <button type="submit" class="btn btn-primary">پیش‌نمایش <?= Icons::icon('chevron-left') ?></button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>
