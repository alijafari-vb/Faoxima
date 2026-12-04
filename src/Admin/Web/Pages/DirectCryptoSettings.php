<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Activity\ActivityHistory;
use Faoxima\Admin\Web\Support\PanelConfirmation;
use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Gateways\Tronado\Client as Tronado;
use InvalidArgumentException;
use PDO;

final class DirectCryptoSettings
{
    public static function wallets(PDO $pdo): array
    {
        $stored = $pdo->query('SELECT currency, network, label, wallet_address, wallet_memo, enabled, verification_mode
            FROM crypto_wallets ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $wallets = array_column($stored, null, 'currency');
        foreach (self::networks() as $code => [$network, $label, $mode]) {
            $wallets[$code] ??= [
                'currency' => $code, 'network' => $network, 'label' => $label, 'wallet_address' => '',
                'wallet_memo' => null, 'enabled' => 0, 'verification_mode' => $mode,
            ];
        }
        return $wallets;
    }

    public static function networks(): array
    {
        $networks = [];
        foreach (ManualCrypto::crypto_supported_currencies() as $code => $meta) {
            $networks[$code] = [$meta['network'], $meta['label'], 'automated'];
        }
        return $networks;
    }

    public static function save(PDO $pdo, array $input, string $sessionKey, array $admin): void
    {
        $code = $input['currency'] ?? null;
        $networks = self::networks();
        if (!is_string($code) || !isset($networks[$code]) || !is_string($input['revision'] ?? null)
            || !is_string($input['address'] ?? null) || !in_array($input['enabled'] ?? null, ['0', '1'], true)) {
            throw new InvalidArgumentException('فرم کیف پول معتبر نیست.');
        }
        [$network, $label, $mode] = $networks[$code];
        $selectedMode = $input['verification_mode'] ?? $mode;
        if ($code === 'USDT_BEP20' && !in_array($selectedMode, ['manual', 'automated'], true)) {
            throw new InvalidArgumentException('روش بررسی کیف پول معتبر نیست.');
        }
        $address = trim($input['address']);
        $enabled = (int) $input['enabled'];

        Store::tx($pdo, static function () use ($pdo, $input, $sessionKey, $admin, $code, $network, $label, $mode, $selectedMode, $address, $enabled): void {
            PanelConfirmation::requireCurrent($pdo, $admin);
            if ($code === 'TRX' && $enabled === 1) {
                $tronado = $pdo->query("SELECT ValuePay FROM PaySetting WHERE NamePay = 'walletaddress' LIMIT 1 FOR UPDATE")->fetchColumn();
                if (Tronado::walletsCollide($address, $tronado)) {
                    throw new InvalidArgumentException('برای دریافت TRX نشانی جداگانه‌ای از کیف پول ترونادو وارد کنید.');
                }
            }
            $query = $pdo->prepare('SELECT currency, network, label, wallet_address, wallet_memo, enabled, verification_mode
                FROM crypto_wallets WHERE currency = ? FOR UPDATE');
            $query->execute([$code]);
            $stored = $query->fetch(PDO::FETCH_ASSOC);
            $wallet = $stored ?: [
                'currency' => $code, 'network' => $network, 'label' => $label, 'wallet_address' => '',
                'wallet_memo' => null, 'enabled' => 0, 'verification_mode' => $mode,
            ];
            if (!hash_equals(PanelSettings::revision($wallet, $sessionKey), $input['revision'])) {
                throw new InvalidArgumentException('تنظیمات کیف پول تغییر کرده‌اند. صفحه را تازه‌سازی و دوباره بررسی کنید.');
            }
            if (strcasecmp($wallet['network'], $network) !== 0 || ($code !== 'USDT_BEP20' && $wallet['verification_mode'] !== $mode)) {
                throw new InvalidArgumentException('شبکه یا نوع بررسی ذخیره‌شده با این فرم سازگار نیست. تنظیمات ربات را بررسی کنید.');
            }
            $nextMode = $code === 'USDT_BEP20' ? $selectedMode : $mode;
            if ($code === 'USDT_BEP20' && $nextMode === 'automated' && $enabled === 1 && !ManualCrypto::crypto_has_mode_column($pdo)) {
                throw new InvalidArgumentException('ابتدا آماده‌سازی پایگاه دادهٔ هش‌چکر را اجرا کنید.');
            }
            $oldAddress = trim($wallet['wallet_address']);
            if (($enabled === 1 || $address !== $oldAddress) && !ManualCrypto::crypto_validate_address($address, $network)) {
                throw new InvalidArgumentException('نشانی کیف پول با قالب این شبکه سازگار نیست.');
            }
            if ($oldAddress !== $address && $oldAddress !== '' && ($address === '' || trim((string) $wallet['wallet_memo']) !== '')) {
                throw new InvalidArgumentException('برای توقف دریافت، کیف پول را غیرفعال کنید و نشانی را نگه دارید. تغییر نشانیِ دارای یادداشت در تنظیمات ربات انجام می‌شود.');
            }
            if ($oldAddress === $address && (int) $wallet['enabled'] === $enabled && $wallet['verification_mode'] === $nextMode) {
                return;
            }
            if ($stored) {
                $pdo->prepare('UPDATE crypto_wallets SET wallet_address = ?, enabled = ?, verification_mode=? WHERE currency = ?')
                    ->execute([$address, $enabled, $nextMode, $code]);
            } else {
                $pdo->prepare('INSERT INTO crypto_wallets (currency, network, label, wallet_address, enabled, verification_mode)
                    VALUES (?, ?, ?, ?, ?, ?)')->execute([$code, $network, $label, $address, $enabled, $nextMode]);
            }
            ActivityHistory::recordAdminSettings($pdo, (string) $admin['id_admin'], 'crypto_wallet:' . $code, [
                'wallet_address' => ['label' => 'نشانی دریافت', 'before' => $oldAddress, 'after' => $address],
                'enabled' => ['label' => 'وضعیت دریافت', 'before' => (int) $wallet['enabled'], 'after' => $enabled],
                'verification_mode' => ['label' => 'شیوهٔ بررسی', 'before' => $wallet['verification_mode'], 'after' => $nextMode],
            ]);
        });
    }
}
