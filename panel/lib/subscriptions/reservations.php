<?php

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Services\Renewal\Reservations;
use Faoxima\Services\Renewal\RenewalText;

?>
<?php if ($reservations !== []): ?>
    <section class="subscription-surface subscription-history" id="subscription-reservations">
        <div class="subscription-section-head"><h2><?= Icons::icon('hourglass') ?> تمدیدهای رزروی</h2></div>
        <div class="subscription-reservations">
            <?php foreach ($reservations as $reservation):
                $reservationMeta = Claims::decode($reservation['fulfillment'])['admin_web'] ?? [];
                $reservationBefore = Claims::decode($reservation['before_state']) ?? [];
                $reservationAfter = Claims::decode($reservation['result_state']) ?? [];
                $reservationTone = match ($reservation['status']) {
                    'applied' => 'good', 'failed', 'cancelled' => 'danger',
                    'retry', 'reconciling' => 'warn', default => 'neutral',
                };
                $reservationIssue = (string) ($reservation['last_error'] ?? '');
            ?>
                <article class="subscription-reservation">
                    <div class="subscription-reservation__title">
                        <h3>رزرو <bdi>#<?= $subscriptionEscape($reservation['id']) ?></bdi></h3>
                        <span class="subscription-status" data-tone="<?= $reservationTone ?>"><?= $subscriptionEscape(Reservations::rxReservationStatusLabel($reservation['status'])) ?></span>
                    </div>
                    <div class="subscription-reservation__terms">
                        <bdi><?= $subscriptionEscape(RenewalText::rxRenewalFormatDays($reservation['time_day'])) ?></bdi>
                        <span>·</span>
                        <bdi><?= $subscriptionEscape(RenewalText::rxRenewalFormatBytes((float) $reservation['new_limit_gb'] * RX_PF_GIB)) ?></bdi>
                        <?php if ($reservationMeta !== []): ?><span>· رایگان</span><?php endif; ?>
                    </div>
                    <p><?= $subscriptionEscape(Reservations::rxReservationTriggerLabel($reservation['trigger_type'], $reservation['trigger_at'], $reservation['conditions'])) ?></p>
                    <?php if ($reservationIssue !== '' && $reservation['status'] !== 'applied'): ?>
                        <p class="subscription-reservation__issue"><?= $subscriptionEscape(match (true) {
                            str_contains($reservationIssue, 'identity_changed') => 'هویت اشتراک از زمان ثبت رزرو تغییر کرده است.',
                            str_contains($reservationIssue, 'panel_read_failed'), str_contains($reservationIssue, 'panel_identity_unavailable') => 'اطلاعات پنل به‌طور کامل در دسترس نبود.',
                            str_contains($reservationIssue, 'service_missing_on_panel') => 'اشتراک در پنل پیدا نشد.',
                            str_contains($reservationIssue, 'admin_blocked') => 'اشتراک غیرفعال است و تمدید منتظر بررسی است.',
                            default => 'نتیجهٔ اجرا نیاز به بررسی دارد.',
                        }) ?></p>
                    <?php endif; ?>
                    <details class="subscription-reservation__detail">
                        <summary>سوابق و تنظیمات رزرو</summary>
                        <dl class="subscription-data">
                            <div><dt>روش تمدید</dt><dd><?= $subscriptionEscape(RenewalText::rxRenewalPolicyLabel($reservation['policy'], short: true)) ?></dd></div>
                            <div><dt>آخرین تغییر</dt><dd><bdi dir="ltr"><?= $subscriptionEscape($date((int) $reservation['updated_at'])) ?></bdi></dd></div>
                            <?php if ($reservationMeta !== []): ?>
                                <div><dt>شناسهٔ مدیر</dt><dd><bdi><?= $subscriptionEscape($reservationMeta['actor'] ?? '—') ?></bdi></dd></div>
                                <div><dt>دلیل</dt><dd><bdi><?= $subscriptionEscape($reservationMeta['reason'] ?? '—') ?></bdi></dd></div>
                                <?php if (isset($reservationMeta['cancelled_by'])): ?>
                                    <div><dt>لغو توسط مدیر</dt><dd><bdi><?= $subscriptionEscape($reservationMeta['cancelled_by']) ?></bdi></dd></div>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (isset($reservationBefore['data_limit'], $reservationBefore['expire'], $reservationAfter['data_limit'], $reservationAfter['expire'])): ?>
                                <div><dt>قبل از اجرا</dt><dd><bdi><?= $subscriptionEscape($traffic((int) $reservationBefore['data_limit'])) ?></bdi> · <?= $subscriptionEscape($expiry((int) $reservationBefore['expire'])) ?></dd></div>
                                <div><dt>پس از اجرا</dt><dd><bdi><?= $subscriptionEscape($traffic((int) $reservationAfter['data_limit'])) ?></bdi> · <?= $subscriptionEscape($expiry((int) $reservationAfter['expire'])) ?></dd></div>
                            <?php endif; ?>
                        </dl>
                    </details>
                    <?php if ($reservationMeta !== [] && $reservation['status'] === 'pending' && (int) $reservation['attempt_count'] === 0 && empty($reservation['stage'])): ?>
                        <details class="subscription-reservation__detail">
                            <summary>لغو رزرو</summary>
                            <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>#subscription-reservations">
                                <?= Csrf::fx_csrf_field() ?>
                                <input type="hidden" name="action" value="cancel_reservation">
                                <input type="hidden" name="reservation" value="<?= (int) $reservation['id'] ?>">
                                <button class="btn btn-soft-danger" type="submit">تأیید لغو رزرو</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
