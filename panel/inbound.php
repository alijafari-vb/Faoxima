<?php

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'inbound.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/../jdf.php';

if (\Faoxima\Admin\Web\Pages\InboundRequest::handle(
        listinvoice: $listinvoice,
        pdo: $pdo ?? null,
        query: $query,
        result: $result
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark" data-color="blue">
  <head>
    <script>
    (function(){try{document.documentElement.setAttribute('data-theme',localStorage.getItem('faoxima_theme')==='light'?'light':'dark');
    var c=localStorage.getItem('faoxima_color');
    if(c)document.documentElement.setAttribute('data-color',c);}catch(e){}})();
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>اینباندها — پنل فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer>

</script>
  </head>
  <body>

  <section id="container">
    <?php include("header.php"); ?>
    <section id="main-content">
      <section class="wrapper">
        <div class="page-head">
          <div>
            <div class="page-head__title">
              لیست اینباند‌های مرزبان
            </div>
            <div class="page-head__sub">اینباند‌های ثبت‌شده در پنل‌های مرزبان</div>
          </div>
        </div>

        <div class="card">
          <div class="card__head">
            <div class="card__title"><span class="symbol">/</span> اینباند‌ها</div>

          </div>
          <div class="table-wrap">
            <?php if (!$listinvoice): ?><p>هیچ اینباندی ثبت نشده است.</p><?php endif; ?>
            <table class="app-table" id="inboundTable" style="width:100%">
              <thead>
                <tr>
                  <th scope="col">ردیف</th>
                  <th>نام پنل</th>
                  <th>پروتکل</th>
                  <th>نام اینباند</th>
                </tr>
              </thead>
              <tbody>
                <?php
                $i = 1;
                foreach($listinvoice as $list){
                    $location = htmlspecialchars($list['location'] ?? '', ENT_QUOTES, 'UTF-8');
                    $protocol = htmlspecialchars($list['protocol'] ?? '', ENT_QUOTES, 'UTF-8');
                    $nameInbound = htmlspecialchars($list['NameInbound'] ?? '', ENT_QUOTES, 'UTF-8');
                    echo "<tr>
                        <td>{$i}</td>
                        <td>{$location}</td>
                        <td><span class='badge badge-info'>{$protocol}</span></td>
                        <td>{$nameInbound}</td>
                    </tr>";
                    $i++;
                }
                ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>
    </section>
  </section>

  <script src="js/datatable.js"></script>
  <script>FaoximaDT.init('#inboundTable', { pageSize: 25 });</script>
</body>
</html>
