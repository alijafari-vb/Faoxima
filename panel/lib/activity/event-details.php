<?php

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

$showActivityValue = static fn (mixed $value): string => $value === null || $value === '' ? 'ثبت نشده' : $escapeActivity($value);
$source = ActivityHistory::SOURCES[$entry['source_table']] ?? 'ثبت عملیات';
$subjectLabel = $subscription !== null ? 'اشتراک هنگام اقدام' : 'حساب کاربر';
?>
<details class="fx-activity__details">
    <summary><?= Icons::icon('chevron-left') ?> جزئیات رویداد</summary>
    <div class="fx-activity__record">
        <section class="fx-activity__record-section" aria-label="<?= $subjectLabel ?>">
            <h3><?= $subjectLabel ?></h3>
            <dl>
                <?php if ($subscription !== null): ?>
                    <div><dt>شماره سفارش</dt><dd>
                        <?php if ($activityInvoice === ''): ?>
                            <a href="subscriptions.php?id=<?= rawurlencode($entry['invoice_id']) ?>&amp;detail_view=history#activity-history"><bdi><?= $escapeActivity($entry['invoice_id']) ?></bdi></a>
                        <?php else: ?><bdi><?= $escapeActivity($entry['invoice_id']) ?></bdi><?php endif; ?>
                    </dd></div>
                    <?php foreach (['username' => 'نام اشتراک', 'panel_user_id' => 'شناسهٔ اشتراک', 'panel' => 'پنل'] as $key => $label):
                        $captured = $subscription[$key];
                        $current = $subscription['current_' . $key];
                    ?>
                        <div><dt><?= $label ?></dt><dd>
                            <bdi><?= $showActivityValue($captured) ?></bdi>
                            <?php if ($current !== null && $current !== '' && $current !== $captured): ?>
                                <small>فعلی <bdi><?= $escapeActivity($current) ?></bdi></small>
                            <?php endif; ?>
                        </dd></div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <div><dt>شناسهٔ تلگرام کاربر</dt><dd>
                    <?php if ($entry['user_id'] !== $activityUser || $activityInvoice !== ''): ?>
                        <a href="user.php?id=<?= rawurlencode($entry['user_id']) ?>&amp;profile_view=history#activity-history"><bdi><?= $escapeActivity($entry['user_id']) ?></bdi></a>
                    <?php else: ?><bdi><?= $escapeActivity($entry['user_id']) ?></bdi><?php endif; ?>
                </dd></div>
                <?php if (!empty($entry['related_user_id']) && $entry['related_user_id'] !== $entry['user_id']): ?>
                    <div><dt>کاربر مرتبط</dt><dd><a href="user.php?id=<?= rawurlencode($entry['related_user_id']) ?>&amp;profile_view=history#activity-history"><bdi><?= $escapeActivity($entry['related_user_id']) ?></bdi></a></dd></div>
                <?php endif; ?>
            </dl>
        </section>

        <section class="fx-activity__record-section" aria-label="ثبت و نتیجهٔ اقدام">
            <h3>ثبت و نتیجهٔ اقدام</h3>
            <dl>
                <div><dt>شناسهٔ رویداد</dt><dd><bdi><?= $escapeActivity($entry['id']) ?></bdi></dd></div>
                <div><dt>مرحلهٔ ثبت</dt><dd><?= $escapeActivity(ActivityHistory::PHASES[$entry['phase']] ?? 'ثبت‌شده') ?></dd></div>
                <div><dt>زمان ثبت</dt><dd><bdi><?= $escapeActivity($activityTime) ?></bdi></dd></div>
                <div><dt>انجام‌دهنده</dt><dd><?= $escapeActivity($actor) ?><?php if (!empty($entry['actor_id'])): ?> <bdi><?= $escapeActivity($entry['actor_id']) ?></bdi><?php endif; ?></dd></div>
                <div><dt>مسیر ثبت</dt><dd><?= $escapeActivity($channel) ?></dd></div>
                <div><dt>نتیجه</dt><dd><?= $escapeActivity($activityState) ?></dd></div>
                <div><dt>مرجع ثبت</dt><dd><?= $escapeActivity($source) ?> <bdi><?= $escapeActivity($entry['source_id']) ?></bdi></dd></div>
                <?php if ($amount !== null): ?><div><dt>مبلغ</dt><dd><bdi><?= Pagination::fx_persian_num(number_format($amount)) ?></bdi> تومان</dd></div><?php endif; ?>
            </dl>
        </section>

        <?php if ($entry['source_table'] === 'panel_settings'):
            $saved = json_decode((string) $entry['details'], true)['settings'] ?? [];
        ?>
            <?php if (is_array($saved) && $saved !== []): ?>
                <section class="fx-activity__record-section fx-activity__record-section--changes">
                    <h3>تغییرات تنظیمات</h3>
                    <dl>
                        <?php foreach ($saved as $item): if (!is_array($item) || !is_string($item['label'] ?? null)) continue; ?>
                            <div class="fx-activity__change"><dt><?= $escapeActivity($item['label']) ?></dt><dd>
                                <?php if (($item['updated'] ?? false) === true): ?>به‌روزرسانی شد
                                <?php else: ?>
                                    <span><small>قبل</small> <bdi><?= $showActivityValue(is_scalar($item['before'] ?? null) ? $item['before'] : null) ?></bdi></span>
                                    <span><small>بعد</small> <bdi><?= $showActivityValue(is_scalar($item['after'] ?? null) ? $item['after'] : null) ?></bdi></span>
                                <?php endif; ?>
                            </dd></div>
                        <?php endforeach; ?>
                    </dl>
                </section>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($changes !== [] || $details !== []): ?>
            <section class="fx-activity__record-section fx-activity__record-section--changes" aria-label="تغییرات و مقادیر">
                <h3>تغییرات و مقادیر</h3>
                <dl>
                    <?php foreach ($changes as $field => [$before, $after]):
                        if (!isset($activityFieldLabels[$field]) || ($before !== null && !is_scalar($before)) || ($after !== null && !is_scalar($after))) {
                            continue;
                        }
                    ?>
                        <div class="fx-activity__change">
                            <dt><?= $escapeActivity($activityFieldLabels[$field]) ?></dt>
                            <dd>
                                <span><small>قبل</small> <bdi><?= $showActivityValue($activityValue($field, $before)) ?></bdi></span>
                                <span><small>بعد</small> <bdi><?= $showActivityValue($activityValue($field, $after)) ?></bdi></span>
                            </dd>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ($details as $field => $value): ?>
                        <div><dt><?= $escapeActivity($activityFieldLabels[$field]) ?></dt><dd><bdi><?= $escapeActivity($activityValue($field, $value)) ?></bdi></dd></div>
                    <?php endforeach; ?>
                </dl>
            </section>
        <?php endif; ?>
    </div>
</details>
