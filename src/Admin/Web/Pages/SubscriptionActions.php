<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Services\Renewal\AdministrativePlans;
use Faoxima\Services\Renewal\AdministrativeSettlement;
use Faoxima\Services\Renewal\AdminRenewalFlow;
use Faoxima\Services\Renewal\Plans;
use Faoxima\Services\Renewal\ReservationCriteria;
use Faoxima\Services\Renewal\ReservationOrders;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Renewal\RenewalText;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionStatus;
use PDO;
use Throwable;

final class SubscriptionActions
{
    public const LABELS = [
        'vol' => 'هدیهٔ حجم', 'days' => 'هدیهٔ روز', 'expiry' => 'تغییر تاریخ انقضا',
        'renew' => 'تمدید فوری', 'reserve' => 'رزرو تمدید',
        'active' => 'فعال‌سازی', 'disabled' => 'غیرفعال‌سازی',
    ];
    public const TRIGGERS = [
        'either' => 'اتمام حجم یا زمان', 'traffic' => 'اتمام حجم',
        'expire' => 'پایان زمان', 'date' => 'تاریخ مشخص',
    ];

    public static function available(array $invoice, array $panel, array $snapshot): array
    {
        if ($snapshot['state'] !== 'live') {
            return [];
        }
        $actions = [];
        $status = $snapshot['status'];
        if (AdminRenewalFlow::rxArCanRenew($invoice['Status']) && in_array($status, ['active', 'expired', 'limited', 'on_hold'], true)
            && in_array($panel['type'], ['rebecca', 'marzban', 'guard', 'x-ui_single', 'remnawave', 'jovadpanel', 'WGDashboard'], true)) {
            if ($snapshot['data_limit'] > 0) {
                $actions[] = 'vol';
            }
            if ($snapshot['expire'] > 0 || ($snapshot['pending_duration'] ?? 0) > 0) {
                $actions[] = 'days';
            }
            if ($panel['type'] === 'rebecca' && !$snapshot['pending'] && in_array($status, ['active','expired'], true)) {
                $actions[] = 'expiry';
            }
            if ($panel['type'] !== 'WGDashboard') {
                $actions[] = 'renew';
                $actions[] = 'reserve';
            }
        }
        if (in_array($panel['type'], ['rebecca', 'marzban', 'pasarguard', 'guard', 'x-ui_single', 'remnawave', 'jovadpanel'], true)) {
            if ($status === 'disabled' || ($status === 'active' && $invoice['Status'] === 'disablebyadmin')) {
                $actions[] = 'active';
            } elseif (in_array($status, ['active', 'expired', 'limited'], true)) {
                $actions[] = 'disabled';
            }
        }
        return array_intersect_key(self::LABELS, array_flip($actions));
    }

    public static function preview(
        PDO $pdo, object $provider, array $invoice, array $panel, array $snapshot,
        string $admin, string $action, string $amount, string $reason, array $options = []
    ): array {
        if (!isset(self::available($invoice, $panel, $snapshot)[$action])) {
            return ['error' => 'این عملیات برای وضعیت فعلی اشتراک در دسترس نیست.'];
        }
        if (strlen($reason) > 1000 || !preg_match('~^.{1,200}$~usD', $reason)
            || preg_match('~://|www\.|\b(?:[a-z0-9-]+\.)+[a-z]{2,}/~i', $reason)) {
            return ['error' => 'دلیل را در حداکثر ۲۰۰ نویسه و بدون لینک بنویسید.'];
        }
        $panelId = ServiceSearch::livePanelUserId($pdo, $invoice, $snapshot['panel_user_id']);
        $cachedId = ServiceSearch::cachedPanelUserId($invoice);
        if ($cachedId !== null && $panelId !== $cachedId) {
            return ['error' => 'شناسهٔ اشتراک در پنل با اطلاعات ذخیره‌شده مطابقت ندارد.'];
        }
        $token = bin2hex(random_bytes(16));
        $preview = [
            'token' => $token, 'admin' => $admin, 'action' => $action, 'reason' => $reason,
            'identity' => self::identity($invoice, $panel, $snapshot, $panelId),
            'expires_at' => time() + 300, 'draft' => null,
            'before' => $snapshot['status'], 'after' => $action,
        ];
        if (in_array($action, ['active', 'disabled'], true)) {
            return $preview;
        }
        $amount = $action === 'expiry' ? 0.0 : self::positiveAmount($amount, 10000);
        if ($amount === null) {
            return ['error' => 'مقدار باید بیشتر از صفر و حداکثر ۱۰٬۰۰۰ باشد، با حداکثر دو رقم اعشار.'];
        }
        $draft = AdminRenewalFlow::rxArNew($admin, $invoice, $panel);
        $draft = array_replace($draft, [
            'web' => true, 't' => $token, 'mode' => 'custom', 'm' => 'carry_all',
            'nf' => 0, 'reason' => $reason, 'vt' => 'unchanged', 'dt' => 'unchanged',
        ]);
        if ($action === 'expiry') {
            $target = ReservationCriteria::reservationParseDate(ServiceSearch::asciiDigits($options['expiry_date'] ?? ''), time());
            if ($target === null || $target <= time() + 300) {
                return ['error'=>'تاریخ انقضا باید حداقل پنج دقیقه و حداکثر یک سال در آینده باشد.'];
            }
            $draft = array_replace($draft, ['quick'=>'expiry', 'm'=>'carry_traffic_reset_time', 'dt'=>'finite', 'dg'=>1, 'absolute_expire'=>$target]);
        } elseif (in_array($action, ['vol', 'days'], true)) {
            $draft['quick'] = $action;
            $draft[$action === 'vol' ? 'vt' : 'dt'] = 'finite';
            $draft[$action === 'vol' ? 'vg' : 'dg'] = $amount;
        } else {
            $days = self::positiveAmount($options['days'] ?? '', 3650);
            if ($days === null) {
                return ['error' => 'مدت تمدید باید بیشتر از صفر و حداکثر ۳۶۵۰ روز باشد.'];
            }
            $policy = $options['policy'] ?? '';
            if (!in_array($policy, Plans::renewalAdminBasePolicies(), true)) {
                return ['error' => 'روش تمدید را انتخاب کنید.'];
            }
            $draft = array_replace($draft, ['m' => $policy, 'vt' => 'finite', 'dt' => 'finite', 'vg' => $amount, 'dg' => $days, 'quick' => 'renew']);
            if ($action === 'reserve') {
                $trigger = $options['trigger'] ?? '';
                if (!isset(self::TRIGGERS[$trigger])) {
                    return ['error' => 'شرط اجرای تمدید رزروی را انتخاب کنید.'];
                }
                $now = time();
                $dateText = ServiceSearch::asciiDigits($options['date'] ?? '');
                $triggerAt = $trigger === 'date' ? ReservationCriteria::reservationParseDate($dateText, $now) : null;
                if ($trigger === 'date' && $triggerAt === null) {
                    return ['error' => 'تاریخ اجرا را در آینده و حداکثر تا یک سال وارد کنید.'];
                }
                $selection = ReservationCriteria::reservationNormalizeSelection([
                    'trigger' => $trigger, 'trigger_at' => $triggerAt, 'policy' => $policy,
                ], $snapshot, $now);
                if (!$selection['ok']) {
                    return ['error' => RenewalText::rxRenewalReasonText($selection['reason'], $selection)];
                }
                $key = ReservationStore::serviceKey($invoice['id_invoice'], '', '');
                if (ReservationOrders::reservationOutstanding($pdo, $key, $invoice['username'], $invoice['Service_location']) !== null) {
                    return ['error' => 'برای این اشتراک یک تمدید رزروی در صف وجود دارد.'];
                }
                $preview['reservation'] = $selection;
            }
        }
        $built = AdministrativePlans::arBuild($pdo, $provider, $panel, $draft, $snapshot);
        if (!$built['ok']) {
            return ['error' => $built['text']];
        }
        $preview['draft'] = $draft;
        $preview['before'] = $preview['after'] = null;
        $preview['plan'] = $built['plan'];
        return $preview;
    }

    private static function positiveAmount(string $amount, int $max): ?float
    {
        $amount = str_replace('٫', '.', ServiceSearch::asciiDigits($amount));
        return preg_match('/^[0-9]{1,5}(?:\.[0-9]{1,2})?$/D', $amount) && (float) $amount > 0 && (float) $amount <= $max
            ? (float) $amount : null;
    }

    public static function confirm(PDO $pdo, object $provider, string $id, string $admin, array $preview): array
    {
        $stale = ['error' => 'پیش‌نمایش منقضی شده یا وضعیت اشتراک تغییر کرده است. دوباره پیش‌نمایش بگیرید.'];
        if (($preview['identity']['id'] ?? '') !== $id || ($preview['admin'] ?? '') !== $admin
            || time() >= ($preview['expires_at'] ?? 0)) {
            return $stale;
        }
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return ['error' => 'تغییر دیگری برای این اشتراک در حال انجام است.'];
        }
        $key = ReservationStore::serviceKey($id, '', '');
        $lock = $preview['token'];
        try {
            if (!ReservationStore::lockAcquire($pdo, $key, $lock)) {
                return ['error' => 'عملیات اشتراک در حال انجام است یا ثبت آن در دسترس نیست.'];
            }
            if ($preview['draft'] !== null && ReservationStore::opFind($pdo, $lock) !== null) {
                return ['notice' => 'این درخواست قبلاً ثبت شده است. نتیجه را در سوابق اشتراک ببینید.'];
            }
            if (isset($preview['reservation']) && ReservationOrders::reservationByPaymentRef($pdo, 'web-admin:' . $lock) !== null) {
                return ['notice' => 'این تمدید رزروی قبلاً ثبت شده است.'];
            }
            $pending = $pdo->prepare("SELECT 1 FROM renewal_operation WHERE service_key = ?
                AND state IN ('applying', 'uncertain', 'reconciling', 'manual_review') LIMIT 1");
            $pending->execute([$key]);
            if ($pending->fetchColumn() !== false) {
                return ['error' => 'یک عملیات تمدید یا هدیه هنوز تعیین تکلیف نشده است. سوابق اشتراک را بررسی کنید.'];
            }
            $invoice = SubscriptionsPage::find($pdo, $id);
            if ($invoice === null) {
                return $stale;
            }
            $panel = SubscriptionsPage::panel($invoice);
            SubscriptionStatus::invalidate($invoice['Service_location'], $invoice['username'], $id);
            $snapshot = SubscriptionsPage::snapshot($pdo, $provider, $invoice, $panel);
            $invoice['Status'] = $snapshot['invoice_status'] ?? $invoice['Status'];
            $action = $preview['action'];
            if (!isset(self::available($invoice, $panel, $snapshot)[$action])
                || self::identity($invoice, $panel, $snapshot, ServiceSearch::livePanelUserId($pdo, $invoice, $snapshot['panel_user_id'])) !== $preview['identity']) {
                return $stale;
            }
            if ($preview['draft'] === null) {
                return self::setStatus($pdo, $provider, $invoice, $preview);
            }
            $built = AdministrativePlans::arBuild($pdo, $provider, $panel, $preview['draft'], $snapshot);
            if (!$built['ok']) {
                return ['error' => $built['text']];
            }
            $planned = $preview['plan'];
            $usesExecutionTime = $planned['time_mode'] === 'reset'
                || ($planned['time_mode'] === 'append' && $planned['before_expire'] <= $preview['expires_at'] - 300);
            if ($planned['data_limit'] !== $built['plan']['data_limit']
                || ($planned['expire'] !== $built['plan']['expire'] && (!$usesExecutionTime || $action === 'expiry'))
                || $planned['target_pending_duration'] !== $built['plan']['target_pending_duration']) {
                return $stale;
            }
            if (isset($preview['reservation'])) {
                return self::reserve($pdo, $invoice, $panel, $snapshot, $preview, $built, $key, $lock);
            }
            $result = AdministrativeSettlement::arRun($provider, $panel, $invoice, $preview['draft'], $built, $lock);
            $operation = $action === 'renew' ? 'تمدید' : 'هدیه';
            return match ($result['state']) {
                'verified' => in_array($result['extend']['admin_finalize']['status'] ?? '', ['done', 'skipped'], true)
                    ? ['success' => "$operation روی پنل تأیید شد."]
                    : ['notice' => "$operation روی پنل تأیید شد و ثبت نهایی در فاکسیما در حال پیگیری است."],
                'pending' => ['notice' => "$operation ثبت شد و نتیجه در حال بررسی است. وضعیت آن را از سوابق اشتراک پیگیری کنید."],
                default => !empty($result['extend']['no_mutation'])
                    ? ['error' => "$operation اعمال نشد. وضعیت اشتراک را بررسی کنید و دوباره پیش‌نمایش بگیرید."]
                    : ['notice' => 'نتیجه قطعی نیست. وضعیت زنده و سوابق را پیش از تکرار بررسی کنید.'],
            };
        } finally {
            ReservationStore::lockRelease($pdo, $key, $lock);
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    private static function reserve(PDO $pdo, array $invoice, array $panel, array $snapshot, array $preview, array $built, string $key, string $token): array
    {
        $selection = ReservationCriteria::reservationNormalizeSelection($preview['reservation'], $snapshot, time());
        if (!$selection['ok']) {
            return ['error' => RenewalText::rxRenewalReasonText($selection['reason'], $selection)];
        }
        $result = ReservationOrders::reservationRegister($pdo, $selection + [
            'service_key' => $key, 'payment_ref' => 'web-admin:' . $token, 'price' => 0,
            'id_user' => $invoice['id_user'], 'id_invoice' => $invoice['id_invoice'], 'username' => $invoice['username'],
            'bottype' => $invoice['bottype'] ?? null, 'name_panel' => $panel['name_panel'], 'code_panel' => $panel['code_panel'],
            'code_product' => $built['q']['code'], 'new_limit_gb' => $built['q']['gb'], 'time_day' => $built['q']['days'],
            'fulfillment' => ['source' => 'admin', 'notify_customer' => false, 'admin_web' => [
                'actor' => $preview['admin'], 'reason' => $preview['reason'],
                'panel_id' => $preview['identity']['panel_id'], 'panel_type' => $panel['type'],
            ]],
        ]);
        if (!$result['ok']) {
            return ['error' => $result['code'] === 'queued_renewal_exists'
                ? 'برای این اشتراک یک تمدید رزروی در صف وجود دارد.'
                : 'ثبت تمدید رزروی ممکن نشد. سوابق اشتراک را بررسی کنید.'];
        }
        return ['success' => 'تمدید رزروی ثبت شد. وضعیت آن در سوابق اشتراک قابل پیگیری است.'];
    }

    public static function cancelReservation(PDO $pdo, string $order, int $reservationId, string $admin): array
    {
        $unavailable = ['error' => 'فقط رزرو مدیریتی که هنوز وارد مرحلهٔ اجرا نشده باشد قابل لغو است.'];
        if ($reservationId <= 0 || !ReservationStore::ensureSchema($pdo)) {
            return $unavailable;
        }
        $pdo->beginTransaction();
        try {
            $select = $pdo->prepare("SELECT fulfillment FROM queued_renewal
                WHERE id = ? AND BINARY id_invoice = ? AND status = 'pending'
                    AND attempt_count = 0 AND COALESCE(stage, '') = '' FOR UPDATE");
            $select->execute([$reservationId, $order]);
            $context = Claims::decode($select->fetchColumn() ?: null);
            if (!is_array($context['admin_web'] ?? null)) {
                $pdo->rollBack();
                return $unavailable;
            }
            $context['admin_web']['cancelled_by'] = $admin;
            $update = $pdo->prepare("UPDATE queued_renewal SET status = 'cancelled', active_key = NULL,
                last_error = NULL, next_attempt_at = NULL, updated_at = ?, fulfillment = ? WHERE id = ?");
            $update->execute([time(), Claims::json($context), $reservationId]);
            $pdo->commit();
            return ['success' => 'رزرو لغو شد.'];
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[admin subscription] reservation cancellation failed (' . $error::class . ')');
            return ['error' => 'لغو رزرو ممکن نشد.'];
        }
    }

    private static function identity(array $invoice, array $panel, array $snapshot, ?string $panelId): array
    {
        return [
            'id' => (string) $invoice['id_invoice'], 'owner' => (string) $invoice['id_user'],
            'name' => $invoice['username'], 'panel' => $invoice['Service_location'],
            'panel_code' => (string) $panel['code_panel'], 'panel_type' => $panel['type'], 'panel_id' => $panelId,
            'local_status' => $invoice['Status'], 'status' => $snapshot['status'],
            'limit' => $snapshot['data_limit'], 'expire' => $snapshot['expire'],
            'pending_duration' => $snapshot['pending_duration'],
        ];
    }

    private static function setStatus(PDO $pdo, object $provider, array $invoice, array $preview): array
    {
        $audit = [
            'admin' => $preview['admin'], 'reason' => $preview['reason'],
            'before' => $preview['before'], 'target' => $preview['action'],
        ];
        $insert = $pdo->prepare("INSERT INTO service_other (id_user, username, value, time, price, type, status, output)
            VALUES (?, ?, ?, ?, '0', 'admin_subscription_status', 'review', ?)");
        $insert->execute([$invoice['id_user'], $invoice['username'], $invoice['id_invoice'], time(), json_encode($audit, JSON_UNESCAPED_UNICODE)]);
        $record = $pdo->lastInsertId();
        try {
            $result = SubscriptionStatus::change($pdo, $provider, $invoice, $preview['action'], asAdmin: true);
        } catch (Throwable $error) {
            error_log('[admin subscription status] operation=' . (int) $record . ' error=' . $error::class);
            return ['error' => 'نتیجه از پنل تأیید نشد. وضعیت زنده را قبل از درخواست دوباره بررسی کنید.'];
        }
        $state = match ($result['code']) {
            200 => 'verified', 409 => 'failed', default => 'review',
        };
        if ($state === 'verified') {
            $audit['after'] = $preview['action'];
        }
        $pdo->prepare("UPDATE service_other SET status = ?, output = ? WHERE id = ?")
            ->execute([$state, json_encode($audit, JSON_UNESCAPED_UNICODE), $record]);
        return [$state === 'verified' ? 'success' : 'error' => $result['message']];
    }
}
