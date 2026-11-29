<?php

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Services\Renewal\Reservations;
use Faoxima\Services\Renewal\RenewalText;

$events = [];
foreach ($history['renewals'] as $row) {
    $context = Claims::decode($row['finalize_context']) ?? [];
    $before = Claims::decode($row['before_state']) ?? [];
    $target = Claims::decode($row['target_state']) ?? [];
    $result = Claims::decode($row['result_state']) ?? [];
    $state = $row['state'];
    $quick = $context['quick'] ?? '';
    $achieved = $state === 'verified' && isset($result['data_limit'], $result['expire']);
    $final = $achieved ? $result : $target;
    $values = match ($quick) {
        'vol' => [$traffic((int) ($before['data_limit'] ?? 0)), $traffic((int) ($final['data_limit'] ?? 0))],
        'days' => [
            $expiry((int) ($before['expire'] ?? 0), $target['before_pending_duration'] ?? null, ($before['status'] ?? '') === 'on_hold'),
            $expiry((int) ($final['expire'] ?? 0), $final['pending_duration'] ?? $target['target_pending_duration'] ?? null, !empty($target['target_pending'])),
        ],
        default => [
            isset($before['data_limit'], $before['expire'])
                ? $traffic((int) $before['data_limit']) . ' · ' . $expiry((int) $before['expire'], $target['before_pending_duration'] ?? null, ($before['status'] ?? '') === 'on_hold')
                : '—',
            isset($final['data_limit'], $final['expire'])
                ? $traffic((int) $final['data_limit']) . ' · ' . $expiry((int) $final['expire'], $final['pending_duration'] ?? $target['target_pending_duration'] ?? null, !empty($target['target_pending']))
                : '—',
        ],
    };
    $finalize = $row['finalize_state'];
    $displayState = $state === 'verified' && $finalize === 'pending' ? 'finalizing' : $state;
    $events[] = [(int) $row['updated_at'], SubscriptionActions::LABELS[$quick] ?? 'تمدید مدیریتی',
        $context['adm'] ?? '—', $context['reason'] ?? '—', $finalize === 'invalid' ? 'review' : $displayState, $values[0], $values[1], $row['op_id']];
}
foreach ($history['status'] as $row) {
    $context = Claims::decode($row['output']) ?? [];
    $events[] = [(int) $row['time'], SubscriptionActions::LABELS[$context['target'] ?? ''] ?? 'تغییر وضعیت',
        $context['admin'] ?? '—', $context['reason'] ?? '—', $row['status'],
        $liveLabels[$context['before'] ?? ''] ?? '—', $liveLabels[$context['after'] ?? $context['target'] ?? ''] ?? '—', ''];
}
usort($events, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
?>
<section class="subscription-surface subscription-history" aria-labelledby="subscription-history-heading">
    <div class="subscription-section-head"><h2 id="subscription-history-heading"><?= Icons::icon('clock') ?> سوابق عملیات مدیریتی</h2></div>
    <?php if ($events === []): ?>
        <p class="subscription-history-empty">هنوز عملیات مدیریتی برای این اشتراک ثبت نشده است.</p>
    <?php else: ?>
        <div class="subscription-table-wrap">
            <table class="subscription-table subscription-history-table">
                <thead><tr><th>زمان آخرین تغییر</th><th>عملیات</th><th>شناسهٔ مدیر</th><th>دلیل</th><th>قبل</th><th>نتیجه یا هدف</th><th>وضعیت</th></tr></thead>
                <tbody>
                    <?php foreach (array_slice($events, 0, 20) as [$time, $name, $actor, $why, $state, $before, $after, $reference]): ?>
                        <tr>
                            <td><bdi><?= $subscriptionEscape($date($time)) ?></bdi></td>
                            <td><?= $subscriptionEscape($name) ?><?php if ($reference !== ''): ?><small class="subscription-reference"><bdi><?= $subscriptionEscape($reference) ?></bdi></small><?php endif; ?></td>
                            <td><bdi><?= $subscriptionEscape($actor) ?></bdi></td>
                            <td class="subscription-reason"><?= $subscriptionEscape($why) ?></td>
                            <td><bdi><?= $subscriptionEscape($before) ?></bdi></td>
                            <td><bdi><?= $subscriptionEscape($after) ?></bdi></td>
                            <td><span class="badge <?= $state === 'verified' ? 'badge-success' : 'badge-info' ?>"><?= $subscriptionEscape($operationLabels[$state] ?? 'نامشخص') ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php if ($history['reservations'] !== []): ?>
    <section class="subscription-surface subscription-history" id="subscription-reservations">
        <div class="subscription-section-head"><h2><?= Icons::icon('hourglass') ?> تمدیدهای رزروی</h2></div>
        <div class="subscription-reservations">
            <?php foreach ($history['reservations'] as $reservation):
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
                            <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>">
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
