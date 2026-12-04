<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelNavigation;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Payments\Receipts\ReceiptActions;
use Faoxima\Payments\Receipts\ReceiptRuntime;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

$adminWebPage = 'workspace.php';
$admin = PanelAccess::current() ?? [];
$areas = PanelNavigation::areas($admin, $adminnumber ?? null);
$key = $_GET['area'] ?? '';
$area = is_string($key) ? ($areas[$key] ?? null) : null;
$invalid = $key !== '' && $area === null;
if ($invalid) {
    http_response_code(404);
}
$title = $area[0] ?? 'ابزارهای مدیریت';
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$queueCounts = [];
if ($key === 'finance' && $area !== null) {
    try {
        $queueCounts['receipts.php'] = (int) $pdo->query('SELECT COUNT(*) FROM Payment_report WHERE '
            . ReceiptActions::rxReceiptListScopeSql() . " AND payment_Status = 'waiting'")->fetchColumn();
        if (ReceiptRuntime::rx_sbv_has_schema()) {
            $queueCounts['forapp.php'] = (int) $pdo->query("SELECT COUNT(*) FROM card_sms_payment csp
                JOIN Payment_report pr ON pr.id_order = csp.id_order WHERE pr.payment_Status = 'waiting'")->fetchColumn();
        }
    } catch (Throwable $exception) {
        error_log('[web finance directory queue] ' . $exception::class);
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($title) ?> | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=workspace1">
    <script src="js/theme.js?v=workspace1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper panel-directory">
    <header class="panel-directory__head">
        <?php if ($area !== null || $invalid): ?><a href="workspace.php" class="text-link"><?= Icons::icon('arrow-right') ?> همهٔ ابزارها</a><?php endif; ?>
        <h1><?= Icons::icon($area[1] ?? 'grid') ?> <?= $escape($title) ?></h1>
    </header>
    <?php if ($invalid): ?>
        <p class="card" role="status">این بخش در دسترس نیست.</p>
    <?php elseif ($area === null): ?>
        <div class="panel-directory__grid">
            <?php foreach ($areas as $areaKey => [$name, $icon, $sections]):
                $items = array_merge(...array_values($sections));
                $examples = array_slice(array_column($items, 1), 0, 3);
            ?>
                <a class="panel-directory__area card" href="workspace.php?area=<?= $escape($areaKey) ?>">
                    <span class="panel-directory__icon"><?= Icons::icon($icon) ?></span>
                    <div><h2><?= $escape($name) ?></h2><p><?= $escape(implode('، ', $examples)) ?></p></div>
                    <?= Icons::icon('chevron-left', 'svg-icon panel-directory__arrow') ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <?php foreach ($area[2] as $sectionTitle => $items): ?>
            <section class="card panel-directory__section">
                <h2><?= $escape($sectionTitle) ?></h2>
                <ul>
                    <?php foreach ($items as [$url, $label, $icon, $description]): ?>
                        <li><a href="<?= $escape($url) ?>">
                            <span class="panel-directory__icon"><?= Icons::icon($icon) ?></span>
                            <span><strong><?= $escape($label) ?></strong>
                                <?php if (!empty($queueCounts[$url])): ?><span class="aw-status" data-state="pending"><?= Pagination::fx_persian_num($queueCounts[$url]) ?> در انتظار</span><?php endif; ?>
                                <small><?= $escape($description) ?></small></span>
                            <?= Icons::icon('chevron-left', 'svg-icon panel-directory__arrow') ?>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
</div></main></div></body></html>
