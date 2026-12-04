<?php

use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionTable;

$escapeSubscriptionRow = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$subscriptionRowStatuses = SubscriptionsPage::statuses();
$directoryNow = time();
?>
<div class="subscription-rows">
    <table class="subscription-directory<?= $showSubscriptionOwner ? '' : ' subscription-directory--profile' ?>" role="table" aria-label="<?= $showSubscriptionOwner ? 'فهرست اشتراک‌ها' : 'اشتراک‌های اخیر کاربر' ?>">
        <thead>
            <tr>
                <th scope="col">اشتراک</th>
                <?php if ($showSubscriptionOwner): ?><th scope="col">کاربر و موقعیت</th><?php endif; ?>
                <th scope="col">روز باقی‌مانده</th>
                <th scope="col">حجم باقی‌مانده</th>
                <th scope="col">آخرین وضعیت</th>
                <th scope="col" aria-label="جزئیات"></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($subscriptionRows as $subscriptionRow):
            $rowPanelId = $subscriptionRow['panel_user_id'] ?? ServiceSearch::cachedPanelUserId($subscriptionRow);
            $rowIdentity = $rowPanelId === null ? 'سفارش' : 'شناسه';
            $rowLocation = $subscriptionRow['Service_location'];
            $rowState = ServiceSearch::listStatus($subscriptionRow, $directoryNow);
            $rowName = $subscriptionRow['username'];
            $rowDetails = $escapeSubscriptionRow($subscriptionRowUrl($subscriptionRow));
            $rowDays = $subscriptionRow['days_remaining'];
            $rowBytes = $subscriptionRow['remaining_bytes'];
            $storedInfo = json_decode((string)($subscriptionRow['user_info'] ?? ''), true);
            $missingAt = (int) ($storedInfo['admin_missing_at'] ?? 0);
            $sampleAt = (int)($storedInfo['traffic_sample']['checked_at'] ?? 0);
            $rowExpiry = $subscriptionRow['expires_at'] ?? null;
            $rowDayLabel = match ($rowDays) {
                null => in_array($rowState, ['on_hold', 'send_on_hold'], true) ? 'در انتظار اولین اتصال' : 'داده در دسترس نیست',
                -1 => 'نامحدود',
                0 => 'پایان‌یافته',
                1 => $rowExpiry > $directoryNow && $rowExpiry - $directoryNow < 86400 ? 'کمتر از یک روز' : '۱ روز',
                default => Pagination::fx_persian_num($rowDays) . ' روز',
            };
            $rowTrafficLabel = match ($rowBytes) {
                null => 'داده در دسترس نیست',
                -1 => 'نامحدود',
                0 => 'اتمام حجم',
                default => Pagination::fx_persian_num(strtr(SubscriptionTable::formatTraffic($rowBytes), [
                    '<1GB' => 'کمتر از ۱ گیگ', '.' => '٫', 'EB' => ' اگزابایت', 'PB' => ' پتابایت', 'TB' => ' ترابایت',
                    'GB' => ' گیگ', 'MB' => ' مگ', 'KB' => ' کیلوبایت', 'B' => ' بایت',
                ])),
            };
        ?>
            <tr role="row">
                <td role="cell" class="subscription-directory__identity">
                    <a class="subscription-name-link" href="<?= $rowDetails ?>">
                        <bdi><?= $escapeSubscriptionRow($rowName) ?></bdi>
                        <?php if (!$showSubscriptionOwner): ?><?= Icons::icon('chevron-left') ?><?php endif; ?>
                    </a>
                    <div class="subscription-directory__meta">
                        <span><?= $rowIdentity ?> <bdi><?= $escapeSubscriptionRow($rowPanelId ?? $subscriptionRow['id_invoice']) ?></bdi></span>
                        <?php if (!empty($subscriptionRow['needs_followup'])): ?>
                            <span class="subscription-status subscription-followup-marker" data-tone="warn"><?= Icons::icon('flag') ?> نیازمند پیگیری</span>
                        <?php endif; ?>
                        <?php if (!$showSubscriptionOwner): ?><span class="subscription-directory__location"><?= $escapeSubscriptionRow($rowLocation) ?></span><?php endif; ?>
                        <?php if ($rowPanelId !== null && $showSubscriptionOwner): ?><small>سفارش <bdi><?= $escapeSubscriptionRow($subscriptionRow['id_invoice']) ?></bdi></small><?php endif; ?>
                        <?php if ($missingAt > $directoryNow - 86400): ?><small>ناموجود در آخرین بررسی · <bdi><?= $escapeSubscriptionRow(jdate('Y/m/d H:i', $missingAt)) ?></bdi></small><?php endif; ?>
                        <?php if ($sampleAt > 0): ?><small><?= $directoryNow - $sampleAt > \Faoxima\Cron\Monitoring\PanelHealth::FRESH_SECONDS ? 'نمونهٔ قدیمی مصرف' : 'نمونهٔ مصرف' ?> <bdi><?= $escapeSubscriptionRow(jdate('Y/m/d H:i', $sampleAt)) ?></bdi></small><?php endif; ?>
                    </div>
                </td>
                <?php if ($showSubscriptionOwner):
                    $rowTelegram = ServiceSearch::telegramUsername($subscriptionRow['owner_username'] ?? '');
                ?>
                    <td role="cell" class="subscription-directory__owner">
                        <a class="subscription-owner-link" aria-label="پروفایل کاربر <?= $escapeSubscriptionRow($rowTelegram ?? $subscriptionRow['id_user']) ?>"
                            href="user.php?id=<?= $escapeSubscriptionRow(rawurlencode($subscriptionRow['id_user'])) ?>">
                            <bdi><?= $escapeSubscriptionRow($rowTelegram === null ? $subscriptionRow['id_user'] : '@' . $rowTelegram) ?></bdi>
                        </a>
                        <span class="subscription-directory__location"><?= $escapeSubscriptionRow($rowLocation) ?></span>
                    </td>
                <?php endif; ?>
                <td role="cell" class="subscription-directory__metric subscription-directory__days">
                    <span class="subscription-directory__metric-label">روز باقی‌مانده</span>
                    <bdi class="subscription-metric" data-tone="<?= $rowDays === 0 ? 'danger' : ($rowDays > 0 && $rowDays < 5 ? 'warn' : 'neutral') ?>"><?= $rowDayLabel ?></bdi>
                </td>
                <td role="cell" class="subscription-directory__metric subscription-directory__bytes">
                    <span class="subscription-directory__metric-label">حجم باقی‌مانده</span>
                    <bdi class="subscription-metric" data-tone="<?= $rowBytes === 0 ? 'danger' : ($rowBytes > 0 && $rowBytes < 1024 ** 3 ? 'warn' : 'neutral') ?>">
                        <?= $escapeSubscriptionRow($rowTrafficLabel) ?>
                    </bdi>
                </td>
                <td role="cell" class="subscription-directory__status">
                    <span class="subscription-status" data-tone="<?= SubscriptionsPage::statusTone($rowState) ?>">
                        <span class="subscription-dot"></span><?= $escapeSubscriptionRow($subscriptionRowStatuses[$rowState] ?? 'نامشخص') ?>
                    </span>
                </td>
                <td role="cell" class="subscription-directory__action">
                    <?php if (!empty($batchScope)): ?>
                        <input type="checkbox" form="batch-selection" name="ids[]" value="<?= $escapeSubscriptionRow($subscriptionRow['id_invoice']) ?>" aria-label="انتخاب <?= $escapeSubscriptionRow($rowName) ?>">
                    <?php endif; ?>
                    <a href="<?= $rowDetails ?>" class="subscription-directory__open" aria-label="جزئیات <?= $escapeSubscriptionRow($rowName) ?>">
                        <span>جزئیات</span><?= Icons::icon('chevron-left') ?>
                    </a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
