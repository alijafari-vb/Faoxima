<?php

use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Orders\Pricing\PlanPrices;

$groups = PlanPrices::audience($pricingProduct['agent'] ?? 'all');
$rolePrices = PlanPrices::overrides($pricingProduct);
$baseId = $pricingPrefix . '_price_f';
$hintId = $pricingPrefix . '_pricing_hint';
$roleIcons = ['f' => 'user', 'n' => 'users', 'n2' => 'bolt'];
?>
<fieldset class="product-pricing" data-product-pricing aria-describedby="<?= $hintId ?>">
    <legend>قیمت و گروه‌های خریدار</legend>
    <div class="product-pricing__base">
        <div>
            <label for="<?= $baseId ?>">قیمت پایه</label>
            <p id="<?= $hintId ?>">برای مشتری و نماینده‌ای که قیمت اختصاصی ندارد.</p>
        </div>
        <div class="product-money">
            <input type="text" id="<?= $baseId ?>" class="form-control" data-money data-price-base
                   name="price_product" value="<?= htmlspecialchars((string) ($pricingProduct['price_product'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                   inputmode="numeric" aria-describedby="<?= $hintId ?>" placeholder="۰" required>
            <span aria-hidden="true">تومان</span>
        </div>
    </div>
    <div class="product-pricing__grid" id="<?= $pricingPrefix ?>_pricing">
        <?php foreach (PlanPrices::GROUPS as $role => $label):
            $id = $pricingPrefix . '_price_' . $role;
            $offered = in_array($role, $groups, true);
        ?>
            <div class="product-pricing__tier" data-price-tier>
                <label class="product-pricing__group">
                    <span class="product-pricing__identity"><?= Icons::icon($roleIcons[$role]) ?><span><?= $label ?></span></span>
                    <input type="checkbox" class="product-pricing__switch" role="switch" name="purchase_groups[]" value="<?= $role ?>"
                           aria-label="عرضه به <?= $label ?>" <?= $offered ? 'checked' : '' ?>>
                </label>
                <?php if ($role === 'f'): ?>
                    <div class="product-pricing__effective">
                        <span>قیمت فروش</span>
                        <bdi data-price-effective>قیمت پایه</bdi>
                    </div>
                <?php else: ?>
                    <div class="product-pricing__override" data-price-override>
                        <label for="<?= $id ?>">قیمت اختصاصی <small>اختیاری</small></label>
                        <div class="product-money">
                            <input type="text" id="<?= $id ?>" class="form-control" data-money name="role_price[<?= $role ?>]"
                                   value="<?= htmlspecialchars((string) ($rolePrices[$role] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                   inputmode="numeric" placeholder="قیمت پایه">
                            <span aria-hidden="true">تومان</span>
                        </div>
                    </div>
                <?php endif; ?>
                <p class="product-pricing__unavailable">برای این گروه عرضه نمی‌شود.</p>
            </div>
        <?php endforeach; ?>
    </div>
    <input type="hidden" name="purchase_groups[]" value="">
    <p class="product-pricing__error" data-pricing-error role="alert" hidden></p>
</fieldset>
