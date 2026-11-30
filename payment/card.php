<?php
ini_set('error_log', 'error.log');
require_once __DIR__ . '/../src/bootstrap.php';

$provided = $_SERVER['HTTP_X_CARD_SMS_SECRET'] ?? null;
$name_bank = $_POST['bank'] ?? null;
$valuepost = $_POST['message'] ?? null;
if ($provided === null && count($_POST) === 1) {
    // Existing forwarders can keep their form-field convention using the dedicated secret.
    $key = array_key_first($_POST);
    if (is_string($key) && str_contains($key, '_')) {
        [$encoded, $name_bank] = explode('_', $key, 2);
        $provided = base64_decode($encoded, true);
        $valuepost = $_POST[$key];
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !\Faoxima\Admin\Security\OperationalSecret::matches('FAOXIMA_CARD_SMS_SECRET', $provided)) {
    http_response_code(401);
    return;
}
if (!is_string($name_bank) || !is_string($valuepost) || strlen($valuepost) > 8192) {
    http_response_code(400);
    return;
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
$ManagePanel = new ManagePanel();
\Faoxima\Admin\Activity\ActivityActor::identify($pdo, 'payment', 'system', legacy: $connect);

$PaySetting = mysqli_fetch_assoc(mysqli_query($connect, "SELECT (ValuePay) FROM PaySetting WHERE NamePay = 'statuscardautoconfirm'"))['ValuePay'];
$_cvSetting = mysqli_fetch_assoc(mysqli_query($connect, "SELECT card_verify_status FROM setting LIMIT 1"));
if (is_array($_cvSetting) && (($_cvSetting['card_verify_status'] ?? 'offcardverify') === 'oncardverify')) {
    return;
}
if($PaySetting == "onautoconfirm"){
$amountInteger = null;
$setting = mysqli_fetch_assoc(mysqli_query($connect, "SELECT * FROM setting"));
$admin_ids = array_column(mysqli_fetch_all(mysqli_query($connect, "SELECT (id_admin) FROM admin"), MYSQLI_ASSOC), 'id_admin');
 $datatextbotget = \Faoxima\Core\Database\Db::select("textbot", "*",null ,null ,"fetchAll");
    $datatxtbot = array();
foreach ($datatextbotget as $row) {
    $datatxtbot[] = array(
        'id_text' => $row['id_text'],
        'text' => $row['text']
    );
}
$datatextbot = array(
    'textafterpay' => '',
    'textaftertext' => '',
    'textmanual' => '',
    'textselectlocation' => '',
    'text_wgdashboard' => ''
);
foreach ($datatxtbot as $item) {
    if (array_key_exists($item['id_text'], $datatextbot) || (is_string($item['text']) && trim($item['text']) !== '')) {
        $datatextbot[$item['id_text']] = $item['text'];
    }
}
if($name_bank == 'blu'){
$pattern = "/(\d[\d,]+) ریال به حساب شما نشست\./u";
preg_match($pattern, $valuepost, $matches);
if (isset($matches[1])) {
    $amountString = str_replace(',', '', $matches[1]);
    $amount = intval($amountString);
    $amountInteger = intval($amount) * 0.1;
}}
elseif($name_bank == "meli"){
$pattern = '/انتقال:(.*?)[+\-]/u';
preg_match($pattern, $valuepost, $matches);
if (isset($matches[1])) {
    $amount = str_replace([',', '-'], '', $matches[1]);
    $amountInteger = intval($amount) * 0.1;
}}
elseif($name_bank == "grdsh"){
preg_match('/مبلغ: ([0-9,]+)/u',$valuepost, $matches);
if (isset($matches[1])) {
    $amountInteger = str_replace(',', '', $matches[1]) * 0.1;
}}
elseif($name_bank == "sadhrat"){
preg_match('/انتقال: ([\d,]+)/', $valuepost, $matches);
if (isset($matches[1])) {
    $amountInteger = str_replace(',', '', $matches[1]) * 0.1;
}}
elseif($name_bank == "melet"){
preg_match('/واریز(\d{1,3}(?:,\d{3})*)/u', $valuepost, $matches);
if (isset($matches[1])) {
    $amountInteger = str_replace(',', '', $matches[1])* 0.1;
}}
elseif($name_bank  == "terjart"){
if(preg_match('/واریز\s*:\s*([\d,]+)/u', $valuepost, $matches)) {
    $amountInteger = str_replace(',', '', $matches[1]) * 0.1;
}}
elseif($name_bank  == "keshavarsi"){
if(preg_match('/واريز(\d+(?:,\d+)*)/', $valuepost, $matches)) {
    $amountInteger = str_replace(',', '', $matches[1])*0.1;
}}
elseif($name_bank  == "resalet"){
if(preg_match('/\+([\d,]+)/', $valuepost, $matches)) {
    $amountInteger = str_replace(',', '', $matches[1])*0.1;
}}
elseif($name_bank  == "sheahr"){
if(preg_match('/مبلغ:(\d+(?:,\d+)*)ريال/u', $valuepost, $matches)) {
    $amountInteger = str_replace(',', '', $matches[1])*0.1;
}}
elseif($name_bank  == "maskan"){
if(preg_match('/انتقال اينترنت:\D*([\d,]+)/u', $valuepost, $matches)) {
    $amountInteger = str_replace(',', '', $matches[1])*0.1;
}}elseif($name_bank  == "parsian"){
if(preg_match('/مبلغ:(\d{1,3}(?:,\d{3})*)\+/', $valuepost, $matches)) {
    $amountInteger = str_replace(',', '', $matches[1])*0.1;
}}elseif($name_bank  == "sphe"){
if(preg_match('/مبلغ:\s*([\d,]+)\s*ريال/', $valuepost, $matches)) {
    $amountInteger = str_replace(',', '', $matches[1])*0.1;
}}elseif($name_bank  == "paselc"){
if(preg_match('/\+([0-9,]+)/', $valuepost, $matches)) {
    $amountInteger = str_replace(',', '', $matches[1])*0.1;
}}elseif($name_bank  == "gharz"){
if(preg_match('/(\d{1,3}(?:,\d{3})*\+)/', $valuepost, $matches)) {
    $amountInteger = str_replace(',', '', $matches[1])*0.1;
}}


if (is_numeric($amountInteger) && substr($amountInteger, -3) === '000')return;
if(isset($amountInteger) && $amountInteger !== NULL){
    $_amtFloat = (float) $amountInteger;
    try {
        $claimed = \Faoxima\Payments\Settlement\CallbackClaims::claimCard(
            $pdo, $_amtFloat, hash('sha256', $name_bank . "\n" . trim($valuepost))
        );
    } catch (Throwable $error) {
        error_log('[card] verified SMS claim failed: ' . $error::class);
        http_response_code(503);
        return;
    }
    if ($claimed === null) return;
    $Payment_report = $claimed['payment'];
    $token = $claimed['token'];
    $order_id = $Payment_report['id_order'];
    $Balance_id = \Faoxima\Core\Database\Db::select('user', '*', 'id', $Payment_report['id_user'], 'select');
    $textbotlang = \Faoxima\Telegram\Conversation\ConversationData::languagechange(__DIR__ . '/../text.json');

        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) \Faoxima\Core\Database\SelectCache::clearSelectCache('Payment_report');
        $settled = \Faoxima\Payments\Settlement\CallbackClaims::settleDelivery(
            $pdo, (string) $order_id, $Payment_report,
            static fn ($order, $image) => \Faoxima\Services\Fulfillment\Delivery::runClaimed($pdo, $order, $token, $image, 'manual_review')['result'],
            '../images.jpg'
        );
    $balanceformatsell = number_format($settled['customer']['Balance'] ?? 0, 0);
    $paymentreports = \Faoxima\Core\Database\Db::select("topicid","idreport","report","paymentreport","select")['idreport'];
    $text_report = "یک رسید توسط ربات  تایید شد

اطلاعات :
<blockquote>💰 مبلغ پرداخت : " . \Faoxima\Core\Support\Formatting::rxFormatToman($Payment_report['price']) . "</blockquote>
<blockquote>👤  آیدی عددی کاربر : {$Balance_id['id']}</blockquote>
<blockquote>👤 نام کاربری کاربر : @{$Balance_id['username']}</blockquote>
<blockquote>موجودی کاربر : $balanceformatsell تومان</blockquote>
<blockquote>کد پیگیری پرداخت : $order_id</blockquote>";
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage',[
        'chat_id' => $setting['Channel_Report'],
        'message_thread_id' => $paymentreports,
        'text' => $text_report,
        'parse_mode' => "HTML"
        ]);
    }
}
}
