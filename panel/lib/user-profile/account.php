<?php
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Pages\UserProfile;

$phone = trim((string) ($user['number'] ?? ''));
$referrer = trim((string) ($user['affiliates'] ?? ''));
$registeredAt = (int) ($user['register'] ?? 0);
?>
<aside class="user-profile-card user-profile-account" aria-labelledby="profile-account-title">
    <h2 id="profile-account-title"><?= Icons::icon('circle-info') ?> مشخصات حساب</h2>
    <div class="user-profile-account-balance">
        <span><?= $balance < 0 ? 'بدهی کیف پول' : 'ماندهٔ کیف پول' ?></span>
        <strong data-negative="<?= $balance < 0 ? 'true' : 'false' ?>"><bdi><?= $balanceLabel ?></bdi> <small>تومان</small></strong>
    </div>
    <dl class="user-profile-facts">
        <div><dt>شمارهٔ موبایل</dt><dd><?php if ($phone === '' || $phone === 'none'): ?>ثبت نشده<?php else: ?><bdi dir="ltr"><?= $escape($phone) ?></bdi><?php endif; ?></dd></div>
        <div><dt>احراز هویت</dt><dd><?= (string) ($user['verify'] ?? '') === '1' ? 'تأیید شده' : 'تأیید نشده' ?></dd></div>
        <?php if ($registeredAt > 0): ?><div><dt>تاریخ ثبت‌نام</dt><dd><bdi><?= $escape(jdate('Y/m/d', $registeredAt)) ?></bdi></dd></div><?php endif; ?>
        <div><dt>سهمیهٔ تست</dt><dd><bdi><?= $escape((string) ($user['limit_usertest'] ?? '—')) ?></bdi></dd></div>
        <div><dt>تخفیف اختصاصی</dt><dd><?= $num((int) ($user['pricediscount'] ?? 0)) ?>٪</dd></div>
        <div><dt>زیرمجموعه‌ها</dt><dd><?= $num((int) ($user['affiliatescount'] ?? 0)) ?> نفر</dd></div>
        <div><dt>معرف</dt><dd><?php if ($referrer === '' || $referrer === '0' || $referrer === 'none'): ?>ثبت نشده<?php elseif (ctype_digit($referrer) && $referrer !== $userId): ?><a href="<?= $escape(UserProfile::url($referrer, $listContext)) ?>"><bdi dir="ltr"><?= $escape($referrer) ?></bdi></a><?php else: ?><bdi><?= $escape($referrer) ?></bdi><?php endif; ?></dd></div>
    </dl>
</aside>
