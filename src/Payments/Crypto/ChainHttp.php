<?php

declare(strict_types=1);

namespace Faoxima\Payments\Crypto;

final class ChainHttp
{
    public static function json(string $url, array $headers = [], ?array $payload = null, int $timeout = 4500): ?array
    {
        $result = self::request($url, $headers, $payload, $timeout, false);
        if (!self::retryable($result, $payload) || !function_exists('faoxima_apply_curl_proxy')) {
            return $result;
        }
        try {
            return self::request($url, $headers, $payload, $timeout, true);
        } catch (\Throwable $error) {
            error_log('[crypto transport] Could not use the Telegram proxy: ' . $error::class);
            return null;
        }
    }

    private static function retryable(?array $response, ?array $payload): bool
    {
        if ($response === null) {
            return true;
        }
        if (($payload['jsonrpc'] ?? null) !== '2.0' || ($response['jsonrpc'] ?? null) !== '2.0'
            || array_key_exists('result', $response) || !is_array($response['error'] ?? null)) {
            return false;
        }
        $code = $response['error']['code'] ?? null;
        $message = $response['error']['message'] ?? '';
        return in_array($code, [429, -32002, -32005, -32603], true)
            || (in_array($code, [-32000, -32016], true) && is_string($message)
                && preg_match('/rate.limit|too many requests|temporarily unavailable|overloaded|quota/i', $message) === 1);
    }

    private static function request(string $url, array $headers, ?array $payload, int $timeout, bool $proxy): ?array
    {
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeout, 2200),
            CURLOPT_TIMEOUT_MS => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '',
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'User-Agent: FaoximaCrypto/1.0'], $headers),
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2097152) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        try {
            if ($proxy) {
                faoxima_apply_curl_proxy($curl, 'telegram');
            }
            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($curl);
        }
        if (!$ok || $status === 403 || $status === 408 || $status === 429 || $status >= 500) {
            return null;
        }
        if ($status < 200 || $status >= 300) {
            return [];
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }
}
