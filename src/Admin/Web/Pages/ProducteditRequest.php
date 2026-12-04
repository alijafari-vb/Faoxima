<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Web\Support\Csrf;
use PDO;

/**
 * Handler stage. Inherited by value: $pdo.
 * Inherited or exported by reference: $id_product, $infomesssage, $listcategory, $listpanel, $panelTypeMap, $product, $query, $result, $statusmessage.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ProducteditRequest
{
    public static function handle(
        &$id_product,
        &$infomesssage,
        &$listcategory,
        &$listpanel,
        &$panelTypeMap,
        $pdo,
        &$product,
        &$query,
        &$result,
        &$statusmessage
    ) {
        $result = Csrf::fx_admin_require_access($pdo);
        $isSave = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_GET['action'] ?? '') === 'save';
        if ($isSave) {
            Csrf::fx_csrf_guard();
        }
        $statusmessage = false;
        $infomesssage  = "";
        $requestedId = $_GET['id'] ?? '';
        $id_product = is_string($requestedId) && ctype_digit($requestedId) ? $requestedId : '';
        $product = $id_product === '' ? null : \Faoxima\Core\Database\Db::select("product", "*", "id", $id_product, "select");

        $panelQuery = $pdo->prepare("SELECT name_panel, type FROM marzban_panel ORDER BY (position = 0) ASC, position ASC, id ASC");
        $panelQuery->execute();
        $listpanel = $panelQuery->fetchAll(PDO::FETCH_ASSOC);

        $panelTypeMap = [];
        foreach ($listpanel as $panelRow) {
            $panelTypeMap[$panelRow['name_panel']] = $panelRow['type'];
        }

        $catQuery = $pdo->prepare("SELECT remark FROM category ORDER BY (position = 0) ASC, position ASC, id ASC");
        $catQuery->execute();
        $listcategory = $catQuery->fetchAll(PDO::FETCH_COLUMN);







        if ($product == false) {
            $statusmessage = true;
            $infomesssage  = "محصول مورد نظر یافت نشد!";
        } else {
            if ($isSave) {
                [$statusmessage, $infomesssage] = \Faoxima\Admin\Web\Pages\ProducteditRequestHelpers::fx_product_edit_save($pdo, $product, $id_product, $_POST);

                if (!$statusmessage) {
                    header('Location: product.php');
                    exit;
                }
            }
        }

        return true;
    }
}
