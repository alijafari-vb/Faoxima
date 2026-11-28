<?php

use Faoxima\Orders\Pricing\PlanPrices;

$groups = PlanPrices::audience($pricingProduct['agent'] ?? 'all');
$rolePrices = PlanPrices::overrides($pricingProduct);
?>
<fieldset class="product-pricing">
    <legend>عرضه و قیمت‌گذاری</legend>
    <p>گروه‌های خریدار را انتخاب کنید. قیمت خالی نماینده از قیمت پایه استفاده می‌کند.</p>
    <input type="hidden" name="purchase_groups[]" value="">
    <div class="product-pricing__grid" id="<?= $pricingPrefix ?>_pricing">
        <?php foreach (PlanPrices::GROUPS as $role => $label):
            $id = $pricingPrefix . '_price_' . $role;
            $amount = $role === 'f' ? ($pricingProduct['price_product'] ?? '') : ($rolePrices[$role] ?? '');
            ?>
            <div class="product-pricing__tier">
                <label class="product-pricing__group">
                    <input type="checkbox" name="purchase_groups[]" value="<?= $role ?>" <?= in_array($role, $groups, true) ? 'checked' : '' ?>>
                    <?= $label ?>
                </label>
                <label class="product-pricing__label" for="<?= $id ?>"><?= $role === 'f' ? 'قیمت پایه (تومان)' : 'قیمت (تومان)' ?></label>
                <input type="text" id="<?= $id ?>" class="form-control" data-money
                       name="<?= $role === 'f' ? 'price_product' : "role_price[$role]" ?>"
                       value="<?= htmlspecialchars((string) $amount, ENT_QUOTES, 'UTF-8') ?>"
                       <?= $role === 'f' ? 'required' : 'placeholder="قیمت پایه"' ?>>
            </div>
        <?php endforeach; ?>
    </div>
</fieldset>
