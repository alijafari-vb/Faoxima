<?php

namespace Faoxima\Admin\Telegram\Handlers;

use Faoxima\Admin\Keyboard\AdminBackButton;
use Faoxima\Core\Support\Formatting;
use Faoxima\Services\Delivery\ServiceDelivery;
use Faoxima\Services\Renewal\AdminRenewalFlow;
use Faoxima\Services\Subscriptions\AdminSubscriptions;
use Faoxima\Services\Subscriptions\PlanLabel;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionTable;
use Faoxima\Telegram\Support\Replies;
use Faoxima\Telegram\Support\SubscriptionText;
use PDO;

/**
 * Handler stage. Inherited by value: $ManagePanel, $adminAction, $adminExecution, $backadmin, $dataget, $datagetr, $from_id, $keyboardadmin, $message_id, $pdo, $textbotlang, $update, $user.
 * Inherited or exported by reference: $Percent, $codeproduct, $datatime, $day, $extend, $grp, $id_user, $lastupdate, $namestatus, $output, $row, $status, $stmt, $text, $usernameconfig.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class WalletAndFinanceSettings
{
    public static function handle(
        $ManagePanel,
        &$Percent,
        $adminAction,
        $adminExecution,
        $adminrulecheck,
        $backadmin,
        &$codeproduct,
        $dataget,
        $datagetr,
        $datain,
        &$datatime,
        &$day,
        &$extend,
        $from_id,
        &$grp,
        &$id_user,
        $keyboardadmin,
        &$lastupdate,
        $message_id,
        &$namestatus,
        &$output,
        $pdo,
        &$row,
        &$status,
        &$stmt,
        &$text,
        $textbotlang,
        $update,
        $user,
        &$usernameconfig
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 1:
            $_minRaw = json_decode(\Faoxima\Core\Database\Db::select("PaySetting", "ValuePay", "NamePay", "minbalance", "select")['ValuePay'] ?? '{}', true);
            $_minRaw = is_array($_minRaw) ? $_minRaw : [];
            $_minLines = implode("\n", array_map(fn($k, $v) => "• <b>$k</b>: " . number_format((int)$v) . " تومان", array_keys($_minRaw), $_minRaw));
            $textmin = "📌 <b>کف شارژ کیف‌پول</b>\n\nمقادیر فعلی:\n" . ($_minLines ?: '—') . "\n\nمبلغ جدید را به تومان وارد کنید:";
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textmin, $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('minbalance', $from_id);
            break;
        case 2:
            if (!isset($update['message']) && empty($text)) { return; }
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $backadmin, 'HTML');
                return;
            }
            \Faoxima\Core\Database\Db::update("user", "Processing_value", $text, "id", $from_id);
            \Faoxima\Telegram\Navigation\Steps::step('getagentbalancemin', $from_id);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌 برای کدام گروه کاربری اعمال شود?\n\n• <b>n</b> — کاربر عادی\n• <b>n2</b> — کاربر ویژه\n• <b>f</b> — فروشنده\n• <b>allusers</b> — همه گروه‌ها", $backadmin, 'HTML');
            break;
        case 3:
            if (!isset($update['message']) && empty($text)) { return; }
            $agentst = ["n", "n2", "f", "allusers"];
            $grp = method_exists(\Faoxima\Admin\Telegram\AgentCashbackKeyboards::class, 'rx_resolveAgentGroupFromReplyButton') ? \Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_resolveAgentGroupFromReplyButton($text, $agentst) : (in_array($text, $agentst, true) ? $text : null);
            if ($grp === null) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['Discount']['invalidagentcode'], $backadmin, 'HTML');
                return;
            }
            $text = $grp;
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            $balancemaax = \Faoxima\Admin\Telegram\Support\FinanceFunctionsHelpers::rxAdminWalletLimitValue(
                \Faoxima\Core\Database\Db::select("PaySetting", "ValuePay", "NamePay", "minbalance", "select")['ValuePay'] ?? '{}',
                "20000", $text, $user['Processing_value']
            );
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['SettingnowPayment']['Savaapi'], $keyboardadmin, 'HTML');
            \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $balancemaax, "NamePay", "minbalance");
            break;
        case 4:
            $_maxRaw = json_decode(\Faoxima\Core\Database\Db::select("PaySetting", "ValuePay", "NamePay", "maxbalance", "select")['ValuePay'] ?? '{}', true);
            $_maxRaw = is_array($_maxRaw) ? $_maxRaw : [];
            $_maxLines = implode("\n", array_map(fn($k, $v) => "• <b>$k</b>: " . number_format((int)$v) . " تومان", array_keys($_maxRaw), $_maxRaw));
            $textmax = "📌 <b>سقف شارژ کیف‌پول</b>\n\nمقادیر فعلی:\n" . ($_maxLines ?: '—') . "\n\nمبلغ جدید را به تومان وارد کنید:";
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textmax, $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('maxbalance', $from_id);
            break;
        case 5:
            if (!isset($update['message']) && empty($text)) { return; }
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $backadmin, 'HTML');
                return;
            }
            \Faoxima\Core\Database\Db::update("user", "Processing_value", $text, "id", $from_id);
            \Faoxima\Telegram\Navigation\Steps::step('getagentbalancemax', $from_id);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌 برای کدام گروه کاربری اعمال شود?\n\n• <b>n</b> — کاربر عادی\n• <b>n2</b> — کاربر ویژه\n• <b>f</b> — فروشنده\n• <b>allusers</b> — همه گروه‌ها", $backadmin, 'HTML');
            break;
        case 6:
            if (!isset($update['message']) && empty($text)) { return; }
            $agentst = ["n", "n2", "f", "allusers"];
            $grp = method_exists(\Faoxima\Admin\Telegram\AgentCashbackKeyboards::class, 'rx_resolveAgentGroupFromReplyButton') ? \Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_resolveAgentGroupFromReplyButton($text, $agentst) : (in_array($text, $agentst, true) ? $text : null);
            if ($grp === null) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['Discount']['invalidagentcode'], $backadmin, 'HTML');
                return;
            }
            $text = $grp;
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            $balancemaax = \Faoxima\Admin\Telegram\Support\FinanceFunctionsHelpers::rxAdminWalletLimitValue(
                \Faoxima\Core\Database\Db::select("PaySetting", "ValuePay", "NamePay", "maxbalance", "select")['ValuePay'] ?? '{}',
                "1000000", $text, $user['Processing_value']
            );
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['SettingnowPayment']['Savaapi'], $keyboardadmin, 'HTML');
            \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $balancemaax, "NamePay", "maxbalance");
            break;
        case 7:
            $id_user = $dataget[1];
            telegram('sendmessage', [
                'chat_id' => $from_id,
                'text' => $textbotlang['Admin']['agent']['useragentremoved'],
                'parse_mode' => "HTML",
                'reply_to_message_id' => $message_id,
            ]);
            \Faoxima\Core\Database\Db::update("user", "agent", "f", "id", $id_user);
            \Faoxima\Core\Database\Db::update("user", "pricediscount", "0", "id", $id_user);
            \Faoxima\Core\Database\Db::update("user", "expire", null, "id", $id_user);
            $stmt = $pdo->prepare("DELETE FROM Requestagent WHERE id = '$id_user'");
            $stmt->execute();
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 8:
            $id_user = $dataget[1];
            \Faoxima\Core\Database\Db::update("user", "Processing_value", $id_user, "id", $from_id);
            telegram('sendmessage', [
                'chat_id' => $from_id,
                'text' => $textbotlang['Admin']['agent']['gettypeagent'],
                'parse_mode' => "HTML",
                'reply_markup' => $backadmin,
                'reply_to_message_id' => $message_id,
            ]);
            \Faoxima\Telegram\Navigation\Steps::step('gettypeagentoflist', $from_id);
            break;
        case 9:
            $agentst = ["n", "n2"];
            $grp = method_exists(\Faoxima\Admin\Telegram\AgentCashbackKeyboards::class, 'rx_resolveAgentGroupFromReplyButton') ? \Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_resolveAgentGroupFromReplyButton($text, $agentst) : (in_array($text, $agentst, true) ? $text : null);
            if ($grp === null) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidtypeagent'], $backadmin, 'HTML');
                return;
            }
            $text = $grp;
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['useragented'], $keyboardadmin, 'HTML');
            \Faoxima\Core\Database\Db::update("user", "expire", null, "id", $user['Processing_value']);
            \Faoxima\Core\Database\Db::update("user", "agent", $text, "id", $user['Processing_value']);
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 10:
            $id_user = $dataget[1];
            \Faoxima\Core\Database\Db::update("user", "Processing_value", $id_user, "id", $from_id);
            telegram('sendmessage', [
                'chat_id' => $from_id,
                'text' => "📌 تعداد درصدی که میخواهید در صورتی که کاربر هرگونه خریدی انجام داده است تخفیفی دریافت کند را ارسال نمایید.",
                'reply_markup' => $backadmin,
                'parse_mode' => "HTML",
                'reply_to_message_id' => $message_id,
            ]);
            \Faoxima\Telegram\Navigation\Steps::step('getpercentuser', $from_id);
            break;
        case 11:
            if (intval($text) > 100 || intval($text) < 0 || !ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $keyboardadmin, 'HTML');
                return;
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "تغییرات با موفقیت اعمال شد", $keyboardadmin, 'HTML');
            \Faoxima\Core\Database\Db::update("user", "pricediscount", $text, "id", $user['Processing_value']);
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 12:
            $id_user = $dataget[1];
            \Faoxima\Core\Database\Db::update("user", "Processing_value", $id_user, "id", $from_id);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id,
                'سقف بدهی این نماینده را به تومان بفرستید. «سطح» برای سقف سطح نمایندگی، «نامحدود» برای اعتبار نامحدود و صفر برای بستن خرید با بدهی.', $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('getmaxbuyagent', $from_id);
            break;
        case 13:
            $limit = trim((string) $text);
            $creditMode = match ($limit) {
                'سطح' => 'inherit',
                'نامحدود' => 'unlimited',
                default => 'fixed',
            };
            try {
                \Faoxima\Wallet\Balance\ResellerCredit::updateUser($pdo, (string) $user['Processing_value'], $creditMode, $limit);
            } catch (\InvalidArgumentException $exception) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $exception->getMessage(), $backadmin, 'HTML');
                return;
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, 'سقف بدهی نماینده ذخیره شد.', $keyboardadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 14:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, 'نام اشتراک، شناسهٔ اشتراک یا لینک اشتراک را بفرستید. برای شماره سفارش از <code>order:123</code> استفاده کنید.', $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('GetusernameconfigAndOrdedrs', $from_id);
            break;
        case 15:
            \Faoxima\Services\Renewal\AdminRenewalFlow::rxArDraftResetIfAny($from_id, $user);
            $returnTo = 'subadmin';
            $fromSubscriptionSearch = ($user['step'] ?? '') === 'subscription_search';
            if ($fromSubscriptionSearch) { $returnTo = 'subadmin_search'; }
            if (preg_match('/:(subadmin_search|sadm:(?:all|online|ending|expired):(?:recent|username|remaining_bytes|days_remaining):[ad]:[1-9][0-9]{0,6})$/D', (string) $datain, $returnMatch)) {
                $returnTo = $returnMatch[1];
            }
            $returnTo = AdminOrderDirectory::returnCallback((string) $datain) ?? $returnTo;
            $isMainAdmin = ($adminrulecheck['rule'] ?? '') === 'administrator';
            if (preg_match('/^manageinvoice_([A-Za-z0-9_-]+)(?::[A-Za-z0-9_:\-~]+)?$/D', (string) $datain, $selected)) {
                $stmt = $pdo->prepare('SELECT * FROM invoice WHERE BINARY id_invoice = :selected LIMIT 1');
                $stmt->execute([':selected' => $selected[1]]);
            } else {
                if (!$isMainAdmin || trim((string) $text) === '') { return; }
                $search = preg_replace('/^\/config(?:@\w+)?\s+/i', '', trim($text));
                $scope = $fromSubscriptionSearch ? ServiceSearch::ADMIN_STATUS : '1=1';
                [$condition, $params] = \Faoxima\Services\Subscriptions\ServiceSearch::condition($pdo, $search, $scope, [], $fromSubscriptionSearch ? ['username'] : ['username', 'note', 'id_invoice']);
                $stmt = $pdo->prepare("SELECT * FROM invoice WHERE ($scope) AND $condition ORDER BY time_sell DESC, id_invoice DESC LIMIT 50");
                $stmt->execute($params);
            }
            \Faoxima\Telegram\Navigation\Steps::step("home", $from_id);
            if ($stmt->rowCount() > 1) {
                $keyboardlists = [
                    'inline_keyboard' => [],
                ];
                $keyboardlists['inline_keyboard'][] = [
                    ['text' => "عملیات", 'callback_data' => "action"],
                    ['text' => "وضعیت اشتراک", 'callback_data' => "Status"],
                    ['text' => "نام اشتراک", 'callback_data' => "username"],
                ];
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $keyboardlists['inline_keyboard'][] = [
                        [
                            'text' => "مشاهده‌اطلاعات",
                            'callback_data' => $fromSubscriptionSearch ? \Faoxima\Services\Subscriptions\SubscriptionTable::adminDetails($row['id_invoice'], $returnTo) : 'manageinvoice_' . $row['id_invoice']
                        ],
                        [
                            'text' => $row['Status'],
                            'callback_data' => "username"
                        ],
                        [
                            'text' => $row['username'],
                            'callback_data' => $row['username']
                        ],
                    ];
                }
                if ($isMainAdmin) { $keyboardlists['inline_keyboard'][] = [\Faoxima\Services\Subscriptions\SubscriptionTable::button('بازگشت', $returnTo, 'danger')]; }
                $keyboardlists = json_encode($keyboardlists);
                Replies::nm_adminInstantReply($from_id, 'چند نتیجه پیدا شد. اشتراک موردنظر را انتخاب کنید.', $keyboardlists, 'HTML');
                return;
            }
            $OrderUser = $stmt->fetch(PDO::FETCH_ASSOC);
            $backRow = $isMainAdmin ? [SubscriptionTable::button('بازگشت', $returnTo, 'danger')] : [];
            if (!$OrderUser) {
                if ($fromSubscriptionSearch && $isMainAdmin && isset($search)) {
                    $matches = ServiceSearch::adminRebeccaMatches($pdo, $search);
                    if ($matches !== []) {
                        foreach ($matches as $match) {
                            $account = $match['account'];
                            $details = '👤 نام اشتراک: <code>' . self::escape($account['username']) . "</code>\n"
                                . '📍 پنل: ' . self::escape($match['panel'])
                                . SubscriptionText::idLine(ServiceSearch::numericId($account['id'] ?? null))
                                . self::liveDetails($account, $textbotlang['users']['stateus']);
                            Replies::nm_adminInstantReply($from_id, $details . "\n\nاشتراک در ربکا پیدا شد. برای مدیریت از فاکسیما، سفارش مرتبط در فهرست اشتراک‌ها لازم است.", json_encode(['inline_keyboard' => [$backRow]]), 'HTML');
                        }
                        return;
                    }
                }
                $keyboard = $backRow === [] ? null : json_encode(['inline_keyboard' => [$backRow]]);
                $message = $fromSubscriptionSearch ? 'اشتراکی با این مشخصات پیدا نشد.' : $textbotlang['Admin']['order']['notfound'];
                Replies::nm_adminInstantReply($from_id, $message, $keyboard, 'HTML');
                return;
            }
            $id = $OrderUser['id_invoice'];
            $owner = $OrderUser['id_user'];
            $panel = $OrderUser['Service_location'];
            $username = $OrderUser['username'];
            $live = $ManagePanel->DataUser($panel, $username, 'links', (string) $id);
            $available = !empty($live['status']) && $live['status'] !== 'Unsuccessful';
            $panelUserId = $available
                ? ServiceSearch::detailPanelUserId($pdo, $OrderUser, $live['panel_user_id'] ?? null)
                : ServiceSearch::cachedPanelUserId($OrderUser);
            $text_order = '👤 <b>نام اشتراک:</b> <code>' . self::escape($username) . '</code>'
                . SubscriptionText::idLine($panelUserId)
                . "\n📍 پنل: " . self::escape($panel)
                . "\n🙍 شناسهٔ تلگرام کاربر: <code>" . self::escape($owner) . '</code>';

            $rows = [];
            if ($available) {
                $text_order .= self::liveDetails($live, $textbotlang['users']['stateus']);
                $status = $live['status'];
                if (AdminRenewalFlow::rxArCanRenew($OrderUser['Status'])) {
                    $rows[] = [
                        SubscriptionTable::button('➕ افزایش حجم', 'extendadmin_' . $id . ':vol', 'primary'),
                        SubscriptionTable::button('➕ افزایش روز', 'extendadmin_' . $id . ':days', 'primary'),
                    ];
                    $rows[] = [['text' => $textbotlang['users']['extend']['title'], 'callback_data' => 'extendadmin_' . $id]];
                }
                $actions = [['text' => $textbotlang['users']['stateus']['config'], 'callback_data' => 'config_' . $id]];
                if (in_array($status, ['active', 'disabled', 'deactivev'], true)) {
                    $actions[] = ['text' => $status === 'active' ? '⏸ غیرفعال کردن اشتراک' : '💡 فعال کردن اشتراک', 'callback_data' => 'changestatusadmin_' . $id];
                }
                $rows[] = $actions;
            } else {
                $text_order .= "\n\n⚠️ وضعیت فعلی اشتراک از پنل دریافت نشد.";
            }

            $purchaseTime = is_numeric($OrderUser['time_sell'] ?? null) && $OrderUser['time_sell'] > 0
                ? jdate('Y/m/d H:i:s', (int) $OrderUser['time_sell']) : '—';
            $text_order .= "\n\n<b>اطلاعات سفارش</b>"
                . "\n🛒 شماره سفارش: <code>" . self::escape($id) . '</code>'
                . "\nوضعیت در فاکسیما: <code>" . self::escape($OrderUser['Status']) . '</code>'
                . "\n🌿 نام پلن: " . PlanLabel::escapedDisplay($OrderUser)
                . "\n💰 مبلغ ثبت‌شدهٔ سفارش: " . Formatting::rxFormatToman($OrderUser['price_product']) . ' تومان'
                . "\n📆 تاریخ ثبت سفارش: " . $purchaseTime;
            $text_order .= self::recentOperations($pdo, $OrderUser);

            $link = ServiceDelivery::rxNormalizeSubscriptionUrl((string) ($live['subscription_url'] ?? ''));
            if (ServiceDelivery::rxValidSubscriptionUrl($link)) {
                $text_order .= "\n\n🔗 لینک اشتراک\n<code>" . self::escape($link) . '</code>';
                if ($isMainAdmin && AdminBackButton::inScope($from_id)) {
                    $rows[] = [SubscriptionTable::button('🔗 دریافت لینک اشتراک', AdminSubscriptions::linkCallback($id))];
                } elseif (Formatting::rx_copy_text_fits($link)) {
                    $rows[] = [['text' => '📋 کپی لینک اشتراک', 'copy_text' => ['text' => $link]]];
                }
            }
            $management = [['text' => '♻️ به‌روزرسانی', 'callback_data' => $isMainAdmin ? SubscriptionTable::adminDetails($id, $returnTo) : 'manageinvoice_' . $id]];
            if ($isMainAdmin && ServiceSearch::numericId($owner) !== null) {
                $management[] = ['text' => '👤 مدیریت کاربر', 'callback_data' => 'manageuser_' . $owner];
            }
            $rows[] = $management;
            $rows[] = [
                ['text' => $textbotlang['Admin']['ManageUser']['removeservice'], 'callback_data' => 'removeservice-' . $id],
                ['text' => $textbotlang['Admin']['ManageUser']['removeserviceandback'], 'callback_data' => 'removeserviceandback-' . $id],
            ];
            $rows[] = [['text' => '🗑 حذف کامل اشتراک', 'callback_data' => 'removefull-' . $id]];
            if ($backRow !== []) {
                $rows[] = $backRow;
            }
            Replies::nm_adminInstantReply($from_id, $text_order, json_encode(['inline_keyboard' => $rows]), 'HTML');
            break;
        }

        return true;
    }
    private static function escape($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function liveDetails(array $live, array $labels): string
    {
        $status = $live['status'] ?? 'Unknown';
        $usage = ServiceSearch::usage(['panel_usage' => $live, 'Status' => $status], time());
        $quota = is_numeric($live['data_limit'] ?? null)
            ? ($live['data_limit'] > 0 ? Formatting::formatBytes($live['data_limit']) : 'نامحدود') : '—';
        $consumed = is_numeric($live['used_traffic'] ?? null) ? Formatting::formatBytes(max(0, $live['used_traffic'])) : '—';
        $remaining = match ($usage['remaining_bytes']) {
            null => '—',
            -1 => 'نامحدود',
            default => Formatting::formatBytes($usage['remaining_bytes']),
        };
        $days = match ($usage['days_remaining']) {
            null => $status === 'on_hold' ? 'هنوز شروع نشده' : '—',
            -1 => 'نامحدود',
            default => $usage['days_remaining'] . ' روز',
        };
        $expires = $usage['expires_at'] > 0 ? ' (' . jdate('Y/m/d H:i', $usage['expires_at']) . ')' : '';
        $online = ServiceDelivery::formatOnlineAtLabel($live['online_at'] ?? null, $live['is_online'] ?? null);
        $result = "\n\n<b>وضعیت فعلی پنل</b>"
            . "\n📊 وضعیت اشتراک: " . self::escape($labels[$status] ?? $labels[$status === 'deactivev' ? 'disabled' : 'Unknown'] ?? $status)
            . "\n🔋 حجم کل: " . $quota . ' | مصرف‌شده: ' . $consumed
            . "\n📦 حجم مانده: " . $remaining
            . "\n⏳ زمان مانده: " . $days . $expires
            . "\n📶 آخرین اتصال: " . self::escape($online);
        if (!empty($live['sub_last_user_agent'])) {
            $result .= "\n📱 کلاینت آخر: <code>" . self::escape(mb_substr($live['sub_last_user_agent'], 0, 150)) . '</code>';
        }
        return $result;
    }

    private static function recentOperations(PDO $pdo, array $invoice): string
    {
        $stmt = $pdo->prepare("SELECT type, time, output FROM service_other
            WHERE BINARY username = ? AND status IN ('paid', 'done') AND (
                (id_user = ? AND type IN ('extend_user', 'extra_user', 'extra_time_user')
                    AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value), value, NULL), '$.invoice_id')) = ?)
                OR (type = 'extend_user_by_admin'
                    AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(output), output, NULL), '$.invoice_id')) = ?)
            ) ORDER BY id DESC LIMIT 3");
        $stmt->execute([$invoice['username'], $invoice['id_user'], $invoice['id_invoice'], $invoice['id_invoice']]);
        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $operation) {
            $label = match ($operation['type']) {
                'extend_user' => 'تمدید',
                'extra_user' => 'خرید حجم',
                'extra_time_user' => 'خرید زمان',
                default => match (json_decode((string) $operation['output'], true)['extension'] ?? null) {
                    'vol' => 'افزایش حجم توسط مدیر',
                    'days' => 'افزایش روز توسط مدیر',
                    default => 'تمدید توسط مدیر',
                },
            };
            $timestamp = strtotime((string) $operation['time']);
            $lines[] = '• ' . $label . ($timestamp === false ? '' : ' · ' . jdate('Y/m/d H:i', $timestamp));
        }
        return $lines === [] ? '' : "\n\n<b>آخرین عملیات ثبت‌شده</b>\n" . implode("\n", $lines);
    }
}
