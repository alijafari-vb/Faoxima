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
    public static function reviewTransfer(PDO $pdo, array $input, array $admin): void
    {
        $hash = $input['tx_hash'] ?? null;
        $index = $input['log_index'] ?? null;
        $note = is_string($input['note'] ?? null) ? trim($input['note']) : '';
        if (!is_string($hash) || !preg_match('/\A0x[0-9a-f]{64}\z/', $hash)
            || !is_string($index) || !preg_match('/\A[0-9]{1,10}\z/', $index) || (int) $index > 4294967295
            || $note === '' || !mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > 500) {
            throw new InvalidArgumentException('انتقال انتخاب‌شده یا یادداشت بررسی معتبر نیست.');
        }
        Store::tx($pdo, static function () use ($pdo, $admin, $hash, $index, $note): void {
            PanelConfirmation::requireCurrent($pdo, $admin);
            $update = $pdo->prepare("UPDATE fx_bep20_transfer SET reviewed_at=?, reviewed_by=?, review_note=?
                WHERE tx_hash=? AND log_index=? AND reviewed_at IS NULL AND state NOT IN ('accepted','delivered')");
            $update->execute([time(), (string) $admin['id_admin'], $note, $hash, (int) $index]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('انتقال پیش‌تر بررسی شده یا وضعیت آن تغییر کرده است.');
            }
            ActivityHistory::recordAdminSettings($pdo, (string) $admin['id_admin'], 'bep20:review', [
                'transfer' => ['label' => 'انتقال BEP20', 'after' => $hash . ':' . $index],
                'review' => ['label' => 'نتیجهٔ بررسی', 'after' => $note],
            ]);
        });
    }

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
        $networks['USDT_BEP20'] = ['BEP20', 'تتر روی BNB Smart Chain', 'manual'];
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
        $address = trim($input['address']);
        $enabled = (int) $input['enabled'];

        Store::tx($pdo, static function () use ($pdo, $input, $sessionKey, $admin, $code, $network, $label, $mode, $address, $enabled): void {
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
            if (strcasecmp($wallet['network'], $network) !== 0 || $wallet['verification_mode'] !== $mode) {
                throw new InvalidArgumentException('شبکه یا نوع بررسی ذخیره‌شده با این فرم سازگار نیست. تنظیمات ربات را بررسی کنید.');
            }
            $oldAddress = trim($wallet['wallet_address']);
            if (($enabled === 1 || $address !== $oldAddress) && !ManualCrypto::crypto_validate_address($address, $network)) {
                throw new InvalidArgumentException('نشانی کیف پول با قالب این شبکه سازگار نیست.');
            }
            if ($oldAddress !== $address && $oldAddress !== '' && ($address === '' || trim((string) $wallet['wallet_memo']) !== '')) {
                throw new InvalidArgumentException('برای توقف دریافت، کیف پول را غیرفعال کنید و نشانی را نگه دارید. تغییر نشانیِ دارای یادداشت در تنظیمات ربات انجام می‌شود.');
            }
            if ($oldAddress === $address && (int) $wallet['enabled'] === $enabled) {
                return;
            }
            if ($stored) {
                $pdo->prepare('UPDATE crypto_wallets SET wallet_address = ?, enabled = ? WHERE currency = ?')
                    ->execute([$address, $enabled, $code]);
            } else {
                $pdo->prepare('INSERT INTO crypto_wallets (currency, network, label, wallet_address, enabled, verification_mode)
                    VALUES (?, ?, ?, ?, ?, ?)')->execute([$code, $network, $label, $address, $enabled, $mode]);
            }
            ActivityHistory::recordAdminSettings($pdo, (string) $admin['id_admin'], 'crypto_wallet:' . $code, [
                'wallet_address' => ['label' => 'نشانی دریافت', 'before' => $oldAddress, 'after' => $address],
                'enabled' => ['label' => 'وضعیت دریافت', 'before' => (int) $wallet['enabled'], 'after' => $enabled],
            ]);
        });
    }
}
