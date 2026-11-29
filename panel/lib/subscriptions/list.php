<?php

use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionTable;

$clearFilters = $url(['owner' => $owner, 'online' => $filters['online']]);
$filtered = $query !== '' || isset($filters['lookup']) || $status !== '' || $location !== '' || $filters['sort'] !== '';
$statusOptions = SubscriptionsPage::statusOptions();
if ($online) {
    $statusOptions = array_intersect_key($statusOptions, ['active' => true, 'sendedwarn' => true]);
}
?>
<section class="subscription-workspace">
    <div class="subscription-toolbar">
        <nav class="subscription-tabs" aria-label="نوع فهرست">
            <a href="<?= $subscriptionEscape($url(array_replace($filters, ['online' => '']))) ?>" <?= !$online ? 'aria-current="page"' : '' ?>>
                <?= Icons::icon('list') ?> همهٔ اشتراک‌ها
            </a>
            <a href="<?= $subscriptionEscape($url(array_replace($filters, ['online' => '1']))) ?>" <?= $online ? 'aria-current="page"' : '' ?>>
                <span class="subscription-dot" data-tone="good"></span> اشتراک‌های آنلاین
            </a>
        </nav>
        <?php if ($online): ?>
            <a class="btn btn-outline" href="<?= $subscriptionEscape($url($filters)) ?>"><?= Icons::icon('refresh') ?> تازه‌سازی</a>
        <?php endif; ?>
    </div>

    <form class="subscription-filter-form" method="post" action="subscriptions.php">
        <?= Csrf::fx_csrf_field() ?>
        <input type="hidden" name="action" value="service_lookup">
        <?php foreach (array_intersect_key($filters, array_flip(['owner', 'online', 'lookup'])) as $name => $value): ?>
            <?php if ($value !== ''): ?><input type="hidden" name="<?= $subscriptionEscape($name) ?>" value="<?= $subscriptionEscape($value) ?>"><?php endif; ?>
        <?php endforeach; ?>
        <div class="subscription-search">
            <label class="subscription-search__input">
                <?= Icons::icon('search') ?>
                <input type="search" name="q" autocomplete="off" spellcheck="false" aria-label="جست‌وجوی اشتراک"
                    placeholder="<?= isset($filters['lookup']) ? 'جست‌وجوی خصوصی فعال است' : 'نام، شناسه یا لینک اشتراک' ?>"
                    value="<?= $subscriptionEscape($query) ?>">
            </label>
            <button type="submit" class="btn btn-primary"><?= Icons::icon('search') ?> جست‌وجو</button>
        </div>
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
            <label>مرتب‌سازی
                <select name="sort" class="form-control">
                    <?php foreach (SubscriptionsPage::SORTS as $value => $label): ?>
                        <option value="<?= $subscriptionEscape($value) ?>" <?= $sort === $value ? 'selected' : '' ?>><?= $subscriptionEscape($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit" class="btn btn-outline">اعمال فیلتر</button>
        </div>
        <div class="subscription-filter-footer">
            <details>
                <summary>راهنمای جست‌وجو</summary>
                <p>برای حساب تلگرام از <bdi>@example</bdi> یا <bdi>tg:123456</bdi> و برای شمارهٔ سفارش از <bdi>order:AB123</bdi> استفاده کنید.</p>
            </details>
            <?php if ($filtered): ?><a href="<?= $subscriptionEscape($clearFilters) ?>">پاک‌کردن فیلترها</a><?php endif; ?>
        </div>
    </form>

    <?php if ($listing['unavailable'] > 0): ?>
        <div class="subscription-notice" data-tone="warn" role="status">
            <?= Icons::icon('circle-exclamation') ?>
            وضعیت آنلاین <?= $subscriptionNum($listing['unavailable']) ?> موقعیت در دسترس نیست. نتیجه بر اساس موقعیت‌های پاسخ‌گو است.
        </div>
    <?php endif; ?>

    <div class="subscription-results">
        <div class="subscription-results__heading">
            <h2><?= $online ? 'اشتراک‌های آنلاین' : 'فهرست اشتراک‌ها' ?></h2>
            <?php if ($searchValid): ?><span><?= $subscriptionNum($listing['total']) ?> اشتراک</span><?php endif; ?>
        </div>
        <?php if ($listing['rows'] === []): ?>
            <div class="subscription-empty">
                <span class="subscription-icon"><?= Icons::icon('search') ?></span>
                <strong><?= !$searchValid ? 'نتیجه در دسترس نیست' : ($online ? 'اشتراک آنلاینی پیدا نشد' : 'اشتراکی پیدا نشد') ?></strong>
                <p><?= $filtered ? 'عبارت جست‌وجو یا فیلترها را تغییر دهید.' : ($online ? 'می‌توانید وضعیت آنلاین را دوباره بررسی کنید.' : 'هنوز اشتراکی در این فهرست ثبت نشده است.') ?></p>
                <?php if ($filtered): ?><a href="<?= $subscriptionEscape($clearFilters) ?>" class="btn btn-outline">پاک‌کردن فیلترها</a><?php endif; ?>
            </div>
        <?php else: ?>
            <div class="subscription-table-wrap">
                <table class="subscription-table" role="table">
                    <thead><tr><th scope="col">اشتراک</th><th scope="col">کاربر تلگرام</th><th scope="col">موقعیت</th><th scope="col">روز باقی‌مانده</th><th scope="col">حجم باقی‌مانده</th><th scope="col">وضعیت ثبت‌شده</th></tr></thead>
                    <tbody>
                    <?php foreach ($listing['rows'] as $row):
                        $panelId = $row['panel_user_id'] ?? ServiceSearch::cachedPanelUserId($row);
                        $username = ServiceSearch::telegramUsername($row['owner_username'] ?? '');
                        $label = $statusLabels[$row['Status']] ?? 'نامشخص';
                        $days = $row['days_remaining'];
                        $bytes = $row['remaining_bytes'];
                    ?>
                        <tr role="row">
                            <td role="cell" class="subscription-table__name">
                                <a class="subscription-name-link" href="<?= $subscriptionEscape($url($filters + ['id' => $row['id_invoice'], 'p' => $listing['page'] > 1 ? $listing['page'] : ''])) ?>">
                                    <bdi><?= $subscriptionEscape($row['username']) ?></bdi><?= Icons::icon('chevron-left') ?>
                                </a>
                                <?php if ($panelId !== null): ?><small>شناسه <bdi><?= $subscriptionEscape($panelId) ?></bdi></small>
                                <?php else: ?><small>سفارش <bdi><?= $subscriptionEscape($row['id_invoice']) ?></bdi></small><?php endif; ?>
                            </td>
                            <td role="cell" data-label="کاربر"><a class="text-link" href="user.php?id=<?= $subscriptionEscape(rawurlencode($row['id_user'])) ?>"><bdi><?= $subscriptionEscape($username !== null ? '@' . $username : $row['id_user']) ?></bdi></a></td>
                            <td role="cell" data-label="موقعیت"><?= $subscriptionEscape($row['Service_location']) ?></td>
                            <td role="cell" data-label="روز باقی‌مانده"><bdi class="subscription-metric" data-tone="<?= $days === 0 ? 'danger' : ($days > 0 && $days < 5 ? 'warn' : 'neutral') ?>"><?= $days === null ? '—' : ($days === -1 ? 'نامحدود' : $subscriptionNum($days)) ?></bdi></td>
                            <td role="cell" data-label="حجم باقی‌مانده"><bdi class="subscription-metric" data-tone="<?= $bytes === 0 ? 'danger' : ($bytes > 0 && $bytes < 1024 ** 3 ? 'warn' : 'neutral') ?>"><?= $subscriptionEscape($bytes === -1 ? 'نامحدود' : SubscriptionTable::formatTraffic($bytes)) ?></bdi></td>
                            <td role="cell" class="subscription-table__status">
                                <span class="subscription-status" data-tone="<?= $statusTone($row['Status']) ?>"><span class="subscription-dot"></span><?= $subscriptionEscape($label) ?></span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="subscription-data-note">روز و حجم باقی‌مانده بر اساس آخرین اطلاعات ذخیره‌شده‌اند.</p>
            <?php if ($listing['pages'] > 1): ?>
                <div class="subscription-pagination"><?= Pagination::fx_pager_html($listing['page'], $listing['pages'], $listing['total'], count($listing['rows']), 'subscriptions.php', array_filter($filters, static fn ($value) => $value !== '')) ?></div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
