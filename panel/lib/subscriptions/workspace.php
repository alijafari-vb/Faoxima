<?php
use Faoxima\Admin\Web\Support\Icons;
$shortcutIcons = ['vol'=>'gift','days'=>'clock','expiry'=>'clock','renew'=>'refresh','reserve'=>'hourglass','active'=>'circle-check','disabled'=>'xmark'];
?>
<section class="subscription-surface subscription-control-center" aria-labelledby="subscription-control-title">
    <div class="subscription-section-head"><h2 id="subscription-control-title"><?= Icons::icon('sliders') ?> مرکز کنترل اشتراک</h2></div>
    <div class="subscription-control-grid">
        <?php foreach ($actions as $operation => $label): ?>
            <a class="subscription-control-tile" href="#subscription-operations" data-operation-shortcut="<?= $subscriptionEscape($operation) ?>"<?= $operation === 'disabled' ? ' data-tone="danger"' : '' ?>>
                <?= Icons::icon($shortcutIcons[$operation]) ?><strong><?= $subscriptionEscape($label) ?></strong>
            </a>
        <?php endforeach; ?>
        <a class="subscription-control-tile" href="<?= $subscriptionEscape($detailUrl) ?>"><?= Icons::icon('refresh') ?><strong>بررسی وضعیت</strong></a>
        <?php if ($snapshot['state'] === 'live' && $snapshot['link'] !== ''): ?>
            <a class="subscription-control-tile" href="#subscription-url" data-copy-link-shortcut><?= Icons::icon('link') ?><strong>کپی لینک اتصال</strong></a>
        <?php endif; ?>
        <a class="subscription-control-tile" href="#activity-history"><?= Icons::icon('clock') ?><strong>سوابق فعالیت</strong></a>
        <a class="subscription-control-tile" href="user.php?id=<?= $subscriptionEscape(rawurlencode($invoice['id_user'])) ?>"><?= Icons::icon('user') ?><strong>پروفایل مالک</strong></a>
    </div>
    <?php if ($actions === []): ?><p class="subscription-data-note">عملیات تغییردهنده برای وضعیت یا نوع پنل فعلی در دسترس نیست.</p><?php endif; ?>
</section>
<section class="subscription-surface subscription-diagnostics" id="subscription-diagnostics">
    <div class="subscription-section-head"><h2><?= Icons::icon('circle-info') ?> سلامت و عیب‌یابی سرویس</h2></div>
    <dl class="subscription-data">
        <div><dt>ارتباط با پنل</dt><dd><?= $snapshot['state'] === 'live' ? 'داده زنده دریافت شد' : 'داده زنده قابل استفاده نیست' ?></dd></div>
        <div><dt>نوع پنل</dt><dd><bdi><?= $subscriptionEscape($panel['type'] ?? '—') ?></bdi></dd></div>
        <div><dt>شناسه پنل</dt><dd><bdi><?= $subscriptionEscape($panelId ?? '—') ?></bdi></dd></div>
        <div><dt>عملیات قابل اجرا</dt><dd><?= $subscriptionNum(count($actions)) ?></dd></div>
        <div><dt>رزروهای موجود در سوابق</dt><dd><?= $subscriptionNum(count($history['reservations'])) ?></dd></div>
        <?php if ($snapshot['state'] === 'live'): ?>
        <div><dt>لینک اتصال</dt><dd><?= $snapshot['link'] !== '' ? 'دریافت شد' : 'دریافت نشد' ?></dd></div>
        <?php endif; ?>
    </dl>
</section>
