<?php
use Faoxima\Admin\Web\Pages\SubscriptionWorkspace;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Services\Subscriptions\SubscriptionTable;
use Faoxima\Services\Subscriptions\TrafficTrend;
$workspaceForm = static function (string $operation) use ($workspaceFormTokens, $subscriptionEscape): void {
    echo Csrf::fx_csrf_field();
    echo '<input type="hidden" name="action" value="' . $subscriptionEscape($operation) . '">';
    echo '<input type="hidden" name="workspace_token" value="' . $subscriptionEscape($workspaceFormTokens[$operation]) . '">';
};
$workspaceIdentity = SubscriptionWorkspace::verifiedIdentity($invoice, $snapshot);
$forecast = TrafficTrend::forecast($invoice, time());
?>
<section class="subscription-surface subscription-analytics" id="subscription-analytics">
    <div class="subscription-section-head"><h2><?= Icons::icon('clock') ?> روند واقعی مصرف</h2><span class="subscription-eyebrow">۳۰ روز اخیر</span></div>
    <?php if (!$workspaceReady): ?>
        <p class="subscription-data-note">ذخیره‌سازی در دسترس نیست؛ نصب نسخه را بررسی کنید.</p>
    <?php elseif (count($workspaceSamples) < 2): ?>
        <p class="subscription-data-note">برای نمایش روند حداقل دو نمونه در بازه‌های متفاوت لازم است. نمونه‌ها هنگام بررسی جزئیات یا همگام‌سازی عادی سرویس ثبت می‌شوند.</p>
    <?php else:
        $first = (int) $workspaceSamples[0]['checked_at'];
        $last = (int) $workspaceSamples[array_key_last($workspaceSamples)]['checked_at'];
        $peak = max(1, ...array_map(static fn(array $s): int => (int)$s['used_bytes'], $workspaceSamples));
        $points = [];
        foreach ($workspaceSamples as $sample) {
            $points[] = sprintf('%.2F,%.2F', 16+((int)$sample['checked_at']-$first)/max(1,$last-$first)*568, 156-(int)$sample['used_bytes']/$peak*140);
        }
    ?>
        <div class="subscription-chart">
            <svg viewBox="0 0 600 174" role="img" aria-label="نمودار مقادیر ثبت‌شده مصرف اشتراک" direction="ltr">
                <path d="M16 16H584 M16 86H584 M16 156H584" class="subscription-chart-grid" fill="none"/>
                <polyline points="<?= $subscriptionEscape(implode(' ', $points)) ?>" class="subscription-chart-line" fill="none" stroke-width="3" vector-effect="non-scaling-stroke"/>
                <?php foreach ($points as $i => $point): [$x,$y] = explode(',', $point); ?>
                    <circle cx="<?= $x ?>" cy="<?= $y ?>" r="3" class="subscription-chart-point"><title><?= $subscriptionEscape($date((int)$workspaceSamples[$i]['checked_at']) . ' — ' . SubscriptionTable::formatTraffic((int)$workspaceSamples[$i]['used_bytes'])) ?></title></circle>
                <?php endforeach; ?>
            </svg>
            <div class="subscription-chart-caption"><bdi><?= $subscriptionEscape($date($first)) ?></bdi><bdi><?= $subscriptionEscape($date($last)) ?></bdi></div>
            <p class="subscription-data-note">مصرف تجمعی گزارش‌شده در زمان نمونه‌برداری؛ کاهش نمودار ممکن است ناشی از بازنشانی مصرف باشد. این نمودار مصرف روزانه نیست.</p>
            <details><summary>مقادیر دقیق نمونه‌ها</summary><div class="subscription-table-wrap"><table class="subscription-table"><thead><tr><th>زمان</th><th>مصرف</th><th>سقف حجم</th></tr></thead><tbody>
            <?php foreach (array_reverse($workspaceSamples) as $sample): ?><tr><td><?= $subscriptionEscape($date((int)$sample['checked_at'])) ?></td><td><?= $subscriptionEscape(SubscriptionTable::formatTraffic((int)$sample['used_bytes'])) ?></td><td><?= $subscriptionEscape($traffic((int)$sample['limit_bytes'])) ?></td></tr><?php endforeach; ?>
            </tbody></table></div></details>
        </div>
    <?php endif; ?>
    <?php if ($forecast !== null): ?><p class="subscription-data-note">برآورد پایان حجم با روند ثبت‌شده: <?= $subscriptionEscape($date($forecast['estimated_at'])) ?> (تخمینی)</p><?php endif; ?>
</section>
<section class="subscription-surface" id="subscription-tools">
    <div class="subscription-section-head"><h2><?= Icons::icon('link') ?> ابزارهای اشتراک</h2></div>
    <?php if (!$workspaceReady): ?><p class="subscription-data-note">ابزارهای تکمیلی تا آماده شدن پایگاه داده غیرفعال هستند.</p><?php else: ?>
    <div class="subscription-tools-grid">
        <?php if ($workspaceIdentity && $snapshot['link'] !== ''): ?>
        <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>" target="_blank" class="subscription-tool-card">
            <?php $workspaceForm('workspace_qr'); ?><input type="hidden" name="confirmed" value="1">
            <h3>QR اتصال</h3><p>تولید محلی، بدون ارسال لینک به سرویس خارجی.</p>
            <button type="submit" class="btn btn-outline"><?= Icons::icon('link') ?> نمایش QR</button>
        </form>
        <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>" class="subscription-tool-card">
            <?php $workspaceForm('workspace_send'); ?>
            <h3>ارسال لینک از بات</h3><p>گیرنده: مالک فعلی <bdi><?= $subscriptionEscape($invoice['id_user']) ?></bdi></p>
            <label><input type="checkbox" name="confirmed" value="1" required> ارسال به این کاربر را تأیید می‌کنم</label>
            <button type="submit" class="btn btn-primary"><?= Icons::icon('message') ?> ارسال لینک</button>
        </form>
        <?php endif; ?>
        <?php if ($workspaceIdentity && in_array($snapshot['status'], ['active','on_hold'], true)): ?>
        <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>" class="subscription-tool-card">
            <?php $workspaceForm('workspace_transfer'); ?>
            <h3>انتقال مالکیت</h3><p>شرایط انتقال و عملیات باز در موتور اصلی بررسی می‌شوند. در ربکا لینک قبلی تغییر می‌کند؛ در سایر پنل‌ها ممکن است مالک قبلی همچنان لینک اتصال را داشته باشد.</p>
            <label>شناسه تلگرام مقصد<input name="recipient" inputmode="numeric" dir="ltr" maxlength="24" required class="form-control"></label>
            <label><input type="checkbox" name="confirmed" value="1" required> انتقال مالکیت به شناسه واردشده را تأیید می‌کنم</label>
            <button type="submit" class="btn btn-soft-danger">انتقال مالکیت</button>
        </form>
        <?php endif; ?>
        <?php if ($workspaceIdentity && ($panel['type'] ?? '') === 'rebecca' && in_array($snapshot['status'], ['active','limited','expired'], true)): ?>
        <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>" class="subscription-tool-card">
            <?php $workspaceForm('workspace_rotate'); ?>
            <h3>بازنشانی لینک اتصال</h3><p>لینک قبلی ممکن است از کار بیفتد. پس از تأیید، لینک جدید را به مالک تحویل دهید.</p>
            <label><input type="checkbox" name="confirmed" value="1" required> بازنشانی لینک را تأیید می‌کنم</label>
            <button type="submit" class="btn btn-soft-danger">بازنشانی لینک</button>
        </form>
        <?php endif; ?>
        <?php if ($workspaceDestinations !== []): ?>
        <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>" class="subscription-tool-card">
            <?php $workspaceForm('workspace_move'); ?>
            <h3>تغییر موقعیت سرویس</h3><p>مانده زمان و حجم به مقصد منتقل می‌شود. هزینه مطابق سیاست عادی بات از مالک کسر می‌شود.</p>
            <label>پنل مقصد و هزینه
                <select name="destination" class="form-control" required>
                    <option value="">انتخاب مقصد</option>
                    <?php foreach ($workspaceDestinations as $code => $destination): ?>
                        <option value="<?= $subscriptionEscape($code) ?>"><?= $subscriptionEscape($destination['panel']['name_panel']) ?> — <?= $subscriptionNum(number_format($destination['price'])) ?> تومان</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><input type="checkbox" name="confirmed" value="1" required> مقصد و هزینه نمایش‌داده‌شده را تأیید می‌کنم</label>
            <button type="submit" class="btn btn-soft-danger">انتقال به پنل مقصد</button>
        </form>
        <?php endif; ?>
        <form method="post" action="<?= $subscriptionEscape($detailUrl) ?>" class="subscription-tool-card">
            <?php $workspaceForm('workspace_note'); ?>
            <h3>یادداشت داخلی مدیر</h3><p>فقط مدیران؛ بدون لینک یا اطلاعات اتصال.</p>
            <textarea name="note" rows="3" maxlength="1000" required class="form-control" aria-label="متن یادداشت"></textarea>
            <button type="submit" class="btn btn-outline">ثبت یادداشت</button>
        </form>
    </div>
    <?php if ($workspaceNotes !== []): ?>
        <div class="subscription-notes">
        <?php foreach ($workspaceNotes as $note): ?><article><small>مدیر <bdi><?= $subscriptionEscape($note['actor']) ?></bdi> · <?= $subscriptionEscape($date((int)$note['created_at'])) ?></small><p><?= $subscriptionEscape($note['note']) ?></p></article><?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php endif; ?>
</section>
