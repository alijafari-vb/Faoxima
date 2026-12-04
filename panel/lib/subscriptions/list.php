<?php

use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

$clearFilters = $url(['owner' => $owner, 'online' => $filters['online']]);
$filtered = $query !== '' || isset($filters['lookup']) || $status !== '' || $location !== '' || $filters['sort'] !== '' || $product !== '' || $maxDays !== '' || $maxGb !== '' || $missing || $followupOnly;
$statusOptions = SubscriptionsPage::statusOptions();
if ($online) {
    $statusOptions = array_intersect_key($statusOptions, ['active' => true, 'sendedwarn' => true]);
}
$activeSubscriptionFilters = array_filter([
    'status' => $statusOptions[$status] ?? '',
    'panel' => $location,
    'product' => $product,
    'observation' => $missing ? 'مشاهدهٔ ناموجود در ۲۴ ساعت اخیر' : '',
    'followup' => $followupOnly ? 'نیازمند پیگیری' : '',
    'max_days' => $maxDays !== '' ? 'حداکثر ' . $subscriptionNum($maxDays) . ' روز' : '',
    'max_gb' => $maxGb !== '' ? 'حداکثر ' . $subscriptionNum($maxGb) . ' گیگ' : '',
    'sort' => $filters['sort'] !== '' ? SubscriptionsPage::SORTS[$sort] : '',
]);
$lookupActive = isset($filters['lookup']);
?>
<section class="subscription-workspace">
    <div class="subscription-toolbar">
        <nav class="subscription-tabs" aria-label="نوع فهرست">
            <a href="<?= $subscriptionEscape($url(array_replace($filters, ['online' => '', 'followup' => '']))) ?>" <?= !$online && !$followupOnly ? 'aria-current="page"' : '' ?>>
                <?= Icons::icon('list') ?> همهٔ اشتراک‌ها
            </a>
            <a href="<?= $subscriptionEscape($url(array_replace($filters, ['online' => '1', 'observation' => '']))) ?>" <?= $online ? 'aria-current="page"' : '' ?>>
                <span class="subscription-dot" data-tone="good"></span> اشتراک‌های آنلاین
            </a>
        </nav>
        <?php if ($online): ?>
            <a class="btn btn-outline" href="<?= $subscriptionEscape($url($filters)) ?>"><?= Icons::icon('refresh') ?> تازه‌سازی</a>
        <?php endif; ?>
        <?php if ($followupAvailable && !$online): ?>
            <a class="btn btn-outline subscription-followup-filter" href="<?= $subscriptionEscape($url(array_replace($filters, ['followup' => $followupOnly ? '' : '1']))) ?>"
                <?= $followupOnly ? 'aria-current="page"' : '' ?>><?= Icons::icon('flag') ?> <?= $followupOnly ? 'نمایش همه' : 'نیازمند پیگیری' ?></a>
        <?php endif; ?>
    </div>

    <form class="subscription-filter-form" method="post" action="subscriptions.php">
        <?= Csrf::fx_csrf_field() ?>
        <input type="hidden" name="action" value="service_lookup">
        <?php foreach (array_intersect_key($filters, array_flip(['owner', 'online', 'lookup', 'observation', 'followup'])) as $name => $value): ?>
            <?php if ($value !== ''): ?><input type="hidden" name="<?= $subscriptionEscape($name) ?>" value="<?= $subscriptionEscape($value) ?>"><?php endif; ?>
        <?php endforeach; ?>
        <div class="subscription-search">
            <label class="subscription-search__input">
                <?= Icons::icon('search') ?>
                <input type="search" name="q" autocomplete="off" spellcheck="false" aria-label="جست‌وجوی اشتراک"
                    placeholder="<?= isset($filters['lookup']) ? 'جست‌وجوی خصوصی فعال است' : 'نام، شناسه یا لینک اشتراک' ?>"
                    value="<?= $subscriptionEscape($query) ?>">
            </label>
            <button type="submit" class="btn btn-primary subscription-search-submit" aria-label="جست‌وجو" title="جست‌وجو"><?= Icons::icon('search') ?><span>جست‌وجو</span></button>
        </div>
        <details class="subscription-filter-panel">
            <summary class="btn btn-outline" aria-label="فیلتر و مرتب‌سازی" title="فیلتر و مرتب‌سازی">
                <?= Icons::icon('sliders') ?><span>فیلتر و مرتب‌سازی</span>
            </summary>
            <div class="subscription-filter-fields">
                <label>وضعیت
                    <select name="status" class="form-control">
                        <option value="">همه</option>
                        <?php foreach ($statusOptions as $value => $label): ?>
                            <option value="<?= $subscriptionEscape($value) ?>" <?= $status === $value ? 'selected' : '' ?>><?= $subscriptionEscape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>موقعیت
                    <select name="panel" class="form-control">
                        <option value="">همه</option>
                        <?php foreach ($panels as $name): ?>
                            <option value="<?= $subscriptionEscape($name) ?>" <?= $name === $location ? 'selected' : '' ?>><?= $subscriptionEscape($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>نام دقیق پلن <input class="form-control" name="product" maxlength="200" value="<?= $subscriptionEscape($product) ?>"></label>
                <label>حداکثر روز باقی‌مانده <input class="form-control" name="max_days" inputmode="numeric" dir="ltr" maxlength="4" value="<?= $subscriptionEscape($maxDays) ?>"></label>
                <label>حداکثر حجم باقی‌مانده (گیگ) <input class="form-control" name="max_gb" inputmode="decimal" dir="ltr" maxlength="8" value="<?= $subscriptionEscape($maxGb) ?>"></label>
                <label>مرتب‌سازی
                    <select name="sort" class="form-control">
                        <?php foreach (SubscriptionsPage::SORTS as $value => $label): ?>
                            <option value="<?= $subscriptionEscape($value) ?>" <?= $sort === $value ? 'selected' : '' ?>><?= $subscriptionEscape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit" class="btn btn-outline">اعمال فیلتر</button>
            </div>
        </details>
        <div class="subscription-filter-footer">
            <details>
                <summary>راهنمای جست‌وجو</summary>
                <p>برای حساب تلگرام از <bdi>@example</bdi> یا <bdi>tg:123456</bdi> و برای شمارهٔ سفارش از <bdi>order:AB123</bdi> استفاده کنید.</p>
            </details>
            <?php if ($filtered): ?><a href="<?= $subscriptionEscape($clearFilters) ?>">پاک‌کردن همه</a><?php endif; ?>
        </div>
        <?php if ($activeSubscriptionFilters !== [] || $lookupActive): ?>
            <div class="subscription-filter-chips" aria-label="فیلترهای فعال">
                <?php if ($lookupActive): ?>
                    <a href="<?= $subscriptionEscape($url(array_diff_key($filters, ['lookup' => true]))) ?>" aria-label="پاک‌کردن جست‌وجوی خصوصی">
                        جست‌وجوی خصوصی <?= Icons::icon('xmark') ?>
                    </a>
                <?php endif; ?>
                <?php foreach ($activeSubscriptionFilters as $filterName => $filterLabel): ?>
                    <a href="<?= $subscriptionEscape($url(array_replace($filters, [$filterName => '']))) ?>" aria-label="پاک‌کردن <?= $subscriptionEscape($filterLabel) ?>">
                        <?= $subscriptionEscape($filterLabel) ?> <?= Icons::icon('xmark') ?>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </form>

    <?php $onlineFailures = $listing['unavailable'] - ($listing['unsupported'] ?? 0);
          if ($onlineFailures > 0 || !empty($listing['unsupported'])): ?>
        <div class="subscription-notice" data-tone="warn" role="status">
            <?= Icons::icon('circle-exclamation') ?>
            <?php if ($onlineFailures > 0): ?>دریافت وضعیت آنلاین <?= $subscriptionNum($onlineFailures) ?> موقعیت ممکن نشد.<?php endif; ?>
            <?php if (!empty($listing['unsupported'])): ?><?= $subscriptionNum($listing['unsupported']) ?> موقعیت از این استعلام پشتیبانی نمی‌کنند.<?php endif; ?>
            فهرست بر اساس موقعیت‌های پاسخ‌گو است.
        </div>
    <?php endif; ?>

    <div class="subscription-results">
        <div class="subscription-results__heading">
            <h2><?= $followupOnly ? 'اشتراک‌های نیازمند پیگیری' : ($online ? 'اشتراک‌های آنلاین' : 'فهرست اشتراک‌ها') ?></h2>
            <?php if ($searchValid): ?><span><?= $subscriptionNum($listing['total']) ?> اشتراک</span><?php endif; ?>
        </div>
        <?php if ($listing['rows'] === []): ?>
            <div class="subscription-empty">
                <span class="subscription-icon"><?= Icons::icon('search') ?></span>
                <strong><?= !$searchValid ? 'نتیجه در دسترس نیست' : ($followupOnly ? 'اشتراک نیازمند پیگیری پیدا نشد' : ($online ? 'اشتراک آنلاینی پیدا نشد' : 'اشتراکی پیدا نشد')) ?></strong>
                <p><?= $filtered ? 'عبارت جست‌وجو یا فیلترها را تغییر دهید.' : ($online ? 'می‌توانید وضعیت آنلاین را دوباره بررسی کنید.' : 'هنوز اشتراکی در این فهرست ثبت نشده است.') ?></p>
                <?php if ($filtered): ?><a href="<?= $subscriptionEscape($clearFilters) ?>" class="btn btn-outline">پاک‌کردن فیلترها</a><?php endif; ?>
            </div>
        <?php else: ?>
            <form class="subscription-batch-bar" id="batch-selection" method="post" action="subscription_bulk.php">
                <?= Csrf::fx_csrf_field() ?><input type="hidden" name="scope" value="<?= $subscriptionEscape($batchScope) ?>">
                <label><input type="checkbox" data-select-batch> انتخاب ردیف‌های این صفحه</label>
                <button type="submit" class="btn btn-outline" name="action" value="start"><?= Icons::icon('sliders') ?> پیش‌نمایش هدیهٔ گروهی</button>
            </form>
            <script src="js/subscription-bulk.js?v=1" defer></script>
            <?php
            $subscriptionRows = $listing['rows'];
            $showSubscriptionOwner = true;
            $subscriptionRowUrl = static fn (array $row): string => $url($filters + [
                'id' => $row['id_invoice'], 'p' => $listing['page'] > 1 ? $listing['page'] : '',
            ]);
            require __DIR__ . '/rows.php';
            ?>
            <p class="subscription-data-note">روز و حجم باقی‌مانده بر اساس آخرین اطلاعات ذخیره‌شده‌اند.</p>
            <?php if ($listing['pages'] > 1): ?>
                <div class="subscription-pagination"><?= Pagination::fx_pager_html($listing['page'], $listing['pages'], $listing['total'], count($listing['rows']), 'subscriptions.php', array_filter($filters, static fn ($value) => $value !== '')) ?></div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
