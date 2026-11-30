<?php

use Faoxima\Admin\Web\Pages\FinancePage;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;

$base = 'finance.php?section=cards';
?>
<section class="aw-sheet aw-payment-cards" aria-labelledby="finance-cards">
    <header class="aw-sheet__head">
        <div><h2 id="finance-cards">کارت‌های دریافت وجه</h2><p>حساب‌های کارت‌به‌کارت ربات و مینی‌اپ</p></div>
        <?php if (!$adding): ?>
            <a class="btn btn-outline" href="<?= $base ?>&amp;card=new#card-editor"><?= Icons::icon('plus') ?> افزودن کارت</a>
        <?php endif; ?>
    </header>
    <?php if ($cardError !== ''): ?><p class="aw-notice aw-notice--error" role="alert"><?= $escape($cardError) ?></p><?php endif; ?>
    <?php if ($cards !== []): ?>
        <ul class="aw-card-list">
        <?php foreach ($cards as $card):
            $restricted = (int) $card['allowed_users'] > 0;
            $active = (int) $card['is_active'] === 1;
            $state = $restricted ? 'محدود به فهرست مجاز' : ($active ? 'فعال' : 'غیرفعال');
        ?>
            <li><a href="<?= $base ?>&amp;card=<?= $escape($card['id']) ?>#card-editor"
                <?= $editing !== null && $editing['id'] === $card['id'] ? 'aria-current="true"' : '' ?>>
                <span class="aw-card-list__icon"><?= Icons::icon('credit-card') ?></span>
                <span class="aw-card-list__identity"><strong><?= $escape($card['namecard']) ?></strong>
                    <bdi dir="ltr"><?= $escape(FinancePage::mask($card['cardnumber'])) ?></bdi>
                </span>
                <span class="aw-card-state" data-state="<?= $restricted ? 'limited' : ($active ? 'active' : 'inactive') ?>"><?= $escape($state) ?></span>
            </a></li>
        <?php endforeach; ?>
        </ul>
    <?php elseif ($cardError === ''): ?>
        <p class="aw-note">هنوز کارتی برای دریافت وجه ثبت نشده است.</p>
    <?php endif; ?>
    <?php if ($adding || $editing !== null):
        $editorUrl = $base . '&card=' . ($adding ? 'new' : $editing['id']);
    ?>
        <form id="card-editor" class="aw-sheet__group aw-form" method="post" action="<?= $escape($editorUrl) ?>#card-editor" autocomplete="off">
            <h3><?= $adding ? 'افزودن کارت' : 'ویرایش کارت' ?></h3>
            <?= Csrf::fx_csrf_field() ?>
            <input type="hidden" name="save_card" value="1">
            <input type="hidden" name="card_id" value="<?= $escape($editing['id'] ?? '') ?>">
            <input type="hidden" name="revision" value="<?= $escape(FinancePage::cardRevision($editing, $sessionKey)) ?>">
            <div class="aw-edit-grid">
                <?php if ($adding): ?>
                    <label class="aw-field">شماره کارت<input name="number" dir="ltr" inputmode="numeric" maxlength="28" required></label>
                <?php else: ?>
                    <div class="aw-field"><span>شماره کارت</span><bdi class="aw-card-number" dir="ltr"><?= $escape($editing['cardnumber']) ?></bdi></div>
                <?php endif; ?>
                <label class="aw-field">نام دارنده یا بانک<input name="holder" value="<?= $escape($editing['namecard'] ?? '') ?>" maxlength="<?= max(160, mb_strlen((string) ($editing['namecard'] ?? ''))) ?>" required></label>
                <label class="aw-field">وضعیت کارت
                    <select name="active" data-native-select>
                        <option value="0">غیرفعال</option>
                        <option value="1" <?= (int) ($editing['is_active'] ?? 0) === 1 ? 'selected' : '' ?>>فعال</option>
                    </select>
                </label>
            </div>
            <?php if ((int) ($editing['allowed_users'] ?? 0) > 0): ?>
                <p class="aw-note">افراد فهرست مجاز در هر دو وضعیت به این کارت دسترسی دارند.</p>
            <?php endif; ?>
            <footer>
                <button class="btn btn-primary" type="submit"><?= Icons::icon('save') ?> <?= $adding ? 'افزودن کارت' : 'ذخیرهٔ کارت' ?></button>
                <a class="btn btn-outline" href="<?= $base ?>">بستن</a>
            </footer>
        </form>
    <?php endif; ?>
</section>
