<?php

use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Services\Subscriptions\PlanLabel;
?>
<nav class="subscription-crumb" aria-label="مسیر صفحه">
    <a href="<?= $subscriptionEscape($listUrl) ?>"><?= Icons::icon('arrow-right') ?> <?= $followupOnly ? 'فهرست پیگیری' : ($online ? 'اشتراک‌های آنلاین' : 'فهرست اشتراک‌ها') ?></a>
</nav>
<?php if ($invoice !== null || $archived !== null): ?>
    <header class="subscription-profile-hero subscription-surface">
        <div class="subscription-profile-identity">
            <span class="subscription-icon"><?= Icons::icon('package') ?></span>
            <div class="subscription-profile-title">
                <span class="subscription-eyebrow"><?= $invoice !== null ? 'مدیریت اشتراک' : 'اشتراک بایگانی‌شده' ?></span>
                <div>
                    <h1><bdi><?= $subscriptionEscape($invoice['username'] ?? $id) ?></bdi></h1>
                    <?php if ($invoice !== null): ?>
                        <span class="subscription-status" data-tone="<?= SubscriptionsPage::statusTone($invoice['Status']) ?>">
                            <span class="subscription-dot"></span><?= $subscriptionEscape($statusLabels[$invoice['Status']] ?? 'نامشخص') ?>
                        </span>
                        <?php if ($needsFollowup): ?>
                            <a class="subscription-status subscription-followup-marker" data-tone="warn" href="<?= $subscriptionEscape($detailLink('followup')) ?>"><?= Icons::icon('flag') ?> نیازمند پیگیری</a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php if ($invoice !== null): ?>
                    <p class="subscription-profile-meta"><span><?= PlanLabel::escapedDisplay($invoice) ?></span><span><?= $subscriptionEscape($invoice['Service_location']) ?></span></p>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($invoice !== null): ?>
            <div class="subscription-buttons">
                <?php if ($detailView === 'overview'): ?>
                    <a class="btn btn-outline subscription-refresh" href="<?= $subscriptionEscape($detailUrl) ?>"><?= Icons::icon('refresh') ?> بررسی دوباره</a>
                <?php endif; ?>
                <a class="btn btn-outline" href="user.php?id=<?= $subscriptionEscape(rawurlencode($invoice['id_user'])) ?>"><?= Icons::icon('user') ?> مدیریت کاربر</a>
            </div>
        <?php endif; ?>
    </header>
<?php endif; ?>
<?php if ($invoice !== null): ?>
    <nav class="subscription-profile-nav" aria-label="بخش‌های مدیریت اشتراک">
        <?php foreach ($detailTabs as $view => [$tabLabel, $tabIcon]): ?>
            <a href="<?= $subscriptionEscape($detailLink($view)) ?>" data-subscription-view="<?= $view ?>"
                <?= $detailView === $view ? 'aria-current="page"' : '' ?>>
                <?= Icons::icon($tabIcon) ?><span><?= $tabLabel ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>
