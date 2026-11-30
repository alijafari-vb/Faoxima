<?php

declare(strict_types=1);

use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Payments\Gateways\CryptoQuotes;

final class TonPaymentProviderFixture
{
    public static array $event = [];
    public static ?array $transaction = null;

    public static function crypto_pay_setting(string $name, string $default): string
    {
        return $default;
    }

    public static function crypto_http_get_json(string $url, array $headers): ?array
    {
        return str_contains($url, '/events/') ? self::$event : self::$transaction;
    }

    public static function crypto_validate_address(string $address, string $network): bool
    {
        return false;
    }

    public static function crypto_amount_within_tolerance(float $expected, float $observed, bool $iranianMode): bool
    {
        return $expected === $observed;
    }
}

class_alias(TonPaymentProviderFixture::class, ManualCrypto::class);
require_once dirname(__DIR__, 2) . '/src/Payments/Gateways/CryptoQuotes.php';

function expectVerification(bool $expected, array $result, string $scenario): void
{
    if ($result['ok'] !== $expected) {
        throw new RuntimeException($scenario . ': ' . $result['reason']);
    }
}

$recipient = '0:' . str_repeat('a', 64);
$jetton = '0:' . str_repeat('b', 64);
$otherWorkchain = '-1:' . str_repeat('a', 64);
$verify = static fn (?string $asset = null): array => CryptoQuotes::cryptoCheckTonTx('fixture', $recipient, 1.0, $asset, false, 'payment memo');
$transfer = ['recipient' => ['address' => $recipient], 'amount' => 1000000000, 'comment' => 'payment memo'];
$action = ['type' => 'TonTransfer', 'status' => 'ok', 'TonTransfer' => $transfer];
TonPaymentProviderFixture::$event = ['actions' => [$action], 'in_progress' => false];
expectVerification(true, $verify(), 'Completed transfer');
TonPaymentProviderFixture::$event['in_progress'] = true;
expectVerification(false, $verify(), 'Event still in progress');
TonPaymentProviderFixture::$event = ['actions' => [array_replace($action, ['status' => 'failed'])]];
expectVerification(false, $verify(), 'Failed transfer');
$action['TonTransfer']['recipient']['address'] = $otherWorkchain;
TonPaymentProviderFixture::$event = ['actions' => [$action]];
expectVerification(false, $verify(), 'Same account hash in a different workchain');

TonPaymentProviderFixture::$event = ['actions' => []];
$message = ['value' => 1000000000, 'destination' => ['address' => $recipient], 'comment' => 'payment memo', 'bounced' => false];
TonPaymentProviderFixture::$transaction = ['success' => true, 'aborted' => false, 'in_msg' => $message];
expectVerification(true, $verify(), 'Completed transaction fallback');
TonPaymentProviderFixture::$transaction['aborted'] = true;
expectVerification(false, $verify(), 'Aborted transaction');
TonPaymentProviderFixture::$transaction['aborted'] = false;
TonPaymentProviderFixture::$transaction['in_msg']['bounced'] = true;
expectVerification(false, $verify(), 'Bounced transfer');

$jettonTransfer = array_replace($transfer, ['jetton' => ['address' => $jetton, 'decimals' => 6], 'amount' => '1000000']);
TonPaymentProviderFixture::$event = ['actions' => [['type' => 'JettonTransfer', 'status' => 'ok', 'JettonTransfer' => $jettonTransfer]]];
expectVerification(true, $verify($jetton), 'Completed jetton transfer');
TonPaymentProviderFixture::$event['actions'][0]['status'] = 'failed';
expectVerification(false, $verify($jetton), 'Failed jetton transfer');

echo "TON payment verification fixtures passed.\n";
