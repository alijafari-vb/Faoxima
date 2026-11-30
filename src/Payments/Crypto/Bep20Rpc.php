<?php

declare(strict_types=1);

namespace Faoxima\Payments\Crypto;

use RuntimeException;

final class Bep20Rpc
{
    public const TOKEN = '0x55d398326f99059ff775485246999027b3197955';
    public const CHAIN = 56;
    private const TRANSFER = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public function __construct(private string $endpoint, private float $deadline)
    {
    }

    /** RPC credentials are process configuration, outside the web editor and database. */
    public static function configured(): array
    {
        $urls = [trim((string) getenv('FAOXIMA_BEP20_RPC_PRIMARY')), trim((string) getenv('FAOXIMA_BEP20_RPC_SECONDARY'))];
        $hosts = [];
        foreach ($urls as $url) {
            $parts = parse_url($url);
            if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                || empty($parts['host']) || isset($parts['user'], $parts['pass']) || isset($parts['user']) || isset($parts['fragment'])) {
                return [];
            }
            $hosts[] = strtolower(rtrim($parts['host'], '.'));
        }
        $deadline = microtime(true) + 35;
        return $hosts[0] !== $hosts[1] ? [new self($urls[0], $deadline), new self($urls[1], $deadline)] : [];
    }

    public function checkNetwork(): void
    {
        if (self::quantity($this->call('eth_chainId', [])) !== self::CHAIN) {
            throw new RuntimeException('wrong_chain');
        }
    }

    public function block(int|string $number): array
    {
        $block = $this->call('eth_getBlockByNumber', [is_int($number) ? '0x' . dechex($number) : $number, false]);
        if (!is_array($block)) {
            throw new RuntimeException('missing_block');
        }
        $result = [
            'number' => self::quantity($block['number'] ?? null),
            'time' => self::quantity($block['timestamp'] ?? null),
            'hash' => self::hex($block['hash'] ?? null, 64),
        ];
        if ((is_int($number) && $result['number'] !== $number) || $result['time'] <= 0 || $result['time'] > time() + 30) {
            throw new RuntimeException('invalid_block');
        }
        return $result;
    }

    public function logs(string $wallet, int $from, int $to): array
    {
        $logs = $this->call('eth_getLogs', [[
            'address' => self::TOKEN, 'fromBlock' => '0x' . dechex($from), 'toBlock' => '0x' . dechex($to),
            'topics' => [self::TRANSFER, null, '0x' . str_repeat('0', 24) . substr($wallet, 2)],
        ]]);
        if (!is_array($logs) || !array_is_list($logs) || count($logs) >= 500) {
            throw new RuntimeException('invalid_log_batch');
        }
        $events = [];
        foreach ($logs as $log) {
            $event = self::event($log, $wallet);
            $key = $event['tx'] . ':' . $event['index'];
            if ($event['block'] < $from || $event['block'] > $to || isset($events[$key])) {
                throw new RuntimeException('invalid_log_range');
            }
            $events[$key] = $event;
        }
        ksort($events);
        return $events;
    }

    public static function event(mixed $log, string $wallet): array
    {
        if (!is_array($log) || !empty($log['removed']) || strtolower((string) ($log['address'] ?? '')) !== self::TOKEN
            || !is_array($log['topics'] ?? null) || count($log['topics']) !== 3 || ($log['topics'][0] ?? '') !== self::TRANSFER
            || self::hex($log['topics'][2] ?? null, 64) !== '0x' . str_repeat('0', 24) . substr($wallet, 2)) {
            throw new RuntimeException('invalid_transfer');
        }
        $sender = self::hex($log['topics'][1] ?? null, 64);
        if (!str_starts_with($sender, '0x' . str_repeat('0', 24))) {
            throw new RuntimeException('invalid_sender');
        }
        return [
            'tx' => self::hex($log['transactionHash'] ?? null, 64), 'index' => self::quantity($log['logIndex'] ?? null),
            'block' => self::quantity($log['blockNumber'] ?? null), 'block_hash' => self::hex($log['blockHash'] ?? null, 64),
            'wallet' => $wallet, 'sender' => '0x' . substr($sender, -40),
            'units' => self::decimalUnits(self::hex($log['data'] ?? null, 64)),
        ];
    }

    public static function decimalUnits(string $quantity): string
    {
        // ERC-20 data is uint256. Decimal string arithmetic preserves all 78 possible digits.
        $decimal = '0';
        foreach (str_split(substr($quantity, 2)) as $digit) {
            $carry = hexdec($digit);
            for ($offset = strlen($decimal) - 1; $offset >= 0; --$offset) {
                $carry += ((int) $decimal[$offset]) * 16;
                $decimal[$offset] = (string) ($carry % 10);
                $carry = intdiv($carry, 10);
            }
            if ($carry !== 0) {
                $decimal = $carry . $decimal;
            }
        }
        return $decimal;
    }

    private static function hex(mixed $value, int $length): string
    {
        if (!is_string($value) || !preg_match('/\A0x[0-9a-fA-F]{' . $length . '}\z/', $value)) {
            throw new RuntimeException('malformed_hex');
        }
        return strtolower($value);
    }

    private static function quantity(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/\A0x(?:0|[1-9a-fA-F][0-9a-fA-F]{0,13})\z/', $value)) {
            throw new RuntimeException('malformed_quantity');
        }
        return (int) hexdec(substr($value, 2));
    }

    private function call(string $method, array $params): mixed
    {
        $timeout = min(4500, (int) (($this->deadline - microtime(true)) * 1000));
        if ($timeout < 100) {
            throw new RuntimeException('rpc_time_budget');
        }
        $response = '';
        $request = curl_init($this->endpoint);
        curl_setopt_array($request, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT_MS => min(1800, $timeout), CURLOPT_TIMEOUT_MS => $timeout,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 2097152) {
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            if (!curl_exec($request) || curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200) {
                throw new RuntimeException('rpc_transport');
            }
        } finally {
            curl_close($request);
        }
        $value = json_decode($response, true);
        if (!is_array($value) || ($value['jsonrpc'] ?? null) !== '2.0' || ($value['id'] ?? null) !== 1
            || isset($value['error']) || !array_key_exists('result', $value)) {
            throw new RuntimeException('rpc_response');
        }
        return $value['result'];
    }
}
