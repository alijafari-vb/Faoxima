<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Faoxima\Api\Runtime\Db;
use Faoxima\Api\Runtime\Input;
use Faoxima\Api\Runtime\Response;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Services\Subscriptions\ServiceSearch;

final class SubscriptionPreferencesHandler extends BaseHandler
{
    public function handle(): void
    {
        $this->requireMethod('POST');
        $invoice = $this->subscriptionInvoice(Input::string($this->data, 'username'));
        $days = self::threshold($this->data['warning_days'] ?? null, 365);
        $volume = self::threshold($this->data['warning_gb'] ?? null, 10000);
        Db::execute('UPDATE invoice SET notice_days = ?, notice_gb = ? WHERE id_invoice = ? AND id_user = ?',
            [$days, $volume, $invoice['id_invoice'], $this->user['id']]);
        SelectCache::clearSelectCacheRow('invoice', 'id_invoice', (string) $invoice['id_invoice']);
        Response::ok(['message' => 'تنظیمات یادآوری ذخیره شد.']);
    }

    private static function threshold(mixed $value, int $maximum): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $digits = is_string($value) || is_int($value) ? ServiceSearch::asciiDigits(trim((string) $value)) : '';
        if (!preg_match('/^[0-9]{1,5}$/D', $digits) || (int) $digits > $maximum) {
            Response::badRequest('عدد واردشده برای یادآوری معتبر نیست.');
        }
        return (int) $digits;
    }
}
