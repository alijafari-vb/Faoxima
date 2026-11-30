<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Payments\Crypto\Bep20;

final class CryptoCurrenciesHandler extends \Faoxima\Api\Handlers\BaseHandler
{

    private const CURRENCY_META = [
        'TRX'        => ['icon_key' => 'tron',   'color' => '#e53935', 'fa_name' => 'ترون',           'network' => 'TRON', 'memo' => false],
        'USDT_TRC20' => ['icon_key' => 'tether', 'color' => '#26a17b', 'fa_name' => 'تتر روی ترون',    'network' => 'TRON', 'memo' => false],
        'TON'        => ['icon_key' => 'ton',    'color' => '#0098ea', 'fa_name' => 'تون',            'network' => 'TON',  'memo' => true],
        'USDT_TON'   => ['icon_key' => 'tether', 'color' => '#26a17b', 'fa_name' => 'تتر روی تون',     'network' => 'TON',  'memo' => true],
    ];

    public function handle(): void
    {
        $this->requireMethod('GET');
        if (!ManualCrypto::crypto_payment_enabled()) {
            \Faoxima\Api\Runtime\Response::fail(409, 'واریز مستقیم رمزارز غیرفعال است.');
        }

        if (!method_exists(\Faoxima\Payments\Crypto\ManualCrypto::class, 'crypto_active_wallets') || !method_exists(\Faoxima\Payments\Crypto\ManualCrypto::class, 'crypto_supported_currencies')) {
            \Faoxima\Api\Runtime\Response::fail(503, 'crypto offline درگاه روی این سرور تنظیم نشده است');
        }

        $autoSupported = \Faoxima\Payments\Crypto\ManualCrypto::crypto_supported_currencies();
        $manualSupported = method_exists(\Faoxima\Payments\Crypto\ManualCrypto::class, 'crypto_manual_currencies') ? \Faoxima\Payments\Crypto\ManualCrypto::crypto_manual_currencies() : [];
        $supported = $autoSupported + $manualSupported;
        $activeWallets = \Faoxima\Payments\Crypto\ManualCrypto::crypto_active_wallets();

        $currencies = [];
        $hasAuto = false;
        $hasManual = false;
        $hasChainWatch = false;
        $pdo = \Faoxima\Api\Runtime\Db::pdo();
        foreach ($activeWallets as $w) {
            $code = strtoupper((string)($w['currency'] ?? ''));
            if ($code === '' || !isset($supported[$code])) continue;
            $chainWatch = $code === Bep20::CURRENCY && Bep20::enabled($pdo);
            $isManual = !$chainWatch && isset($manualSupported[$code]);
            $hasChainWatch = $hasChainWatch || $chainWatch;
            if ($isManual) { $hasManual = true; } elseif (!$chainWatch) { $hasAuto = true; }

            $meta = self::CURRENCY_META[$code] ?? [
                'icon_key' => 'coin',
                'color'    => '#d4b878',
                'fa_name'  => $supported[$code]['fa_short'] ?? $code,
                'network'  => $supported[$code]['network'] ?? '',
                'memo'     => false,
            ];
            $currencies[] = [
                'code'              => $code,
                'name'              => $meta['fa_name'],
                'label'             => $supported[$code]['label'] ?? $meta['fa_name'],
                'icon_key'          => $meta['icon_key'],
                'color'             => $meta['color'],
                'network'           => $supported[$code]['network'] ?? $meta['network'],
                'wallet_address'    => (string)($w['wallet_address'] ?? ''),
                'memo_required'     => (bool)$meta['memo'],
                'verification_mode' => $chainWatch ? 'chain_watch' : ($isManual ? 'manual' : 'automated'),
                'is_manual'         => $isManual,
                'receipt_required'  => $isManual,
            ];
        }

        [$minimum, $maximum] = ManualCrypto::crypto_payment_limits();

        if ($hasAuto && $hasManual) {
            $hint = 'برای شبکه‌های خودکار فقط هش تراکنش کافی است. برای شبکه‌های دستی، بعد از هش باید عکس رسید نیز ارسال شود و تایید نهایی توسط ادمین انجام می‌شود.';
        } elseif ($hasManual) {
            $hint = 'این شبکه‌ها به‌صورت خودکار بررسی نمی‌شوند. بعد از هش باید عکس رسید تراکنش نیز ارسال شود و تایید نهایی توسط ادمین انجام می‌شود.';
        } elseif ($hasAuto) {
            $hint = 'پس از پرداخت، فقط هش (Hash / TxID) تراکنش کافی است — نیازی به ارسال عکس نیست.';
        } else {
            $hint = $hasChainWatch ? '' : 'کیف پولی برای واریز مستقیم در دسترس نیست.';
        }
        if ($hasChainWatch) {
            $hint = trim($hint . ' برای تتر روی BEP20، مبلغ دقیق را بفرستید. تأیید پس از قطعی‌شدن شبکه انجام می‌شود.');
        }

        \Faoxima\Api\Runtime\Response::ok([
            'currencies'           => $currencies,
            'min_amount_toman'     => $minimum,
            'max_amount_toman'     => $maximum,
            'hint'                 => $hint,
        ]);
    }
}
