<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\PanelConfirmation;
use Faoxima\Core\Cron\Crontab;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Crypto\Bep20;
use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Payments\Gateways\Credentials;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class PanelSettings
{
    private const TABLES = [
        'payment' => ['PaySetting', 'NamePay', 'ValuePay'],
        'topic' => ['topicid', 'report', 'idreport'],
    ];
    public const ROLES = ['f' => 'مشتری', 'n' => 'نماینده', 'n2' => 'نمایندهٔ پیشرفته'];

    public static function sections(): array
    {
        $switch = static fn (string $title, string $on = '1', string $off = '0'): array =>
            ['select', $title, [$on => 'فعال', $off => 'غیرفعال']];
        $limit = static fn (string $title, int $min, int $max): array => ['number', $title, [$min, $max]];
        $secret = static fn (string $title): array => ['secret', $title, 600];
        $bot = [
            'Bot_Status' => $switch('سرویس‌دهی ربات', 'botstatuson', 'botstatusoff'),
            'roll_Status' => $switch('نمایش و تأیید قوانین', 'rolleon', 'rolleoff'),
            'get_number' => $switch('درخواست شمارهٔ تلفن', 'onAuthenticationphone', 'offAuthenticationphone'),
            'iran_number' => $switch('محدودیت شماره به ایران', 'onAuthenticationiran', 'offAuthenticationiran'),
            'auth_scope' => ['select', 'محدودهٔ احراز هویت', ['newonly' => 'کاربران جدید', 'all' => 'همهٔ کاربران']],
            'verifystart' => $switch('بررسی هنگام شروع', 'onverify', 'offverify'),
            'verifybucodeuser' => $switch('تأیید کاربر هنگام خرید', 'onverify', 'offverify'),
            'statusnewuser' => $switch('اعلان ثبت‌نام جدید', 'onnewuser', 'offnewuser'),
            'limit_usertest_all' => $limit('سقف عمومی سرویس تست', 0, 100000),
            'statusagentrequest' => $switch('درخواست نمایندگی', 'onrequestagent', 'offrequestagent'),
            'agentreqprice' => $limit('هزینهٔ درخواست نمایندگی (تومان)', 0, 1000000000),
            'affiliatesstatus' => $switch('زیرمجموعه‌گیری', 'onaffiliates', 'offaffiliates'),
            'affiliatespercentage' => $limit('درصد عمومی پورسانت', 0, 100),
            'statussupportpv' => $switch('ارتباط مستقیم با پشتیبانی', 'onpvsupport', 'offpvsupport'),
            'id_support' => ['support', 'نام کاربری یا شناسهٔ پشتیبانی', 33],
            'antispam_status' => $switch('ضد هرزنامه'),
            'antispam_msg_count' => $limit('سقف پیام ضد هرزنامه', 1, 200),
            'antispam_seconds' => $limit('بازهٔ شمارش پیام (ثانیه)', 1, 3600),
            'antispam_mute_seconds' => $limit('مدت محدودیت (ثانیه)', 1, 86400),
        ];
        $miniapp = [
            'forced_miniapp_mode' => $switch('هدایت کاربر به مینی‌اپ'),
            'miniapp_ticket_mode' => $switch('ارجاع تیکت به مینی‌اپ'),
            'auto_remove_reply_keyboard' => $switch('حذف کیبورد قبلی هنگام شروع مجدد', 'on', 'off'),
            'statusnamecustom' => $switch('اجازهٔ تغییر نام نمایشی', 'onnamecustom', 'offnamecustom'),
            'subscription_link_button' => $switch('دکمهٔ دریافت لینک اشتراک'),
            'premium_emoji_status' => $switch('ایموجی‌های پرمیوم'),
            'languageen' => $switch('زبان انگلیسی'),
            'languageru' => $switch('زبان روسی'),
            'status_keyboard_config' => $switch('دکمه‌های دریافت پیکربندی'),
        ];
        $routine = [
            'daywarn' => $limit('هشدار انقضا (روز مانده)', 0, 365),
            'volumewarn' => $limit('هشدار حجم (گیگابایت مانده)', 0, 100000),
            'removedayc' => $limit('مهلت پیش از پاک‌سازی (روز)', 0, 3650),
            'on_hold_day' => $limit('مهلت اولین اتصال (روز)', 0, 365),
            'panel_curl_timeout' => $limit('مهلت پاسخ پنل (ثانیه)', 1, 120),
            'cron_status' => ['flags', 'کارهای زمان‌بندی‌شده', [
                'test' => 'حذف اشتراک تست منقضی', 'day' => 'هشدار زمان', 'volume' => 'هشدار حجم',
                'remove' => 'پاک‌سازی پس از پایان زمان', 'remove_volume' => 'پاک‌سازی پس از پایان حجم',
                'uptime_node' => 'پایش نودها', 'uptime_panel' => 'پایش موقعیت‌ها', 'on_hold' => 'یادآوری اولین اتصال',
            ]],
        ];
        $cards = [
            'Cartstatus' => $switch('پرداخت کارت‌به‌کارت', 'oncard', 'offcard'),
            'card_display_mode' => ['select', 'انتخاب کارت', ['random' => 'چرخشی', 'direct' => 'نمایش دو کارت نخست']],
            'Cartstatuspv' => $switch('ارسال رسید در پیام خصوصی', 'oncardpv', 'offcardpv'),
            'CartDirect' => ['username', 'نام کاربری دریافت رسید', 33],
            'minbalancecart' => $limit('حداقل مبلغ کارت‌به‌کارت (تومان)', 0, 1000000000),
            'maxbalancecart' => $limit('حداکثر مبلغ کارت‌به‌کارت (تومان)', 0, 1000000000),
            'checkpaycartfirst' => $switch('بررسی اولین پرداخت کارتی', 'onpayverify', 'offpayverify'),
            'sbv_status' => $switch('تطبیق خودکار فوراپ', 'on', 'off'),
            'autoconfirmcart' => $switch('تأیید خودکار رسید پس از مهلت', 'onauto', 'offauto'),
            'statuscardautoconfirm' => $switch('تأیید خودکار در مسیر پرداخت قدیمی', 'onautoconfirm', 'offautoconfirm'),
            'helpcart' => $limit('شناسهٔ پیام راهنمای پرداخت', 0, 2147483647),
            'chashbackcart' => $limit('درصد بازگشت وجه به کیف پول', 0, 100),
        ];
        $gateways = [
            'statusstar' => $switch('استارز تلگرام'),
            'statusnowpayment' => $switch('NowPayments'),
            'nowpaymentstatus' => $switch('پرداخت Plisio', 'onnowpayment', 'offnowpayment'),
            'statustarnado' => $switch('Tronado', 'onternado', 'offternado'),
            'zarinpalstatus' => $switch('زرین‌پال', 'onzarinpal', 'offzarinpal'),
            'statustonpay' => $switch('TonPay', 'ontonpay', 'offtonpay'),
            'statusrialit' => $switch('ریالیت', 'onrialit', 'offrialit'),
            'statustetraminator' => $switch('Tetraminator', 'ontetraminator', 'offtetraminator'),
            'statuscubepay' => $switch('CubePay', 'oncubepay', 'offcubepay'),
            'statusvariza' => $switch('واریزا', 'onvariza', 'offvariza'),
            'statusabangateway' => $switch('آبان‌گیت‌وی', 'onabangateway', 'offabangateway'),
            'statusblupal' => $switch('بلوپال', 'onblupal', 'offblupal'),
            'statusatlaspay' => $switch('AtlasPay', 'onatlaspay', 'offatlaspay'),
        ];
        $credentials = [
            'sbv_api_key' => ['secret', 'کلید API دریافت رویداد فوراپ', 191],
            'merchant_zarinpal' => $secret('شناسهٔ پذیرندهٔ زرین‌پال'),
            'api_plisio' => $secret('کلید Plisio'), 'api_nowpayment' => $secret('کلید NowPayments'),
            'nowpayment_ipn_secret' => $secret('امضای پیام NowPayments'), 'apiternado' => $secret('کلید Tronado'),
            'ipnsigningkeytronado' => $secret('امضای پیام Tronado'), 'apitonpay' => $secret('کلید TonPay'),
            'apiatlaspay' => $secret('کلید AtlasPay'), 'apicubepay' => $secret('کلید CubePay'),
            'apivariza' => $secret('کلید واریزا'), 'variza_webhook_secret' => $secret('امضای پیام واریزا'),
            'apiabangateway' => $secret('کلید آبان‌گیت‌وی'), 'apiblupal' => $secret('کلید بلوپال'),
            'apiiranpay' => $secret('کلید ایران‌پی'),
            'marchent_tronseller' => $secret('کلید قدیمی NowPayments (Tronseller)'),
            'apirialit' => $secret('کلید ریالیت'), 'apitetraminator' => $secret('کلید Tetraminator'),
        ];
        $limits = [
            'minbalance' => ['role_money', 'حداقل شارژ کیف پول (تومان)', null],
            'maxbalance' => ['role_money', 'حداکثر شارژ کیف پول (تومان)', null],
        ];
        foreach (self::gatewayLimits() as $key => $label) {
            $limits['minbalance' . $key] = $limit("حداقل مبلغ $label", 0, 1000000000);
            $limits['maxbalance' . $key] = $limit("حداکثر مبلغ $label", 0, 1000000000);
        }
        $extras = [];
        foreach ([
            'zarinpal' => ['زرین‌پال', 'helpzarinpal', 'chashbackzarinpal'],
            'tronado' => ['Tronado', 'helpiranpay2', 'chashbackiranpay2'],
            'nowpayment' => ['NowPayments', 'helpnowpayment', 'cashbacknowpayment'],
            'plisio' => ['Plisio', 'helpplisio', 'chashbackplisio'],
            'star' => ['استارز', 'helpstar', 'chashbackstar'],
            'perfect' => ['پرفکت مانی', 'helpperfectmony', 'chashbackperfect'],
        ] as [$label, $help, $cashback]) {
            $extras[$help] = $limit("شناسهٔ پیام راهنمای $label", 0, 2147483647);
            $extras[$cashback] = $limit("درصد بازگشت به کیف پول از $label", 0, 100);
        }
        $destinations = [
            'buyreport' => 'خرید', 'otherservice' => 'عملیات اشتراک', 'reporttest' => 'اشتراک تست',
            'otherreport' => 'سایر رویدادها', 'errorreport' => 'خطاها', 'paymentreport' => 'پرداخت',
            'receiptreport' => 'رسید پرداخت', 'porsantreport' => 'پورسانت', 'reportnight' => 'گزارش شبانه',
            'reportcron' => 'اجرای Cron', 'backupfile' => 'پشتیبان',
        ];
        $topics = [];
        foreach ($destinations as $key => $title) {
            $topics[$key] = $limit("شناسهٔ تاپیک $title", 0, 2147483647);
        }

        return [
            'bot' => ['ربات و ثبت‌نام', 'احراز هویت، نمایندگی و پشتیبانی', 'setting', $bot],
            'app' => ['مینی‌اپ و تجربهٔ کاربر', 'رفتار ورود، کیبورد و لینک‌های تحویل', 'setting', $miniapp],
            'schedule' => ['یادآوری و پایش', 'آستانه‌های عمومی و کارهای دوره‌ای ربات', 'setting', $routine],
            'cards' => ['کارت‌به‌کارت', 'انتخاب کارت، تأیید رسید و مبلغ واریز', 'payment', $cards],
            'payments' => ['درگاه‌ها', 'روش‌هایی که در پرداخت به کاربر پیشنهاد می‌شوند', 'payment', $gateways],
            'crypto' => ['واریز مستقیم رمزارز', 'واریز به نشانی دریافت شما و پیگیری پرداخت در شبکه', 'payment', [
                'digistatus' => $switch('نمایش در ربات و مینی‌اپ', 'ondigi', 'offdigi'),
                'minbalancedigitaltron' => $limit('حداقل مبلغ واریز (تومان)', 0, 1000000000),
                'maxbalancedigitaltron' => $limit('حداکثر مبلغ واریز (تومان)', 0, 1000000000),
                'bep20_auto' => $switch('تأیید خودکار تتر روی BEP20'),
            ]],
            'limits' => ['سقف و کف مبلغ', 'حدود شارژ کیف پول بر اساس گروه کاربر و روش پرداخت', 'payment', $limits],
            'keys' => ['کلیدهای اتصال', 'کلیدهای درگاه و سرویس‌های پرداخت', 'payment', $credentials],
            'extras' => ['راهنما و بازگشت وجه', 'پیام‌های راهنمای درگاه و درصد بازگشت به کیف پول', 'payment', $extras],
            'reporting' => ['گروه گزارش تلگرام', 'آیدی گروه و تنظیم ارسال رسید', 'setting', [
                'Channel_Report' => ['chat', 'شناسهٔ عددی گروه گزارش', 20],
                'receipt_topic_reporting' => $switch('ارسال رسید کارت‌به‌کارت به گروه گزارش'),
            ]],
            'topics' => ['تاپیک‌های گزارش', 'شناسهٔ هر تاپیک در گروه گزارش', 'topic', $topics],
        ];
    }

    private static function gatewayLimits(): array
    {
        return [
            'zarinpal' => 'زرین‌پال', 'plisio' => 'Plisio', 'nowpayment' => 'NowPayments',
            'iranpay2' => 'Tronado', 'tonpay' => 'TonPay', 'rialit' => 'ریالیت',
            'tetraminator' => 'Tetraminator', 'cubepay' => 'CubePay', 'blupal' => 'بلوپال',
            'variza' => 'واریزا', 'abangateway' => 'آبان‌گیت‌وی', 'atlaspay' => 'AtlasPay',
            'star' => 'استارز', 'iranpay' => 'ایران‌پی', 'perfect' => 'پرفکت مانی',
        ];
    }

    public static function values(PDO $pdo, array $section, bool $lock = false): array
    {
        [, , $store, $fields] = $section;
        $suffix = $lock ? ' FOR UPDATE' : '';
        if ($store === 'setting') {
            $supported = $pdo->query('SHOW COLUMNS FROM setting')->fetchAll(PDO::FETCH_COLUMN);
            $columns = array_intersect(array_keys($fields), $supported);
            if ($columns === []) {
                return [];
            }
            $rows = $pdo->query('SELECT `' . implode('`,`', $columns) . "` FROM setting LIMIT 2$suffix")->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== 1) {
                throw new RuntimeException('setting table must contain one configuration row');
            }
            return $rows[0];
        }
        $reportGroup = $store === 'topic'
            ? $pdo->query("SELECT Channel_Report FROM setting LIMIT 1$suffix")->fetchColumn() : null;
        [$table, $key, $value] = self::TABLES[$store];
        $marks = implode(',', array_fill(0, count($fields), '?'));
        $fieldNames = array_combine(array_map('strtolower', array_keys($fields)), array_keys($fields));
        $query = $pdo->prepare("SELECT `$key`, `$value` FROM `$table` WHERE `$key` IN ($marks) ORDER BY `$key`$suffix");
        $query->execute(array_keys($fields));
        $result = [];
        foreach ($query->fetchAll(PDO::FETCH_NUM) as [$keyName, $stored]) {
            $keyName = $fieldNames[strtolower(rtrim($keyName))] ?? null;
            if ($keyName === null) {
                continue;
            }
            if (array_key_exists($keyName, $result)) {
                throw new RuntimeException('duplicate configuration key');
            }
            $result[$keyName] = $stored;
        }
        if ($store === 'payment') {
            $result += array_intersect_key(['sbv_api_key' => null, 'card_display_mode' => null, 'bep20_auto' => null], $fields);
        }
        if ($store === 'topic' && $result !== []) {
            $result['__report_group'] = $reportGroup;
        }
        return $result;
    }

    public static function revision(array $values, string $sessionKey): string
    {
        ksort($values);
        return hash_hmac('sha256', serialize($values), $sessionKey);
    }

    public static function save(PDO $pdo, string $key, array $section, array $input, string $revision, string $sessionKey, array $admin): int
    {
        return Store::tx($pdo, static function () use ($pdo, $key, $section, $input, $revision, $sessionKey, $admin): int {
            PanelConfirmation::requireCurrent($pdo, $admin);
            [, , $store, $fields] = $section;
            $values = self::values($pdo, $section, true);
            if (!hash_equals(self::revision($values, $sessionKey), $revision)) {
                throw new InvalidArgumentException('تنظیمات در فاصلهٔ بازکردن فرم تغییر کرده‌اند. صفحه را تازه‌سازی و دوباره بررسی کنید.');
            }
            if (array_diff_key($input, array_intersect_key($values, $fields)) !== []) {
                throw new InvalidArgumentException('فرم شامل یک گزینهٔ نامعتبر است.');
            }
            $change = [];
            $audit = [];
            foreach ($input as $field => $raw) {
                [$type, $label, $limits] = $fields[$field];
                $current = $field === 'card_display_mode' ? ($values[$field] ?? 'random') : $values[$field];
                if ($type !== 'secret' && is_string($raw) && $raw === (string) $current) {
                    continue;
                }
                try {
                    $next = self::normalize($type, $raw, $limits, $values[$field]);
                } catch (InvalidArgumentException $exception) {
                    throw new InvalidArgumentException('مقدار «' . $label . '» معتبر نیست.');
                }
                if ($next !== null && $next !== (string) $values[$field]) {
                    $change[$field] = $next;
                    $audit[$field] = $type === 'secret' ? ['label' => $label, 'updated' => true] : [
                        'label' => $label, 'before' => $values[$field], 'after' => $next,
                    ];
                }
            }
            if ($change === []) {
                return 0;
            }
            self::validateRelated($pdo, $key, $change, $values);
            if ($key === 'reporting' && isset($change['Channel_Report'])) {
                $topicSection = self::sections()['topics'];
                $previous = self::values($pdo, $topicSection, true);
                foreach (array_intersect_key($previous, $topicSection[3]) as $topic => $topicId) {
                    if ($topicId !== null && $topicId !== '' && $topicId !== '0') {
                        $audit[$topic] = ['label' => $topicSection[3][$topic][1], 'before' => $topicId, 'after' => '0'];
                    }
                }
                $pdo->exec("UPDATE topicid SET idreport = '0' WHERE report IN
                    ('buyreport','otherservice','reporttest','otherreport','errorreport','paymentreport','receiptreport','porsantreport','reportnight','reportcron','backupfile')");
            }
            if ($store === 'setting') {
                $set = array_map(static fn (string $field): string => "`$field` = ?", array_keys($change));
                $pdo->prepare('UPDATE setting SET ' . implode(', ', $set))->execute(array_values($change));
            } else {
                [$table, $column, $value] = self::TABLES[$store];
                $query = $pdo->prepare("UPDATE `$table` SET `$value` = ? WHERE `$column` = ?");
                foreach ($change as $field => $stored) {
                    if (in_array($field, ['sbv_api_key', 'card_display_mode', 'bep20_auto'], true) && $values[$field] === null) {
                        $pdo->prepare('INSERT INTO PaySetting (NamePay, ValuePay) VALUES (?, ?)')->execute([$field, $stored]);
                    } else {
                        $query->execute([$stored, $field]);
                    }
                }
            }
            ActivityHistory::recordAdminSettings($pdo, (string) $admin['id_admin'], $key, $audit);
            return count($change);
        });
    }

    public static function clearCache(string $store): void
    {
        $table = $store === 'setting' ? 'setting' : self::TABLES[$store][0];
        SelectCache::clearSelectCache($table);
        SelectCache::faoxima_bust_bot_selectcache($table);
        if ($store === 'setting') {
            SelectCache::clearSelectCache('topicid');
            SelectCache::faoxima_bust_bot_selectcache('topicid');
        }
    }

    private static function normalize(string $type, mixed $raw, mixed $limits, mixed $existing): ?string
    {
        if ($type === 'role_money') {
            if (!is_array($raw) || array_diff_key(self::ROLES, $raw) !== [] || array_diff_key($raw, self::ROLES) !== []) {
                throw new InvalidArgumentException();
            }
            $result = [];
            foreach (self::ROLES as $role => $label) {
                $result[$role] = (int) self::normalize('number', $raw[$role], [0, 1000000000], null);
            }
            return $result === self::roleAmounts($existing) ? null : json_encode($result, JSON_THROW_ON_ERROR);
        }
        if ($type === 'flags') {
            if (!is_array($raw) || array_diff_key($raw, $limits) !== []) {
                throw new InvalidArgumentException();
            }
            $decoded = json_decode((string) $existing, true);
            $decoded = is_array($decoded) ? $decoded : [];
            $configured = Crontab::normalizeCronStatus($existing);
            foreach ($raw as $flag => $enabled) {
                if ($enabled !== '0' && $enabled !== '1') {
                    throw new InvalidArgumentException();
                }
                $decoded[$flag] = $enabled === '1';
            }
            return array_intersect_key($decoded, $raw) == array_intersect_key($configured, $raw)
                ? null : json_encode($decoded, JSON_THROW_ON_ERROR);
        }
        if (!is_string($raw)) {
            throw new InvalidArgumentException();
        }
        $value = trim($raw);
        if ($type === 'select') {
            if ($value === '') {
                return null;
            }
            if (!array_key_exists($value, $limits)) {
                throw new InvalidArgumentException();
            }
            return $value;
        }
        if ($type === 'number') {
            if ($value === '' && ($existing === null || $existing === '')) {
                return null;
            }
            $value = ServiceSearch::asciiDigits($value);
            if (!preg_match('/\A[0-9]{1,10}\z/', $value) || (int) $value < $limits[0] || (int) $value > $limits[1]) {
                throw new InvalidArgumentException();
            }
            return (string) (int) $value;
        }
        if (in_array($type, ['chat', 'support', 'username'], true)) {
            $value = ServiceSearch::asciiDigits($value);
            $pattern = match ($type) {
                'chat' => '/\A-[0-9]{1,19}\z/',
                'support' => '/\A(?:@?[A-Za-z0-9_]{5,32}|[0-9]{1,19})\z/',
                'username' => '/\A@?[A-Za-z][A-Za-z0-9_]{4,31}\z/',
            };
            if ($value !== '' && !preg_match($pattern, $value)) {
                throw new InvalidArgumentException();
            }
            return $value;
        }
        if ($value === '') {
            return null;
        }
        if (!Credentials::configured($value) || strlen($value) > $limits || preg_match('/[[:cntrl:]]/', $value)
            || ($limits === 191 && (strlen($value) < 32 || preg_match('/\s/', $value)))) {
            throw new InvalidArgumentException();
        }
        return $value;
    }

    public static function roleAmounts(mixed $value): array
    {
        $json = json_decode((string) $value, true);
        $values = [];
        foreach (self::ROLES as $role => $label) {
            $raw = is_array($json) ? ($json[$role] ?? 0) : $value;
            $values[$role] = is_numeric($raw) ? (int) $raw : 0;
        }
        return $values;
    }

    private static function validateRelated(PDO $pdo, string $key, array $change, array $old): void
    {
        if ($key === 'cards' && ($change['sbv_status'] ?? null) === 'on') {
            $value = $pdo->query("SELECT ValuePay FROM PaySetting WHERE NamePay = 'sbv_api_key' LIMIT 1")->fetchColumn();
            if (!Credentials::configured($value)) {
                throw new InvalidArgumentException('پیش از فعال‌سازی فوراپ، کلید موجود را ثبت کنید.');
            }
        }
        if ($key === 'topics' && !preg_match('/\A-[1-9][0-9]{4,18}\z/', (string) ($old['__report_group'] ?? ''))
            && count(array_diff($change, ['0'])) > 0) {
            throw new InvalidArgumentException('پیش از ذخیرهٔ تاپیک‌ها، گروه گزارش را ثبت کنید.');
        }
        if ($key === 'crypto' && ($change['digistatus'] ?? null) === 'ondigi' && ManualCrypto::crypto_active_wallets($pdo) === []) {
            throw new InvalidArgumentException('پیش از فعال‌سازی، دست‌کم یک کیف پول قابل دریافت ذخیره و فعال کنید.');
        }
        if ($key === 'crypto' && ($change['bep20_auto'] ?? null) === '1') {
            $wallet = $pdo->query("SELECT wallet_address FROM crypto_wallets WHERE currency='USDT_BEP20' AND enabled=1 LIMIT 1")->fetchColumn();
            if (!is_string($wallet) || !Bep20::ready(Bep20::stream($pdo, trim($wallet)))) {
                throw new InvalidArgumentException('کیف پول BEP20 را فعال کنید و صبر کنید تا هر دو اتصال شبکه در بخش پایش تأیید شوند.');
            }
        }
        if (in_array($key, ['limits', 'cards', 'crypto'], true)) {
            $effective = $change + $old;
            $suffixes = match ($key) {
                'cards' => ['cart'],
                'crypto' => ['digitaltron'],
                default => ['', ...array_keys(self::gatewayLimits())],
            };
            foreach ($suffixes as $suffix) {
                $min = 'minbalance' . $suffix;
                $max = 'maxbalance' . $suffix;
                if (!isset($change[$min]) && !isset($change[$max])) {
                    continue;
                }
                $minimum = $suffix === '' ? self::roleAmounts($effective[$min] ?? null) : [(int) ($effective[$min] ?? 0)];
                $maximum = $suffix === '' ? self::roleAmounts($effective[$max] ?? null) : [(int) ($effective[$max] ?? 0)];
                foreach ($minimum as $role => $amount) {
                    if (($key === 'cards' || $maximum[$role] > 0) && $amount > $maximum[$role]) {
                        throw new InvalidArgumentException('حداقل مبلغ باید کمتر از یا مساوی حداکثر مبلغ باشد.');
                    }
                }
            }
        }
    }
}
