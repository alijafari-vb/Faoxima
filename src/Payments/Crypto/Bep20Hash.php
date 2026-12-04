<?php

declare(strict_types=1);

namespace Faoxima\Payments\Crypto;

use Closure;
use RuntimeException;

final class Bep20Hash
{
    public const CURRENCY = 'USDT_BEP20';
    public const TOKEN = '0x55d398326f99059ff775485246999027b3197955';
    private const TRANSFER = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public static function verify(string $hash, string $wallet, string $amount): array
    {
        $url = trim((string) getenv('FAOXIMA_BEP20_HASH_RPC')) ?: 'https://bsc-rpc.publicnode.com';
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return ['ok' => false, 'reason' => 'api-unreachable'];
        }
        return self::check(static function (string $method, array $params) use ($url): mixed {
            $body = ChainHttp::json($url, ['Content-Type: application/json'], [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
            ], 3300);
            if (($body['jsonrpc'] ?? null) !== '2.0' || ($body['id'] ?? null) !== 1 || !array_key_exists('result', $body)) {
                throw new RuntimeException('RPC response unavailable');
            }
            return $body['result'];
        }, $hash, $wallet, $amount);
    }

    public static function check(Closure $rpc, string $hash, string $wallet, string $amount): array
    {
        $hash = '0x' . preg_replace('/\A0x/i', '', strtolower(trim($hash)));
        $wallet = strtolower(trim($wallet));
        $units = ChainAmount::units($amount, 18);
        if (!preg_match('/\A0x[0-9a-f]{64}\z/', $hash) || !ManualCrypto::crypto_validate_address($wallet, 'BEP20') || $units === null || $units === '0') {
            return ['ok' => false, 'reason' => 'bad-hash-format'];
        }
        try {
            if ($rpc('eth_chainId', []) !== '0x38') {
                return ['ok' => false, 'reason' => 'api-unreachable'];
            }
            $receipt = $rpc('eth_getTransactionReceipt', [$hash]);
            if ($receipt === null) {
                return ['ok' => false, 'reason' => 'tx-not-found'];
            }
            $blockNumber = self::quantity($receipt['blockNumber'] ?? null);
            $blockHash = $receipt['blockHash'] ?? null;
            if (!is_array($receipt) || ($receipt['transactionHash'] ?? null) !== $hash || $blockNumber === null
                || !is_string($blockHash) || !preg_match('/\A0x[0-9a-f]{64}\z/', $blockHash)) {
                return ['ok' => false, 'reason' => 'api-unreachable'];
            }
            if (!in_array($receipt['status'] ?? null, ['0x0','0x1'], true) || !is_array($receipt['logs'] ?? null)) {
                return ['ok' => false, 'reason' => 'api-unreachable'];
            }
            $final = $rpc('eth_getBlockByNumber', ['finalized', false]);
            $finalNumber = self::quantity($final['number'] ?? null);
            if ($finalNumber === null) {
                return ['ok' => false, 'reason' => 'api-unreachable'];
            }
            if ($finalNumber < $blockNumber) {
                return ['ok' => false, 'reason' => 'tx-not-confirmed'];
            }
            $block = $finalNumber === $blockNumber ? $final : $rpc('eth_getBlockByNumber', [$receipt['blockNumber'], false]);
            $timestamp = self::quantity($block['timestamp'] ?? null);
            if (($block['hash'] ?? null) !== $blockHash || self::quantity($block['number'] ?? null) !== $blockNumber
                || $timestamp === null || $timestamp <= 0 || $timestamp > time() + 30) {
                return ['ok' => false, 'reason' => 'tx-not-confirmed'];
            }
            if ($receipt['status'] === '0x0') {
                return ['ok' => false, 'reason' => 'tx-failed'];
            }
        } catch (RuntimeException $error) {
            return ['ok' => false, 'reason' => 'api-unreachable'];
        }

        $target = '0x' . str_repeat('0', 24) . substr($wallet, 2);
        $matches = [];
        $recipientFound = false;
        foreach ($receipt['logs'] as $log) {
            $topics = $log['topics'] ?? null;
            if (($log['address'] ?? null) !== self::TOKEN || !is_array($topics) || count($topics) !== 3
                || ($topics[0] ?? null) !== self::TRANSFER || ($topics[2] ?? null) !== $target || !empty($log['removed'])) {
                continue;
            }
            $recipientFound = true;
            $sender = $topics[1] ?? '';
            $data = $log['data'] ?? '';
            if (!is_string($sender) || !preg_match('/\A0x0{24}[0-9a-f]{40}\z/', $sender) || $sender === $target || $sender === '0x' . str_repeat('0', 64)
                || !is_string($data) || !preg_match('/\A0x[0-9a-f]{64}\z/', $data)
                || ChainAmount::fromHex(substr($data, 2)) !== $units) {
                continue;
            }
            $matches[] = '0x' . substr($sender, -40);
        }
        if (count($matches) !== 1) {
            return ['ok' => false, 'reason' => $matches !== [] ? 'ambiguous-transfer' : ($recipientFound ? 'amount-mismatch' : 'no-matching-bep20-transfer')];
        }
        return ['ok' => true, 'reason' => 'verified', 'detail' => ['amount' => $amount, 'sender' => $matches[0], 'tx_timestamp' => $timestamp]];
    }

    private static function quantity(mixed $value): ?int
    {
        return is_string($value) && preg_match('/\A0x(?:0|[1-9a-f][0-9a-f]{0,13})\z/', $value) ? (int) hexdec(substr($value, 2)) : null;
    }
}
