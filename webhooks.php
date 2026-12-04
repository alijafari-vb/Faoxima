<?php

if (!defined('REFACTORED_LEGACY_ROOT')) {
    define('REFACTORED_LEGACY_ROOT', __DIR__);
}
@chdir(__DIR__);

require_once __DIR__ . '/src/bootstrap.php';


if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    return;
}

$encodedSecret = $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? '';
$decodedSecret = is_string($encodedSecret) && strlen($encodedSecret) <= 1024 ? base64_decode($encodedSecret, true) : false;
if (!\Faoxima\Admin\Security\OperationalSecret::matches('FAOXIMA_PANEL_WEBHOOK_SECRET', $decodedSecret)) {
    http_response_code(401);
    return;
}
require_once 'config.php';
require_once 'botapi.php';
require_once 'panels.php';
require_once 'function.php';
\Faoxima\Admin\Activity\ActivityActor::identify($pdo, 'provider', 'system', legacy: $connect);

$rawWebhookBody = file_get_contents("php://input");
$decodedBody = json_decode($rawWebhookBody, true);
if (!is_array($decodedBody) || !isset($decodedBody[0]) || !is_array($decodedBody[0])) {
    if (function_exists('rx_log_event')) {
        rx_log_event('WEBHOOK_BAD_BODY', 'Webhook body was not the expected [object] shape', [
            'remote_ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
        ]);
    }
    http_response_code(400);
    return;
}
$data = $decodedBody[0];
$action = $data['action'] ?? null;
$username = $data['username'] ?? null;
$panelCode = $_SERVER['HTTP_X_FAOXIMA_PANEL_CODE'] ?? null;
if (!is_string($action) || !is_string($username) || $username === '' || strlen($username) > 500 || !is_array($data['user'] ?? null)) {
    http_response_code(400);
    return;
}
if (!in_array($action, ['reached_usage_percent', 'reached_days_left', 'user_expired', 'user_limited'], true)) {
    return;
}
$invoice = \Faoxima\Services\Subscriptions\SubscriptionInvoice::forPanelEvent($pdo, $username, $panelCode);
if ($invoice === null || !\Faoxima\Services\Subscriptions\SubscriptionInvoice::canExtend($invoice)
    || $invoice['name_product'] === 'سرویس تست' || ($data['user']['username'] ?? $username) !== $username) {
    return;
}
$update = static function (string $column, mixed $value) use ($pdo, $invoice): void {
    $stmt = $pdo->prepare("UPDATE invoice SET `$column` = ? WHERE BINARY id_invoice = ? AND BINARY username = ?
        AND Service_location = ? AND id_user = ? AND Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold','limited','expired','on_hold')");
    $stmt->execute([$value, $invoice['id_invoice'], $invoice['username'], $invoice['Service_location'], $invoice['id_user']]);
    if ($stmt->rowCount() > 0) {
        \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $invoice['id_invoice']);
    }
};
$reportcron = \Faoxima\Core\Database\Db::select('topicid', 'idreport', 'report', 'reportcron', 'select')['idreport'] ?? null;
$textservice = \Faoxima\Core\Database\Db::select('textbot', 'text', 'id_text', 'text_Purchased_services', 'select')['text'] ?? '';
$setting = \Faoxima\Core\Database\Db::select('setting', '*');
$user = \Faoxima\Core\Database\Db::select('user', '*', 'id', $invoice['id_user'], 'select');
$line = htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$data = $data['user'];
$displayStatus = htmlspecialchars(is_string($data['status'] ?? null) ? $data['status'] : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
if ($action === 'reached_usage_percent') {
    if (!is_numeric($data['data_limit'] ?? null) || !is_numeric($data['used_traffic'] ?? null)) {
        http_response_code(400);
        return;
    }
    $output =  $data['data_limit'] - $data['used_traffic'];
    $RemainingVolume = \Faoxima\Core\Support\Formatting::formatBytes($output);
    $data_limit = \Faoxima\Core\Support\Formatting::formatBytes($data['data_limit']);
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => "💊 تمدید سرویس", 'callback_data' => 'extend_' . $invoice['id_invoice']],
            ],
        ]
    ]);
    $text = "با سلام خدمت شما کاربر گرامی 👋
🚨 از حجم سرویس $line تنها $RemainingVolume باقی مانده است. لطفاً در صورت تمایل برای تمدید سرویستون از طریق بخش «{$textservice}» اقدام بفرمایین";
if(intval(($user['status_cron'] ?? 0)) != 0){
    sendmessage($invoice['id_user'], $text, $Response, 'HTML');
}
    $text_report = "📌 اطلاعیه کرون حجم

<blockquote>نام کاربری سرویس :‌ <code>$line</code></blockquote>
<blockquote>آیدی عددی کاربر :‌ <code>{$invoice['id_user']}</code></blockquote>
<blockquote>وضعیت سرویس : $displayStatus</blockquote>
<blockquote>حجم باقی مانده : $RemainingVolume</blockquote>
<blockquote>حجم کل سرویس : $data_limit</blockquote>";
    if (strlen(($setting['Channel_Report'] ?? '')) > 0) {
            telegram('sendmessage',[
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $reportcron,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
    if($invoice['Status'] === "end_of_volume"){
        $update('Status', 'sendedwarn');
    }else{
        $update('Status', 'end_of_volume');
    }
}
elseif ($action === 'reached_days_left') {
    if (!is_numeric($data['expire'] ?? null)) {
        http_response_code(400);
        return;
    }
    $timeservice = $data['expire'] - time();
    $day = intval($timeservice / 86400);
    if($day <=0){
        $day = intval($timeservice / 3600) . "ساعت";
    }else{
        $day = $day. "روز";
    }
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => "💊 تمدید سرویس", 'callback_data' => 'extend_' . $invoice['id_invoice']],
            ],
        ]
    ]);
    $text = "با سلام خدمت شما کاربر گرامی 👋
📌 از مهلت زمانی استفاده از سرویس $line فقط $day باقی مانده است. لطفاً در صورت تمایل برای تمدید این سرویس، از طریق بخش «{$textservice}» اقدام بفرمایین. با تشکر از همراهی شما";
if(intval(($user['status_cron'] ?? 0)) != 0){
    sendmessage($invoice['id_user'], $text, $Response, 'HTML');
}
    $text_report = "📌 اطلاعیه کرون زمان

<blockquote>نام کاربری سرویس :‌ <code>$line</code></blockquote>
<blockquote>آیدی عددی کاربر :‌ <code>{$invoice['id_user']}</code></blockquote>
<blockquote>وضعیت سرویس : $displayStatus</blockquote>
<blockquote>تعداد روز باقی مانده ‌:‌$day</blockquote>";
        if (strlen(($setting['Channel_Report'] ?? '')) > 0) {
            telegram('sendmessage',[
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $reportcron,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
            }
        if($invoice['Status'] === "end_of_volume"){
                $update('Status', 'sendedwarn');
        }else{
            $update('Status', 'end_of_time');
                }
}
else {
        $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
        $actionName = $action;
        $update('Status', $actionName === 'user_expired' ? 'end_of_time' : 'end_of_volume');
        $snapshot = \Faoxima\Services\Subscriptions\ServiceSearch::preservePanelUserId($invoice, $data);
        $json = json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        if ($json !== false && strlen($json) <= 65535) {
            $update('user_info', $json);
        }
        if (($panel['inboundstatus'] ?? '') === 'oninbounddisable') {
        if (($data['data_limit_reset_strategy'] ?? '') === 'no_reset') {
        $inbound = explode("*", $panel['inbound_deactive']);
        $proxies = [];
        $proxies[$inbound[0]] = new stdClass();;
        $inbounds[$inbound[0]][] = $inbound[1];
        $configs  = array(
            "proxies" => $proxies,
            "inbounds" => $inbounds
            );
        $modifyResult = (new ManagePanel())->Modifyuser($username,$panel['name_panel'],$configs);
        if (!$modifyResult['status']) {
            if (function_exists('rx_log_event')) {
                rx_log_event('WEBHOOK_MODIFYUSER_FAIL', 'Modifyuser call failed, invoice uuid not updated', [
                    'username' => $line,
                    'name_panel' => $panel['name_panel'],
                    'msg' => $modifyResult['msg'] ?? '',
                ]);
            } else {
                error_log('[webhook] Modifyuser failed for ' . $line . ': ' . ($modifyResult['msg'] ?? ''));
            }
        } else {
            $update('uuid', json_encode($data['proxies'] ?? []));
        }
         }
    }

}


