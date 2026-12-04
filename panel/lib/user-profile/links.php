<?php
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;

$ownerReference = rawurlencode('tg:' . $userId);
$links = [
    'invoice.php' => ['سفارش‌ها', 'receipt', ''],
    'payment.php' => ['پرداخت‌ها', 'credit-card', ''],
    'receipts.php' => ['رسیدها', 'list', ''],
    'tickets.php' => ['تیکت‌ها', 'ticket', '&status=all'],
];
$links = array_filter($links, static fn (string $page): bool => PanelAccess::allows($__header_admin, $page, 'GET', $__owner), ARRAY_FILTER_USE_KEY);
?>
<?php if ($links !== []): ?>
<section class="user-profile-card" aria-labelledby="profile-related-title">
    <h2 id="profile-related-title"><?= Icons::icon('list') ?> پرونده‌های مرتبط</h2>
    <div class="user-profile-links">
        <?php foreach ($links as $page => [$label, $icon, $extra]): ?>
        <a href="<?= $escape($page . '?q=' . $ownerReference . $extra) ?>"><?= Icons::icon($icon) ?> <span><?= $label ?></span> <?= Icons::icon('chevron-left') ?></a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
