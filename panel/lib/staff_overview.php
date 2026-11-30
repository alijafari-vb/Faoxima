<?php

use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelNavigation;

$staffGroups = PanelNavigation::groups($result, $adminnumber ?? null);
$escapeStaff = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>نمای کلی | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=workspace1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=1">
    <script src="js/theme.js?v=workspace1" defer></script>
</head>
<body><div id="container">
<?php require dirname(__DIR__) . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-hero">
        <div class="aw-hero__identity"><span class="aw-hero__mark"><?= Icons::icon('house') ?></span>
            <div><h1>نمای کلی</h1><p><?= $escapeStaff(PanelAccess::label($result, $adminnumber ?? null)) ?></p></div>
        </div>
    </header>
    <div class="aw-report-grid">
        <?php foreach ($staffGroups as [$label, $icon, $items]): ?>
            <section class="aw-card">
                <header class="aw-card__head"><h2><?= $escapeStaff($label) ?></h2></header>
                <nav class="aw-tabs" aria-label="<?= $escapeStaff($label) ?>">
                    <?php foreach ($items as [$url, $title, $itemIcon]): ?>
                        <a href="<?= $escapeStaff($url) ?>"><?= Icons::icon($itemIcon) ?> <?= $escapeStaff($title) ?></a>
                    <?php endforeach; ?>
                </nav>
            </section>
        <?php endforeach; ?>
    </div>
</div></main>
</div></body></html>
