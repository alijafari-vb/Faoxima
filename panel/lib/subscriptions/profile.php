<?php

use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

$subscriptionOwner = (string) $user['id'];
$profileStatus = is_string($_GET['profile_sub_status'] ?? null) ? SubscriptionsPage::normalizeStatus($_GET['profile_sub_status']) : '';
$profileSort = is_string($_GET['profile_sub_sort'] ?? null) ? $_GET['profile_sub_sort'] : '';
$profileSort = isset(SubscriptionsPage::SORTS[$profileSort]) ? $profileSort : 'recent:d';
$profileSubscriptionList = SubscriptionsPage::listing($pdo, $subscriptionOwner, '', $profileStatus, '', 1, 5, sort: $profileSort);
$ownerUrl = 'subscriptions.php?owner=' . rawurlencode($subscriptionOwner);
$profileSubscriptionsUrl = $ownerUrl . ($profileStatus === '' ? '' : '&status=' . rawurlencode($profileStatus))
    . ($profileSort === 'recent:d' ? '' : '&sort=' . rawurlencode($profileSort));
$escapeProfile = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$subscriptionRows = $profileSubscriptionList['rows'];
$showSubscriptionOwner = false;
$subscriptionRowUrl = static fn (array $row): string => $profileSubscriptionsUrl . '&id=' . rawurlencode($row['id_invoice']);
?>
<section class="user-subscriptions subscription-surface" id="user-subscriptions" aria-labelledby="user-subscriptions-title">
    <div class="subscription-section-head user-subscriptions__head">
        <div>
            <h2 id="user-subscriptions-title"><?= Icons::icon('package') ?> اشتراک‌های کاربر</h2>
            <?php if ($profileSubscriptionList['total'] > count($subscriptionRows)): ?>
                <p>نمایش <?= Pagination::fx_persian_num(count($subscriptionRows)) ?> از <?= Pagination::fx_persian_num($profileSubscriptionList['total']) ?> اشتراک</p>
            <?php elseif ($subscriptionRows !== []): ?>
                <p><?= Pagination::fx_persian_num($profileSubscriptionList['total']) ?> اشتراک</p>
            <?php endif; ?>
        </div>
        <?php if ($subscriptionRows !== [] || $profileStatus !== ''): ?>
            <a class="btn btn-outline" href="<?= $escapeProfile($profileSubscriptionsUrl) ?>">فهرست و جست‌وجو <?= Icons::icon('chevron-left') ?></a>
        <?php endif; ?>
    </div>
    <?php if ($subscriptionRows !== [] || $profileStatus !== ''): ?>
        <form class="fx-profile-sub-filters" method="get" action="user.php#user-subscriptions">
            <input type="hidden" name="id" value="<?= $escapeProfile($subscriptionOwner) ?>">
            <?php foreach ($listContext as $key => $value): ?>
                <input type="hidden" name="<?= $escapeProfile($key) ?>" value="<?= $escapeProfile($value) ?>">
            <?php endforeach; ?>
            <label><span>وضعیت</span><select name="profile_sub_status" data-native-select>
                <option value="">همهٔ وضعیت‌ها</option>
                <?php foreach (SubscriptionsPage::statusOptions() as $key => $label): ?>
                    <option value="<?= $escapeProfile($key) ?>" <?= $profileStatus === $key ? 'selected' : '' ?>><?= $escapeProfile($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label><span>ترتیب</span><select name="profile_sub_sort" data-native-select>
                <?php foreach (SubscriptionsPage::SORTS as $key => $label): ?>
                    <option value="<?= $escapeProfile($key) ?>" <?= $profileSort === $key ? 'selected' : '' ?>><?= $escapeProfile($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <button type="submit" class="btn btn-outline">اعمال</button>
        </form>
    <?php endif; ?>
    <?php if ($subscriptionRows === []): ?>
        <p class="user-subscriptions__empty"><?= $profileStatus === '' ? 'اشتراکی برای این کاربر ثبت نشده است.' : 'اشتراکی با این وضعیت پیدا نشد.' ?></p>
    <?php else: ?>
        <?php require __DIR__ . '/rows.php'; ?>
        <p class="subscription-data-note">روز و حجم باقی‌مانده بر اساس آخرین اطلاعات ذخیره‌شده‌اند.</p>
    <?php endif; ?>
</section>
