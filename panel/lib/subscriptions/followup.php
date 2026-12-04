<?php

use Faoxima\Admin\Web\Pages\SubscriptionFollowups;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
?>
<section class="subscription-surface">
    <div class="subscription-section-head"><h2><?= Icons::icon('flag') ?> وضعیت پیگیری</h2></div>
    <?php if (!$followupAvailable): ?>
        <div class="subscription-notice" data-tone="warn" role="status"><?= Icons::icon('circle-exclamation') ?> پیگیری و یادداشت‌ها پس از اجرای ارتقای پایگاه داده در دسترس‌اند.</div>
    <?php else: ?>
        <div class="subscription-followup-body subscription-followup-state">
            <div>
                <span class="subscription-status" data-tone="<?= $needsFollowup ? 'warn' : 'neutral' ?>"><span class="subscription-dot"></span>
                    <?= $needsFollowup ? 'نیازمند پیگیری' : ($followupState === null ? 'بدون پیگیری فعال' : 'پیگیری بسته شده') ?>
                </span>
                <?php if ($followupState !== null): ?>
                    <p>آخرین تغییر توسط مدیر <bdi><?= $subscriptionEscape($followupState['actor_id']) ?></bdi> · <bdi dir="ltr"><?= $subscriptionEscape($date((int) $followupState['created_at'])) ?></bdi></p>
                <?php endif; ?>
            </div>
            <div class="subscription-buttons">
                <a class="btn btn-outline" href="<?= $subscriptionEscape($url(['followup' => '1'])) ?>">فهرست پیگیری‌ها</a>
                <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>">
                    <?= Csrf::fx_csrf_field() ?>
                    <input type="hidden" name="action" value="set_followup">
                    <input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>">
                    <input type="hidden" name="expected" value="<?= $subscriptionEscape($followupState['id'] ?? '0') ?>">
                    <input type="hidden" name="followup_state" value="<?= $needsFollowup ? '0' : '1' ?>">
                    <button class="btn btn-primary" type="submit"><?= Icons::icon($needsFollowup ? 'circle-check' : 'flag') ?> <?= $needsFollowup ? 'بستن پیگیری' : 'علامت‌گذاری برای پیگیری' ?></button>
                </form>
            </div>
        </div>
    <?php endif; ?>
</section>
<?php if ($followupAvailable): ?>
    <section class="subscription-surface" aria-labelledby="subscription-notes-heading" id="subscription-notes">
        <div class="subscription-section-head"><h2 id="subscription-notes-heading"><?= Icons::icon('list') ?> یادداشت‌ها و تغییرات پیگیری</h2></div>
        <div class="subscription-followup-body">
            <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>" class="subscription-note-form">
                <?= Csrf::fx_csrf_field() ?>
                <input type="hidden" name="action" value="add_note">
                <input type="hidden" name="request" value="<?= bin2hex(random_bytes(16)) ?>">
                <label for="subscription-note">یادداشت داخلی</label>
                <p id="subscription-note-hint">برای مدیران پنل قابل مشاهده است. حداکثر <?= $subscriptionNum(SubscriptionFollowups::NOTE_LENGTH) ?> نویسه.</p>
                <textarea class="form-control" id="subscription-note" name="body" rows="3" maxlength="<?= SubscriptionFollowups::NOTE_LENGTH ?>" required
                    aria-describedby="subscription-note-hint" dir="auto"><?= $subscriptionEscape($noteDraft) ?></textarea>
                <button class="btn btn-primary" type="submit">ثبت یادداشت</button>
            </form>
            <?php if ($notes['rows'] === []): ?>
                <p class="subscription-profile-muted"><?= $notesBefore === '' ? 'هنوز یادداشت یا رویداد پیگیری ثبت نشده است.' : 'رویداد قدیمی‌تری پیدا نشد.' ?></p>
            <?php else: ?>
                <ul class="subscription-note-list">
                    <?php foreach ($notes['rows'] as $entry): ?>
                        <li>
                            <div>
                                <strong><?= $entry['followup'] === null ? 'یادداشت داخلی' : ((int) $entry['followup'] === 1 ? 'شروع پیگیری' : 'بستن پیگیری') ?></strong>
                                <span>مدیر <bdi><?= $subscriptionEscape($entry['actor_id']) ?></bdi></span>
                                <time datetime="<?= gmdate(DATE_ATOM, (int) $entry['created_at']) ?>"><bdi dir="ltr"><?= $subscriptionEscape($date((int) $entry['created_at'])) ?></bdi></time>
                            </div>
                            <?php if ($entry['body'] !== ''): ?><p dir="auto"><?= $subscriptionEscape($entry['body']) ?></p><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($notesBefore !== '' || $notes['older'] !== ''): ?>
                <nav class="subscription-buttons" aria-label="صفحه‌بندی یادداشت‌ها">
                    <?php if ($notesBefore !== ''): ?><a class="btn btn-outline" href="<?= $subscriptionEscape($detailUrl) ?>#subscription-notes">تازه‌ترین موارد</a><?php endif; ?>
                    <?php if ($notes['older'] !== ''): ?><a class="btn btn-outline" href="<?= $subscriptionEscape($detailLink('followup', ['notes_before' => $notes['older']])) ?>#subscription-notes">موارد قدیمی‌تر <?= Icons::icon('chevron-left') ?></a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
