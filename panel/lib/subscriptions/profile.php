<?php

use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

$subscriptionOwner = (string) $user['id'];
$profileSubscriptionList = SubscriptionsPage::listing($pdo, $subscriptionOwner, '', '', '', 1, 5);
$profileSubscriptionsUrl = 'subscriptions.php?owner=' . rawurlencode($subscriptionOwner);
$subscriptionRows = $profileSubscriptionList['rows'];
$showSubscriptionOwner = false;
$subscriptionRowUrl = static fn (array $row): string => $profileSubscriptionsUrl . '&id=' . rawurlencode($row['id_invoice']);
?>
<section class="user-subscriptions subscription-surface" id="user-subscriptions" aria-labelledby="user-subscriptions-title">
    <div class="subscription-section-head user-subscriptions__head">
        <div>
            <h2 id="user-subscriptions-title"><?= Icons::icon('package') ?> اشتراک‌های کاربر</h2>
            <?php if ($profileSubscriptionList['total'] > count($subscriptionRows)): ?>
                <p><?= Pagination::fx_persian_num(count($subscriptionRows)) ?> اشتراک اخیر از <?= Pagination::fx_persian_num($profileSubscriptionList['total']) ?></p>
            <?php elseif ($subscriptionRows !== []): ?>
                <p><?= Pagination::fx_persian_num($profileSubscriptionList['total']) ?> اشتراک</p>
            <?php endif; ?>
        </div>
        <?php if ($subscriptionRows !== []): ?>
            <a class="btn btn-outline" href="<?= $profileSubscriptionsUrl ?>">فهرست و جست‌وجو <?= Icons::icon('chevron-left') ?></a>
        <?php endif; ?>
    </div>
    <?php if ($subscriptionRows === []): ?>
        <p class="user-subscriptions__empty">اشتراکی برای این کاربر ثبت نشده است.</p>
    <?php else: ?>
        <?php require __DIR__ . '/rows.php'; ?>
        <p class="subscription-data-note">روز و حجم باقی‌مانده بر اساس آخرین اطلاعات ذخیره‌شده‌اند.</p>
    <?php endif; ?>
</section>
