<?php

use Faoxima\Admin\Web\Pages\SubscriptionActions;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Payments\Fulfillment\Claims;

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
        default => ['—', '—'],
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
    <section class="subscription-surface subscription-history">
        <div class="subscription-section-head"><h2><?= Icons::icon('hourglass') ?> تمدیدهای رزرو در جریان</h2></div>
        <div class="subscription-table-wrap">
            <table class="subscription-table subscription-history-table">
                <thead><tr><th>شناسهٔ رزرو</th><th>حجم (گیگابایت)</th><th>زمان (روز)</th><th>وضعیت</th></tr></thead>
                <tbody>
                <?php foreach ($history['reservations'] as $reservation): ?>
                    <tr>
                        <td><bdi><?= $subscriptionEscape($reservation['id']) ?></bdi></td>
                        <td><?= $subscriptionEscape((float) $reservation['new_limit_gb'] ?: 'نامحدود') ?></td>
                        <td><?= $subscriptionEscape((float) $reservation['time_day'] ?: 'نامحدود') ?></td>
                        <td><?= $subscriptionEscape($operationLabels[$reservation['status']] ?? 'نامشخص') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
