<?php

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Support\Csrf;

?>
<?php if ($actions !== [] || $preview !== null): ?>
<section class="card subscription-actions" aria-labelledby="subscription-actions-heading">
    <div class="card__head"><h2 id="subscription-actions-heading" class="card__title">عملیات اشتراک</h2></div>
    <?php if ($preview !== null): ?>
        <div class="subscription-form">
            <h3><?= $subscriptionEscape(SubscriptionActions::LABELS[$preview['action']]) ?></h3>
            <?php if ($preview['draft'] !== null): ?>
                <?php $plan = $preview['plan']; ?>
                <dl class="subscription-data">
                    <div><dt>حجم کل قبلی</dt><dd><bdi><?= $subscriptionEscape($traffic($plan['before_data_limit'])) ?></bdi></dd></div>
                    <div><dt>حجم کل جدید</dt><dd><bdi><?= $subscriptionEscape($traffic($plan['data_limit'])) ?></bdi></dd></div>
                    <div><dt>انقضای قبلی</dt><dd><?= $subscriptionEscape($expiry($plan['before_expire'], $plan['before_pending_duration'], $snapshot['pending'])) ?></dd></div>
                    <div><dt>انقضای جدید</dt><dd><?= $subscriptionEscape($expiry($plan['expire'], $plan['target_pending_duration'], $plan['target_pending'])) ?></dd></div>
                </dl>
            <?php else: ?>
                <p><?= $subscriptionEscape($liveLabels[$preview['before']] ?? 'نامشخص') ?> ← <?= $subscriptionEscape($liveLabels[$preview['after']] ?? 'نامشخص') ?></p>
            <?php endif; ?>
            <p class="subscription-reason">دلیل عملیات <bdi><?= $subscriptionEscape($preview['reason']) ?></bdi></p>
            <form class="subscription-buttons" method="post" action="<?= $subscriptionEscape($detailUrl) ?>">
                <?= Csrf::fx_csrf_field() ?>
                <input type="hidden" name="preview" value="<?= $subscriptionEscape($preview['token']) ?>">
                <button type="submit" name="action" value="confirm" class="btn <?= $preview['action'] === 'disabled' ? 'btn-soft-danger' : 'btn-primary' ?>">تأیید و اجرا</button>
                <button type="submit" name="action" value="cancel" class="btn btn-outline">انصراف</button>
            </form>
        </div>
    <?php else: ?>
        <form class="subscription-form" method="post" action="<?= $subscriptionEscape($detailUrl) ?>" data-subscription-action>
            <?= Csrf::fx_csrf_field() ?>
            <input type="hidden" name="action" value="preview">
            <div class="form-row">
                <label class="form-group">نوع عملیات
                    <select class="form-control" name="operation" required>
                        <?php foreach ($actions as $value => $label): ?>
                            <option value="<?= $subscriptionEscape($value) ?>" <?= $selectedAction === $value ? 'selected' : '' ?>><?= $subscriptionEscape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php if (isset($actions['vol']) || isset($actions['days'])): ?>
                    <label class="form-group" data-subscription-amount><span>مقدار (گیگابایت یا روز)</span>
                        <input type="text" dir="ltr" inputmode="decimal" name="amount" maxlength="8" class="form-control" value="<?= $subscriptionEscape($amount) ?>">
                    </label>
                <?php endif; ?>
            </div>
            <label class="form-group">دلیل عملیات
                <input type="text" name="reason" required maxlength="200" class="form-control" value="<?= $subscriptionEscape($reason) ?>">
            </label>
            <button type="submit" class="btn btn-primary">پیش‌نمایش</button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>
