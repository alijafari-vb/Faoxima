<?php if ($__hdr_can_manage_subscriptions): ?>
<nav class="catalog-sections" aria-label="کاتالوگ">
    <a class="btn btn-outline btn-sm" href="product.php"<?= $__current === 'product.php' ? ' aria-current="page"' : '' ?>>پلن‌ها و قیمت‌گذاری</a>
    <a class="btn btn-outline btn-sm" href="category.php"<?= $__current === 'category.php' ? ' aria-current="page"' : '' ?>>دسته‌بندی‌ها</a>
</nav>
<?php endif; ?>
