<?php

require_once __DIR__ . '/../src/bootstrap.php';

ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') {
    http_response_code(503);
    header('Retry-After: 3600');
    exit;
}

$sessionUser = $_SESSION['user'] ?? null;
if (!is_string($sessionUser) || !\Faoxima\Admin\Security\WebAccess::findByUsername($pdo, $sessionUser)) {
    header('Location: login.php');
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'panel/text.php is now read-only. Edit texts from panel/textbot.php.';
    exit;
}

$faoximaLiveText = \Faoxima\Admin\Web\Pages\TextRequestHelpers::liveOverlay($pdo, __DIR__ . '/../text.json');
$baseText = json_decode(file_get_contents(__DIR__ . '/../text.json'), true)['fa'] ?? [];
$groups = array_keys($faoximaLiveText);
$group = is_string($_GET['group'] ?? null) && in_array($_GET['group'], $groups, true) ? $_GET['group'] : '';
$q = \Faoxima\Admin\Web\Support\SearchFilter::fx_search_current();
$matches = [];
$collect = static function (array $nodes, array $defaults, string $prefix) use (&$collect, &$matches, $q): void {
    foreach ($nodes as $key => $value) {
        $path = $prefix === '' ? $key : $prefix . '.' . $key;
        if (is_array($value)) {
            $collect($value, (array)($defaults[$key] ?? []), $path);
        } elseif ($q === '' || mb_stripos($path . ' ' . $value . ' ' . ($defaults[$key] ?? ''), $q) !== false) {
            $matches[] = [$path, (string)$value, $defaults[$key] ?? null];
        }
    }
};
$collect($group === '' ? $faoximaLiveText : [$group => $faoximaLiveText[$group]], $baseText, '');
$total = count($matches);
$pages = max(1, (int)ceil($total / 12));
$page = max(1, min($pages, (int)($_GET['p'] ?? 1)));
$rows = array_slice($matches, ($page - 1) * 12, 12);
$escape = static fn ($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>مرجع متن‌های ربات</title>
<link rel="stylesheet" href="css/theme.css?v=ux2"><link rel="stylesheet" href="css/admin-workspace.css?v=2"><script src="js/theme.js?v=dark62" defer></script>
</head><body><div id="container"><?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-hero"><div><a class="text-link" href="textbot.php">بازگشت به ویرایشگر</a><h1>مرجع متن‌های ربات</h1>
        <p>متن فعلی هر کلید را ببینید و تغییرات آن را با متن پایه مقایسه کنید.</p></div></header>
    <form class="ux-query" method="get" role="search">
        <label>کلید یا عبارت<input class="form-control" type="search" name="q" value="<?= $escape($q) ?>"></label>
        <label>گروه<select class="form-control" name="group"><option value="">همهٔ گروه‌ها</option>
            <?php foreach ($groups as $key): ?><option <?= $key === $group ? 'selected' : '' ?> value="<?= $escape($key) ?>"><?= $escape($key) ?></option><?php endforeach; ?>
        </select></label><button class="btn btn-primary">جست‌وجو</button>
    </form>
    <section class="ux-library" aria-label="نتایج جست‌وجو">
    <?php foreach ($rows as [$key, $value, $default]): ?>
        <article><code dir="ltr"><?= $escape($key) ?></code><p><?= $escape($value) ?></p>
        <?php if ($default !== null && $default !== $value): ?><details><summary>مشاهدهٔ متن پایه</summary><p><?= $escape($default) ?></p></details><?php endif; ?></article>
    <?php endforeach; ?>
    </section>
    <?= \Faoxima\Admin\Web\Support\Pagination::fx_pager_html($page, $pages, $total, count($rows), 'text.php', ['group' => $group, 'q' => $q], pageSize: 12) ?>
</div></main></div></body></html>
