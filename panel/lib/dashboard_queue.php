<?php

use Faoxima\Admin\Web\Pages\DashboardQueue;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

$queueEscape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<section class="dashboard-queue aw" aria-labelledby="dashboard-queue-title">
    <header class="aw-card__head"><h2 id="dashboard-queue-title">منتظر اقدام</h2></header>
    <div class="dashboard-queue__grid">
        <?php foreach (DashboardQueue::items($pdo) as [$label, $icon, $href, $quantity]): ?>
            <a class="dashboard-queue__item" href="<?= $queueEscape($href) ?>">
                <span class="aw-metric__icon"><?= Icons::icon($icon) ?></span>
                <span class="dashboard-queue__label"><?= $queueEscape($label) ?></span>
                <bdi class="dashboard-queue__count" data-pending="<?= (int) ($quantity > 0) ?>"><?= $quantity === null ? 'نامشخص' : Pagination::fx_persian_num(number_format($quantity)) ?></bdi>
            </a>
        <?php endforeach; ?>
    </div>
</section>
