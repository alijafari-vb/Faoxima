<?php

use Faoxima\Payments\Crypto\Bep20;
use Faoxima\Admin\Web\Support\Csrf;

$stateLabels = [
    'accepted' => 'تسویه ثبت شد، تحویل در صف', 'delivered' => 'تکمیل شد', 'unmatched_amount' => 'مبلغ بدون فاکتور',
    'outside_window' => 'خارج از مهلت', 'invoice_closed' => 'فاکتور بسته یا لغوشده', 'used_hash' => 'هش قبلاً استفاده شده',
    'ambiguous' => 'بیش از یک انتقال هم‌مبلغ', 'delivery_review' => 'نیاز به بررسی تحویل',
    'internal_transfer' => 'انتقال داخلی یا ایجاد توکن',
];
$transferUrl = $sectionUrl . ($bep20Review ? '&transfers=review' : '');
?>
<section class="aw-sheet" id="bep20-monitor">
    <header class="aw-sheet__head">
        <div><h2>پایش واریزهای BEP20</h2><p><?= Bep20::ready($bep20Stream) ? 'شبکه آماده است. آخرین بلوک قطعی بررسی‌شده ' . $escape(number_format((int) $bep20Stream['block_number'])) : 'پایش برای صدور فاکتور خودکار آماده نیست.' ?></p></div>
        <a class="btn btn-outline" href="<?= $escape($sectionUrl . ($bep20Review ? '' : '&transfers=review')) ?>#bep20-monitor">
            <?= $bep20Review ? 'همهٔ انتقال‌ها' : 'موارد نیازمند بررسی' ?>
        </a>
    </header>
    <?php if ($bep20Stream && $bep20Stream['last_error'] !== ''): ?>
        <p class="aw-sheet__note">همگام‌سازی متوقف شده است. کد وضعیت <code dir="ltr"><?= $escape($bep20Stream['last_error']) ?></code></p>
    <?php endif; ?>
    <?php if ($bep20Transfers === []): ?>
        <p class="aw-sheet__note">انتقالی برای نمایش ثبت نشده است.</p>
    <?php else: ?>
        <div class="aw-sheet__group">
            <?php foreach (array_slice($bep20Transfers, 0, 25) as $transfer): ?>
                <section class="aw-sheet__group">
                    <p><strong dir="ltr"><?= $escape(Bep20::amountDisplay($transfer['amount_units'])) ?> USDT</strong> · <?= $escape($stateLabels[$transfer['state']] ?? $transfer['state']) ?></p>
                    <p><time><?= $escape(date('Y/m/d H:i:s', (int) $transfer['block_time'])) ?></time>
                        <?php if ($transfer['order_id'] !== null): ?> · فاکتور <bdi><?= $escape($transfer['order_id']) ?></bdi><?php endif; ?>
                        · <a href="https://bscscan.com/tx/<?= $escape($transfer['tx_hash']) ?>" target="_blank" rel="noopener noreferrer">مشاهدهٔ انتقال در شبکه</a>
                    </p>
                    <?php if ($transfer['reviewed_at'] !== null): ?>
                        <p>بررسی مدیر <bdi><?= $escape($transfer['reviewed_by']) ?></bdi> · <?= $escape($transfer['review_note']) ?></p>
                    <?php elseif (!in_array($transfer['state'], ['accepted','delivered'], true)): ?>
                        <details class="aw-sheet__group--advanced">
                            <summary>ثبت نتیجهٔ بررسی</summary>
                            <form method="post" class="aw-form" action="<?= $escape($sectionUrl) ?>">
                                <?= Csrf::fx_csrf_field() ?>
                                <input type="hidden" name="review_bep20_transfer" value="1">
                                <input type="hidden" name="tx_hash" value="<?= $escape($transfer['tx_hash']) ?>">
                                <input type="hidden" name="log_index" value="<?= (int) $transfer['log_index'] ?>">
                                <label class="aw-field"><span>یادداشت بررسی</span><textarea name="note" rows="2" maxlength="500" required></textarea></label>
                                <p class="aw-sheet__note">این فرم نتیجهٔ بررسی را ثبت می‌کند. اصلاح موجودی از صفحهٔ کاربر انجام می‌شود.</p>
                                <button type="submit" class="btn btn-outline">ذخیرهٔ نتیجه</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
            <?php if ($bep20Page > 1): ?><a class="btn btn-outline" href="<?= $escape($transferUrl . '&page=' . ($bep20Page - 1)) ?>#bep20-monitor">صفحهٔ قبل</a><?php endif; ?>
            <?php if (count($bep20Transfers) > 25 && $bep20Page < 10000): ?><a class="btn btn-outline" href="<?= $escape($transferUrl . '&page=' . ($bep20Page + 1)) ?>#bep20-monitor">صفحهٔ بعد</a><?php endif; ?>
        </div>
    <?php endif; ?>
</section>
