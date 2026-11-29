<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Services\Renewal\AdministrativePlans;
use Faoxima\Services\Renewal\AdministrativeSettlement;
use Faoxima\Services\Renewal\AdminRenewalFlow;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionStatus;
use PDO;
use Throwable;

final class SubscriptionActions
{
    public const LABELS = [
        'vol' => 'هدیهٔ حجم', 'days' => 'هدیهٔ روز',
        'active' => 'فعال‌سازی', 'disabled' => 'غیرفعال‌سازی',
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
        string $admin, string $action, string $amount, string $reason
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
        if (!in_array($action, ['vol', 'days'], true)) {
            return $preview;
        }
        $amount = str_replace('٫', '.', ServiceSearch::asciiDigits($amount));
        if (!preg_match('/^[0-9]{1,5}(?:\.[0-9]{1,2})?$/D', $amount) || (float) $amount <= 0 || (float) $amount > 10000) {
            return ['error' => 'مقدار باید بیشتر از صفر و حداکثر ۱۰٬۰۰۰ باشد، با حداکثر دو رقم اعشار.'];
        }
        $draft = AdminRenewalFlow::rxArNew($admin, $invoice, $panel);
        $draft = array_replace($draft, [
            'web' => true, 't' => $token, 'mode' => 'custom', 'm' => 'carry_all', 'quick' => $action,
            'nf' => 0, 'reason' => $reason, 'vt' => 'unchanged', 'dt' => 'unchanged',
        ]);
        $draft[$action === 'vol' ? 'vt' : 'dt'] = 'finite';
        $draft[$action === 'vol' ? 'vg' : 'dg'] = (float) $amount;
        $built = AdministrativePlans::arBuild($pdo, $provider, $panel, $draft, $snapshot);
        if (!$built['ok']) {
            return ['error' => $built['text']];
        }
        $preview['draft'] = $draft;
        $preview['before'] = $preview['after'] = null;
        $preview['plan'] = $built['plan'];
        return $preview;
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
            if ($planned['data_limit'] !== $built['plan']['data_limit']
                || ($planned['expire'] !== $built['plan']['expire'] && !($planned['time_mode'] === 'append' && $planned['before_expire'] <= $preview['expires_at'] - 300))
                || $planned['target_pending_duration'] !== $built['plan']['target_pending_duration']) {
                return $stale;
            }
            $result = AdministrativeSettlement::arRun($provider, $panel, $invoice, $preview['draft'], $built, $lock);
            return match ($result['state']) {
                'verified' => in_array($result['extend']['admin_finalize']['status'] ?? '', ['done', 'skipped'], true)
                    ? ['success' => 'هدیه روی پنل تأیید شد.']
                    : ['notice' => 'هدیه روی پنل تأیید شد و ثبت نهایی در فاکسیما در حال پیگیری است.'],
                'pending' => ['notice' => 'هدیه ثبت شد و نتیجه در حال بررسی است. وضعیت آن را از سوابق اشتراک پیگیری کنید.'],
                default => !empty($result['extend']['no_mutation'])
                    ? ['error' => 'هدیه اعمال نشد. وضعیت اشتراک را بررسی کنید و دوباره پیش‌نمایش بگیرید.']
                    : ['error' => 'نتیجهٔ هدیه مشخص نیست. وضعیت زنده و سوابق را پیش از تکرار بررسی کنید.'],
            };
        } finally {
            ReservationStore::lockRelease($pdo, $key, $lock);
            SubscriptionInvoice::releaseChange($pdo, $id);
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
