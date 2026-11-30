<?php

namespace Faoxima\Admin\Telegram\Handlers;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Throwable;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Handler stage. Inherited by value: $adminAction, $adminExecution, $backadmin, $backuser, $callback_query_id, $connect, $dataget, $from_id, $keyboardexportdata, $rx_cron_apply, $rx_cron_cfg, $rx_cron_h, $rx_cron_hs, $setting, $setting_panel, $text, $textbotlang.
 * Inherited or exported by reference: $filename, $id_invoice, $invoice, $result, $row, $value.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ExportsAndOperationalSettings
{
    public static function handle(
        $adminAction,
        $adminExecution,
        $backadmin,
        $backuser,
        $callback_query_id,
        $connect,
        $dataget,
        &$filename,
        $from_id,
        &$id_invoice,
        &$invoice,
        $keyboardexportdata,
        &$result,
        &$row,
        $rx_cron_apply,
        $rx_cron_cfg,
        $rx_cron_h,
        $rx_cron_hs,
        $setting,
        $setting_panel,
        $text,
        $textbotlang,
        &$value
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 1:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['users']['selectoption'], $keyboardexportdata, 'HTML');
            break;
        case 2:
            \Faoxima\Telegram\Navigation\Steps::step('admin_nav_cron_settings', $from_id);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['users']['selectoption'], $setting_panel, 'HTML');
            break;
        case 3:
            if (method_exists(\Faoxima\Core\Cron\Schedules::class, 'buildCronJobsKeyboard')) {
                \Faoxima\Telegram\Navigation\Steps::step('admin_nav_cron_jobs', $from_id);
                $rx_cron_title = "🕚 زمان‌بندی کرون‌ها\n\nبرای تغییر بازهٔ اجرای هر کرون روی ⚙️ تنظیمات همان ردیف بزنید.";
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $rx_cron_title, \Faoxima\Core\Cron\Schedules::buildCronJobsKeyboard(), 'HTML');
            } else {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ سیستم کرون در دسترس نیست.", $setting_panel, 'HTML');
            }
            break;
        case 4:
            if (!empty($callback_query_id)) {
                telegram('answerCallbackQuery', [
                    'callback_query_id' => $callback_query_id,
                    'cache_time' => 1,
                ]);
            }
            break;
        case 5:
            \Faoxima\Telegram\Navigation\Steps::step('admin_nav_cron_settings', $from_id);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['users']['selectoption'], $setting_panel, 'HTML');
            break;
        case 6:
            if (method_exists(\Faoxima\Core\Cron\Schedules::class, 'getCronJobDefinitions') && method_exists(\Faoxima\Core\Cron\Schedules::class, 'loadCronSchedules') && method_exists(\Faoxima\Core\Cron\Schedules::class, 'describeCronSchedule')) {
                $rx_cron_key = $rx_cron_cfg[1];
                $rx_cron_defs = \Faoxima\Core\Cron\Schedules::getCronJobDefinitions();
                if (!isset($rx_cron_defs[$rx_cron_key])) {
                    telegram('answerCallbackQuery', [
                        'callback_query_id' => $callback_query_id,
                        'text' => "❌ کرون نامعتبر",
                        'show_alert' => true,
                        'cache_time' => 5,
                    ]);
                    return;
                }
                $rx_cron_def = $rx_cron_defs[$rx_cron_key];
                $rx_cron_schedules = \Faoxima\Core\Cron\Schedules::loadCronSchedules();
                $rx_cron_current = $rx_cron_schedules[$rx_cron_key] ?? $rx_cron_def['default'];
                $rx_cron_current_label = \Faoxima\Core\Cron\Schedules::describeCronSchedule($rx_cron_current);
                $rx_cron_label = (string) ($rx_cron_def['admin_label'] ?? $rx_cron_key);
                $rx_cron_minute_options = [1, 2, 3, 5, 10, 15, 30];
                $rx_cron_hour_options   = [1, 2, 3, 6, 12];
                $rx_cron_day_options    = [1, 2, 5, 7];
                $rx_cron_rows = [];
                $rx_cron_row = [];
                foreach ($rx_cron_minute_options as $rx_cron_v) {
                    $rx_cron_row[] = ['text' => "🕒 هر {$rx_cron_v} دقیقه", 'callback_data' => "cronjob_apply-{$rx_cron_key}-minute-{$rx_cron_v}"];
                    if (count($rx_cron_row) === 2) { $rx_cron_rows[] = $rx_cron_row; $rx_cron_row = []; }
                }
                if (!empty($rx_cron_row)) { $rx_cron_rows[] = $rx_cron_row; $rx_cron_row = []; }
                foreach ($rx_cron_hour_options as $rx_cron_v) {
                    $rx_cron_row[] = ['text' => "⏰ هر {$rx_cron_v} ساعت", 'callback_data' => "cronjob_apply-{$rx_cron_key}-hour-{$rx_cron_v}"];
                    if (count($rx_cron_row) === 2) { $rx_cron_rows[] = $rx_cron_row; $rx_cron_row = []; }
                }
                if (!empty($rx_cron_row)) { $rx_cron_rows[] = $rx_cron_row; $rx_cron_row = []; }
                foreach ($rx_cron_day_options as $rx_cron_v) {
                    $rx_cron_row[] = ['text' => "📅 هر {$rx_cron_v} روز", 'callback_data' => "cronjob_apply-{$rx_cron_key}-day-{$rx_cron_v}"];
                    if (count($rx_cron_row) === 2) { $rx_cron_rows[] = $rx_cron_row; $rx_cron_row = []; }
                }
                if (!empty($rx_cron_row)) { $rx_cron_rows[] = $rx_cron_row; }
                $rx_cron_rows[] = [
                    ['text' => "⛔ غیرفعال", 'callback_data' => "cronjob_apply-{$rx_cron_key}-disabled-1"],
                ];
                $rx_cron_hour_fields = ['lottery' => 'lottery_hour', 'statusday' => 'statusday_hour'];
                $rx_cron_has_hour = isset($rx_cron_hour_fields[$rx_cron_key]);
                $rx_cron_hour_now = $rx_cron_has_hour ? (int) ($setting[$rx_cron_hour_fields[$rx_cron_key]] ?? 0) : 0;
                if ($rx_cron_has_hour) {
                    $rx_cron_rows[] = [
                        ['text' => "🕛 ساعت اجرا: {$rx_cron_hour_now}:00", 'callback_data' => "cronjob_sethour-{$rx_cron_key}"],
                    ];
                }
                $rx_cron_rows[] = [
                    ['text' => "🔙 بازگشت به لیست کرون‌ها", 'callback_data' => "cronjobs_settings"],
                ];
                $rx_cron_keyboard = json_encode(['inline_keyboard' => $rx_cron_rows], JSON_UNESCAPED_UNICODE);
                $rx_cron_text = "⚙️ تنظیم زمان‌بندی\n\n📌 کرون: <b>{$rx_cron_label}</b>\n⏱ زمان فعلی: <b>{$rx_cron_current_label}</b>\n\nزمان‌بندی جدید را انتخاب کنید:";
                if ($rx_cron_has_hour) {
                    $rx_cron_text .= "\n\n🕛 اگر بازه را روی «هر ۱ روز» بگذاری، این کرون رأس ساعت <b>{$rx_cron_hour_now}:00</b> (به وقت تهران) اجرا می‌شود.\nبرای تغییرِ این ساعت، دکمهٔ «تنظیم ساعت اجرا» را بزن.\n(برای حالت «هر N ساعت/دقیقه» این ساعت بی‌اثر است و دقیقاً طبق همان بازه اجرا می‌شود.)";
                }
                \Faoxima\Telegram\Navigation\Steps::step('cronjob_set_value', $from_id);
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $rx_cron_text, $rx_cron_keyboard, 'HTML');
            }
            break;
        case 7:
            if (method_exists(\Faoxima\Core\Cron\Schedules::class, 'updateCronSchedule') && method_exists(\Faoxima\Core\Cron\Schedules::class, 'buildCronJobsKeyboard')) {
                $rx_cron_key  = $rx_cron_apply[1];
                $rx_cron_unit = $rx_cron_apply[2];
                $rx_cron_val  = max(1, (int) $rx_cron_apply[3]);
                $rx_cron_ok   = \Faoxima\Core\Cron\Schedules::updateCronSchedule($rx_cron_key, ['unit' => $rx_cron_unit, 'value' => $rx_cron_val]);
                if (method_exists(\Faoxima\Core\Cron\Crontab::class, 'activecron')) {
                    try { @\Faoxima\Core\Cron\Crontab::activecron(); } catch (Throwable $rx_cron_e) {}
                }
                if (!empty($callback_query_id)) {
                    telegram('answerCallbackQuery', [
                        'callback_query_id' => $callback_query_id,
                        'text' => $rx_cron_ok ? "✅ ذخیره شد" : "❌ ذخیره نشد",
                        'show_alert' => false,
                        'cache_time' => 0,
                    ]);
                }
                \Faoxima\Telegram\Navigation\Steps::step('admin_nav_cron_jobs', $from_id);
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "🕚 زمان‌بندی کرون‌ها\n\nبرای تغییر بازهٔ اجرای هر کرون روی ⚙️ تنظیمات همان ردیف بزنید.", \Faoxima\Core\Cron\Schedules::buildCronJobsKeyboard(), 'HTML');
            }
            break;
        case 8:
            $rx_h_field = $rx_cron_h[1] === 'lottery' ? 'lottery_hour' : 'statusday_hour';
            $rx_h_now   = (int) ($setting[$rx_h_field] ?? 0);
            \Faoxima\Telegram\Navigation\Steps::step("cronjob_get_hour-{$rx_cron_h[1]}", $from_id);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "🕛 ساعت اجرای این کرون را به‌صورت عددی بین <b>0</b> تا <b>23</b> ارسال کنید (به وقت تهران).\n\nساعت فعلی: <b>{$rx_h_now}:00</b>", $backadmin, 'HTML');
            break;
        case 9:
            $rx_h_field = $rx_cron_hs[1] === 'lottery' ? 'lottery_hour' : 'statusday_hour';
            if (!ctype_digit((string) $text) || (int) $text < 0 || (int) $text > 23) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ لطفاً فقط یک عدد بین 0 تا 23 ارسال کنید.", $backadmin, 'HTML');
                return;
            }
            \Faoxima\Core\Database\Db::update("setting", $rx_h_field, (int) $text, null, null);
            \Faoxima\Telegram\Navigation\Steps::step('admin_nav_cron_jobs', $from_id);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "✅ ساعت اجرا روی <b>" . (int) $text . ":00</b> تنظیم شد.", \Faoxima\Core\Cron\Schedules::buildCronJobsKeyboard(), 'HTML');
            break;
        case 10:
        case 11:
        case 12:
            [$table, $label] = match ((int) $adminAction) {
                10 => ['user', 'دیتای کاربران'],
                11 => ['invoice', 'سفارشات کاربران'],
                12 => ['Payment_report', 'پرداختی‌های کاربران'],
            };
            self::export($connect, $from_id, $table, $label);
            break;
        }

        return true;
    }

    private static function export(\mysqli $connect, int|string $chatId, string $table, string $label): void
    {
        $spreadsheet = null;
        $file = false;
        try {
            $result = $connect->query("SELECT * FROM `$table`");
            if ($result->num_rows === 0) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($chatId, '❌ داده‌ای برای خروجی وجود ندارد.', null, 'HTML');
                return;
            }

            $directory = realpath(sys_get_temp_dir());
            $root = realpath(dirname(__DIR__, 4));
            $documentRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
            if ($directory === false || $root === false || $directory === $root || str_starts_with($directory, $root . DIRECTORY_SEPARATOR)
                || ($documentRoot !== false && ($directory === $documentRoot || str_starts_with($directory, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)))) {
                throw new \RuntimeException('private_export_directory_unavailable');
            }
            $file = tempnam($directory, 'faoxima-export-');
            if ($file === false || dirname($file) !== $directory || !chmod($file, 0600)) {
                throw new \RuntimeException('private_export_file_unavailable');
            }

            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $fields = $result->fetch_fields();
            foreach ($fields as $column => $field) {
                $sheet->setCellValueExplicit([$column + 1, 1], $field->name, DataType::TYPE_STRING);
            }
            $row = 2;
            while ($values = $result->fetch_row()) {
                foreach ($values as $column => $value) {
                    if ($table === 'user' && $fields[$column]->name === 'token') {
                        continue;
                    }
                    $sheet->setCellValueExplicit([$column + 1, $row], (string) $value, DataType::TYPE_STRING);
                }
                $row++;
            }
            (new Xlsx($spreadsheet))->save($file);
            $delivery = sendDocument($chatId, $file, "🪪 خروجی $label", $table . '_' . date('Y-m-d') . '.xlsx');
            if (!is_array($delivery) || ($delivery['ok'] ?? null) !== true) {
                throw new \RuntimeException('export_delivery_unconfirmed');
            }
        } catch (Throwable $error) {
            error_log('[admin export] ' . $table . ': ' . $error::class);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($chatId, '❌ تهیه یا ارسال خروجی تأیید نشد.', null, 'HTML');
        } finally {
            if ($file !== false) {
                unlink($file);
            }
            $spreadsheet?->disconnectWorksheets();
        }
    }

}
