<?php

use Faoxima\Admin\Web\Pages\DirectCryptoSettings;
use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Payments\Crypto\ManualCrypto;

$networks = DirectCryptoSettings::networks();
?>
<?php if ($cryptoError !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($cryptoError) ?></p><?php endif; ?>
<?php if ($cryptoWallets !== []): ?>
    <section class="aw-sheet">
        <header class="aw-sheet__head">
            <div><h2>کیف پول‌های دریافت</h2><p>برای هر شبکه، نشانی عمومی کیف پول و روش بررسی رسید را ببینید.</p></div>
        </header>
        <?php foreach ($cryptoWallets as $code => $wallet):
            $manual = $wallet['verification_mode'] === 'manual';
            $walletEnabled = (int) $wallet['enabled'] === 1;
            $status = !$walletEnabled ? 'غیرفعال' : (ManualCrypto::crypto_wallet_usable($wallet) ? 'فعال' : 'نشانی نیاز به اصلاح دارد');
            $editable = isset($networks[$code]) && strcasecmp($wallet['network'], $networks[$code][0]) === 0
                && ($code === 'USDT_BEP20' || $wallet['verification_mode'] === $networks[$code][2]);
        ?>
            <details class="aw-sheet__group aw-sheet__group--advanced">
                <summary>
                    <span><?= $escape($wallet['label'] ?: $code) ?></span>
                    <span> · <?= $status ?> · <?= $manual ? 'بررسی دستی' : 'بررسی با هش' ?></span>
                </summary>
                <?php if ($editable): ?>
                    <form class="aw-form" method="post" action="<?= $escape($sectionUrl) ?>" autocomplete="off">
                        <?= Csrf::fx_csrf_field() ?>
                        <input type="hidden" name="save_crypto_wallet" value="1">
                        <input type="hidden" name="currency" value="<?= $escape($code) ?>">
                        <input type="hidden" name="revision" value="<?= $escape(PanelSettings::revision($wallet, $sessionKey)) ?>">
                        <div class="aw-edit-grid">
                            <label class="aw-field">
                                <span>نشانی عمومی کیف پول <bdi><?= $escape($wallet['network']) ?></bdi></span>
                                <input name="address" dir="ltr" spellcheck="false" maxlength="255" value="<?= $escape($wallet['wallet_address']) ?>">
                            </label>
                            <?php if ($code === 'USDT_BEP20'): ?>
                                <label class="aw-field">
                                    <span>شیوهٔ تأیید فاکتور جدید</span>
                                    <select name="verification_mode" data-native-select>
                                        <option value="automated" <?= !$manual ? 'selected' : '' ?>>هش‌چکر</option>
                                        <option value="manual" <?= $manual ? 'selected' : '' ?>>هش و بررسی دستی رسید</option>
                                    </select>
                                </label>
                            <?php endif; ?>
                            <label class="aw-field aw-toggle">
                                <span>پذیرش فاکتور جدید</span>
                                <input type="hidden" name="enabled" value="0">
                                <input type="checkbox" role="switch" name="enabled" value="1" <?= $walletEnabled ? 'checked' : '' ?>>
                            </label>
                        </div>
                        <?php if ($manual): ?><p class="aw-sheet__note">مشتری هش و تصویر رسید را می‌فرستد و مدیر پرداخت را بررسی می‌کند.</p><?php endif; ?>
                        <?php if (trim((string) $wallet['wallet_memo']) !== ''): ?><p class="aw-sheet__note">این نشانی یادداشت پرداخت دارد. تغییر نشانی یا یادداشت از تنظیمات ربات انجام می‌شود.</p><?php endif; ?>
                        <button type="submit" class="btn btn-primary"><?= Icons::icon('save') ?> ذخیرهٔ کیف پول</button>
                    </form>
                <?php else: ?>
                    <p class="aw-sheet__note" dir="ltr"><?= $escape($wallet['wallet_address']) ?></p>
                    <p class="aw-sheet__note">ویرایش این شبکه از تنظیمات پرداخت در ربات انجام می‌شود.</p>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
