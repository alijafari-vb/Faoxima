<?php

namespace Faoxima\Admin\Web\Pages;


/**
 * Handler stage. Inherited by value: $pdo.
 * Inherited or exported by reference: $ip_denied, $otherreport, $password, $result, $setting, $texterrr, $user_ip, $username.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class LoginRequest
{
    public static function handle(
        &$ip_denied,
        &$otherreport,
        &$password,
        $pdo,
        &$result,
        &$setting,
        &$texterrr,
        &$user_ip,
        &$username
    ) {
        $user_ip = $_SERVER['REMOTE_ADDR'] ?? '';
        \Faoxima\Admin\Web\Support\AdBoot::fx_ad_gate();
        if (empty($_SESSION['fx_ad_nonce'])) {
            $_SESSION['fx_ad_nonce'] = bin2hex(random_bytes(16));
        }

        $texterrr = "";
        $ip_denied = false;

        if (isset($_POST['login'])) {
            try {
                $now = time();
                if (!\Faoxima\Admin\Security\LoginAttempts::admit($pdo, $user_ip, $now)) {
                    http_response_code(429);
                    header('Retry-After: ' . (600 - $now % 600));
                    $texterrr = 'تعداد تلاش‌های ورود زیاد است. چند دقیقه دیگر دوباره تلاش کنید.';
                    return true;
                }
                if (random_int(1, 32) === 1) {
                    \Faoxima\Admin\Security\LoginAttempts::purge($pdo, $now);
                }
            } catch (\Throwable $error) {
                error_log('[admin login] attempt storage unavailable: ' . $error::class);
                http_response_code(503);
                $texterrr = 'ورود موقتاً در دسترس نیست. دوباره تلاش کنید.';
                return true;
            }
            $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

            if ($username !== '' && $password !== '' && strlen($username) <= 1000 && strlen($password) <= 1024) {
                $result = \Faoxima\Admin\Web\Support\Csrf::fx_admin_find_by_username($pdo, $username);

                $allowedRole = $result && \Faoxima\Admin\Security\WebAccess::allowsRole(
                    $result, ['administrator', 'support', 'seller'], $GLOBALS['adminnumber'] ?? null
                );
                $adminIpOk = $allowedRole && \Faoxima\Admin\Web\Support\Csrf::fx_admin_ip_allowed($result['iplogin'] ?? null);
                $passwordOk = \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_verify_password($pdo, $adminIpOk ? $result : false, $password);

                if (!$passwordOk || !$adminIpOk) {
                    $texterrr = 'نام کاربری یا رمز عبور درست نیست.';
                } else {


                    $current = \Faoxima\Admin\Security\WebAccess::findByUsername($pdo, (string) $result['username']);
                    if (!$current || (string) $current['id_admin'] !== (string) $result['id_admin']
                        || !\Faoxima\Admin\Security\WebAccess::allowsRole($current, ['administrator', 'support', 'seller'], $GLOBALS['adminnumber'] ?? null)
                        || !\Faoxima\Admin\Web\Support\Csrf::fx_admin_ip_allowed($current['iplogin'] ?? null)
                        || !is_string($current['password_hash'] ?? null)
                        || ($current['password_hash'] !== ($result['password_hash'] ?? null) && !password_verify($password, $current['password_hash']))) {
                        $texterrr = 'اطلاعات ورود تغییر کرده است. دوباره تلاش کنید.';
                        return true;
                    }
                    \Faoxima\Admin\Web\Support\PanelAccess::authenticate($current);

                    session_write_close();


                    header('Location: ' . \Faoxima\Admin\Web\Support\PanelAccess::afterLogin($_GET['next'] ?? null, $current, $GLOBALS['adminnumber'] ?? null), true, 303);


                    ignore_user_abort(true);
                    if (function_exists('fastcgi_finish_request')) {
                        @fastcgi_finish_request();
                    } else {
                        if (!headers_sent()) {
                            @header('Connection: close');
                            @header('Content-Length: 0');
                        }
                        while (ob_get_level() > 0) { @ob_end_flush(); }
                        @flush();
                    }


                    try {
                        $setting = \Faoxima\Core\Database\Db::select("setting", "*", null, null);
                        $otherreport = \Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "otherreport", "select")['idreport'] ?? null;
                        if (!empty($setting['Channel_Report']) && !empty($otherreport)) {
                            $loginText = "🔐 ورود موفق به پنل تحت وب\n\n"
                                . "👤 نام کاربری:\n" . htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n\n"
                                . "🪪 شناسه ادمین:\n" . $result['id_admin'] . "\n\n"
                                . "🌐 IP ورود:\n" . $user_ip . "\n\n"
                                . "🕐 زمان ورود:\n" . (function_exists('jdate') ? jdate('Y/m/d H:i:s', time(), '', 'Asia/Tehran', 'en') : date('Y/m/d H:i:s'));
                            telegram('sendmessage', [
                                'chat_id'           => $setting['Channel_Report'],
                                'message_thread_id' => $otherreport,
                                'text'              => $loginText,
                                'parse_mode'        => "HTML"
                            ]);
                        }
                    } catch (\Throwable $e) {
                        @error_log('Login notify failed: ' . $e->getMessage());
                    }
                    exit;
                }
            } else {
                $texterrr = 'نام کاربری یا رمز عبور خالی است.';
            }
        }

        return true;
    }
}
