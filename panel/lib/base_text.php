<?php

(static function (PDO $pdo): void {
$faoximaLiveText = \Faoxima\Admin\Web\Pages\TextRequestHelpers::liveOverlay($pdo, dirname(__DIR__, 2) . '/text.json');
$baseText = json_decode(file_get_contents(dirname(__DIR__, 2) . '/text.json'), true)['fa'] ?? [];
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
<section id="base-text" class="aw aw-card" aria-labelledby="base-text-title">
    <header class="aw-card__head"><div><h2 id="base-text-title">متن‌های پایه و فعلی</h2><p>کلیدهای متن و نسخهٔ فعلی هر پیام را ببینید.</p></div></header>
    <form class="ux-query" method="get" action="textbot.php#base-text" role="search">
        <input type="hidden" name="view" value="base">
        <label>کلید یا عبارت<input class="form-control" type="search" name="q" value="<?= $escape($q) ?>"></label>
        <label>گروه<select class="form-control" name="group"><option value="">همهٔ گروه‌ها</option>
            <?php foreach ($groups as $key): ?><option <?= $key === $group ? 'selected' : '' ?> value="<?= $escape($key) ?>"><?= $escape($key) ?></option><?php endforeach; ?>
        </select></label><button class="btn btn-primary">جست‌وجو</button>
    </form>
    <?php if (!$rows): ?><p role="status" class="aw-note">متنی با این فیلترها پیدا نشد.</p><?php endif; ?>
    <section class="ux-library" aria-label="نتایج جست‌وجو">
    <?php foreach ($rows as [$key, $value, $default]): ?>
        <article><code dir="ltr"><?= $escape($key) ?></code><p><?= $escape($value) ?></p>
        <?php if ($default !== null && $default !== $value): ?><details><summary>مشاهدهٔ متن پایه</summary><p><?= $escape($default) ?></p></details><?php endif; ?></article>
    <?php endforeach; ?>
    </section>
    <?= \Faoxima\Admin\Web\Support\Pagination::fx_pager_html($page, $pages, $total, count($rows), 'textbot.php', ['view' => 'base', 'group' => $group, 'q' => $q], pageSize: 12) ?>
</section>
<?php })($pdo); ?>
