<?php

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'users.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }

require_once __DIR__ . '/lib/search_filter.php';
require_once __DIR__ . '/lib/csrf.php';

if (\Faoxima\Admin\Web\Pages\UsersRequest::handle(
        listusers: $listusers,
        pdo: $pdo ?? null,
        pg: $pg,
        query: $query,
        result: $result,
        u_active: $u_active,
        u_balance: $u_balance,
        u_debt: $u_debt,
        u_block: $u_block,
        u_total: $u_total,
        userCardLink: $userCardLink,
        userFilter: $userFilter,
        role: $role,
        userQ: $userQ
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>مدیریت کاربران | ربات فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=userstable102">
<link rel="stylesheet" href="css/admin-workspace.css?v=3">
<script src="js/theme.js?v=appearance1" defer>

</script>
</head>
<body>

<section id="container">
    <?php include("header.php"); ?>

    <section id="main-content">
        <div class="wrapper fx-page-list fx-page-users">

            <div class="page-head">
                <div>
                    <div class="page-head__title">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('users', 'svg-icon svg-lg'); ?>
                        لیست کاربران
                    </div>
                    <div class="page-head__sub">مدیریت و مشاهده اطلاعات کاربران ربات</div>
                </div>
            </div>

            <div class="stats-grid users-totals">
                <a class="stat-card" <?php echo $userCardLink(''); ?>>
                    <div class="stat-card__top">
                        <div class="stat-card__info">
                            <span class="stat-card__label">کل کاربران</span>

                        </div>
                        <span class="stat-card__icon icon-blue"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('users', 'svg-icon'); ?></span>
                    </div>
                <div class="user-stat-metric"><span class="stat-card__value" data-count="<?php echo (int)$u_total; ?>"><?php echo number_format($u_total); ?></span></div>
                </a>
                <a class="stat-card" <?php echo $userCardLink('active'); ?>>
                    <div class="stat-card__top">
                        <div class="stat-card__info">
                            <span class="stat-card__label">فعال</span>

                        </div>
                        <span class="stat-card__icon icon-green"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('users', 'svg-icon'); ?></span>
                    </div>
                <div class="user-stat-metric"><span class="stat-card__value" data-count="<?php echo (int)$u_active; ?>"><?php echo number_format($u_active); ?></span></div>
                </a>
                <a class="stat-card" <?php echo $userCardLink('block'); ?>>
                    <div class="stat-card__top">
                        <div class="stat-card__info">
                            <span class="stat-card__label">مسدود</span>

                        </div>
                        <span class="stat-card__icon icon-rose"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('users', 'svg-icon'); ?></span>
                    </div>
                <div class="user-stat-metric"><span class="stat-card__value" data-count="<?php echo (int)$u_block; ?>"><?php echo number_format($u_block); ?></span></div>
                </a>
                <a class="stat-card" <?php echo $userCardLink('balance'); ?>>
                    <div class="stat-card__top">
                        <div class="stat-card__info">
                            <span class="stat-card__label">اعتبار مثبت کیف پول‌ها</span>

                        </div>
                        <span class="stat-card__icon icon-amber"><svg class="svg-icon" viewBox="-1.5 0 33 33" aria-hidden="true"><g transform="translate(-259,-776)" fill="currentColor"><path fill="currentColor" stroke="none" d="M283,799 L289,799 L289,797 L283,797 L283,799 Z M287,787 L259,787 L259,807 C259,808.104 259.896,809 261,809 L287,809 C288.104,809 289,808.104 289,807 L289,801 L282,801 C281.448,801 281,800.553 281,800 L281,796 C281,795.448 281.448,795 282,795 L289,795 L289,789 C289,787.896 288.104,787 287,787 L287,787 Z M287,778 C287,777.447 286.764,777.141 286.25,776.938 C285.854,776.781 285.469,776.875 285,777 L259,785 L287,785 L287,778 L287,778 Z"/></g></svg></span>
                    </div>
                <div class="user-stat-metric"><span class="stat-card__value"><span data-count="<?php echo (int)$u_balance; ?>"><?php echo number_format($u_balance); ?></span> <small class="currency-unit">تومان</small></span></div>
                </a>
                <a class="stat-card" <?= $userCardLink('agent_debt') ?>>
                    <div class="stat-card__top">
                        <span class="stat-card__label">بدهی نمایندگان</span>
                        <span class="stat-card__icon icon-amber"><?= \Faoxima\Admin\Web\Support\Icons::icon('wallet') ?></span>
                    </div>
                    <div class="user-stat-metric"><span class="stat-card__value"><bdi><?= \Faoxima\Admin\Web\Support\Pagination::fx_persian_num(number_format($u_debt)) ?></bdi> <small class="currency-unit">تومان</small></span></div>
                </a>
            </div>

            <?php echo \Faoxima\Admin\Web\Support\SearchFilter::fx_search_ui('users.php', $userQ, ['role' => $role, 'ufilter' => $userFilter !== '' ? $userFilter : null], 'جستجو در شناسه، نام کاربری، شماره تلفن یا نام سفارشی…'); ?>

            <nav class="aw-tabs" aria-label="سطح کاربری">
                <?php foreach (['' => 'همهٔ سطح‌ها'] + \Faoxima\Admin\Users\UserDirectory::ROLES as $key => $label):
                    $url = 'users.php?' . http_build_query(array_filter(['q' => $userQ, 'ufilter' => $userFilter, 'role' => $key], static fn ($v) => $v !== ''));
                ?>
                    <a href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>"<?= $key === $role ? ' aria-current="page"' : '' ?>><?= $label ?></a>
                <?php endforeach; ?>
            </nav>
            <div class="card users-results">
                <div class="users-results__head"><div><h2>فهرست کاربران</h2><p>اطلاعات حساب، موجودی و وضعیت دسترسی کاربران</p></div><span class="users-result-count"><?php echo strtr(number_format((int)$pg['total']), ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']); ?> کاربر در نتایج</span></div>
                <div class="table-wrap">
                    <table id="usersTable" class="display app-table app-table--summary" style="width:100%">
                        <thead>
                            <tr>
                                <th>شناسه (ID)</th>
                                <th>نام کاربری</th>
                                <th>شماره تلفن</th>
                                <th>موجودی</th>
                                <th>زیرمجموعه</th>
                                <th>وضعیت</th>
                                <th data-no-sort="1">عملیات</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php $u_i = 0; foreach ($listusers as $list):
                            $statusClass = 'badge-active';
                            $statusText  = 'فعال';
                            if (strtolower($list['User_Status']) == 'block') {
                                $statusClass = 'badge-block';
                                $statusText  = 'مسدود';
                            }
                            $number = ($list['number'] == "none") ? '<span class="text-muted">---</span>' : htmlspecialchars($list['number'], ENT_QUOTES, 'UTF-8');
                            $uname = htmlspecialchars($list['username'], ENT_QUOTES, 'UTF-8');
                            $uinit = mb_strtoupper(mb_substr(trim((string)$list['username']), 0, 1, 'UTF-8'), 'UTF-8');
                            if ($uinit === '') { $uinit = '#'; }
                            $av = $u_i % 4; $u_i++;
                        ?>
                            <tr data-detail-row data-detail-title="<?php echo $uname; ?>">
                                <td data-label="شناسه (ID)" data-summary="1"><bdi class="users-id"><?php echo htmlspecialchars((string)$list['id'], ENT_QUOTES, 'UTF-8'); ?></bdi></td>
                                <td data-label="نام کاربری" data-summary="1">
                                    <span class="cell-user">
                                        <span class="user-avatar av<?php echo $av; ?>"><?php echo htmlspecialchars($uinit, ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span class="cell-user__text">
                                            <span class="cell-user__name" style="direction:ltr;"><?php echo $uname; ?></span>
                                            <span class="cell-user__sub">شناسه: <?php echo $list['id']; ?></span>
                                        </span>
                                    </span>
                                </td>
                                <td data-label="شماره تلفن"><?php echo $number; ?></td>
                                <td data-label="موجودی"><span class="users-balance"><bdi><?php echo number_format($list['Balance']); ?></bdi><small class="currency-unit">تومان</small></span></td>
                                <td data-label="زیرمجموعه"><?php echo (int)$list['affiliatescount']; ?> <small class="text-muted">نفر</small></td>
                                <td data-label="وضعیت" data-summary="1" data-filter-value="<?php echo $statusText; ?>"><span class="badge <?php echo $statusClass; ?>"><?php echo $statusText; ?></span></td>
                                <td data-label="عملیات" class="cell-actions">
                                    <a href="user.php?<?= htmlspecialchars(http_build_query(array_filter(['id' => $list['id'], 'role' => $role, 'q' => $userQ, 'ufilter' => $userFilter, 'p' => $pg['page'] > 1 ? $pg['page'] : null], static fn ($value) => $value !== null && $value !== '')), ENT_QUOTES, 'UTF-8') ?>" class="btn-action" title="مدیریت" aria-label="مدیریت">
                                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('pen-to-square', 'svg-icon'); ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php echo \Faoxima\Admin\Web\Support\Pagination::fx_pager_html($pg['page'], $pg['pages'], $pg['total'], count($listusers), 'users.php', ['q' => $userQ !== '' ? $userQ : null, 'role' => $role, 'ufilter' => $userFilter !== '' ? $userFilter : null]); ?>
                </div>
            </div>

        </div>
    </section>
</section>
</body>
</html>


