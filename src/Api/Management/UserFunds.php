<?php

namespace Faoxima\Api\Management;

use Faoxima\Api\Runtime\EndpointSupport;
use PDO;

final class UserFunds
{
    public static function addBalance(PDO $pdo, string $method, array $data): void
    {
        EndpointSupport::validateMethod('POST', $method);


        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 200);
        }
        if (!isset($data['amount']) || empty($data['amount'])) {
            EndpointSupport::sendJsonResponse(false, "amount empty", [], 200);
        }
        $amount = filter_var($data['amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($amount === false || !\Faoxima\Wallet\Balance\Balances::credit($pdo, $data['chat_id'], $amount)) {
            EndpointSupport::sendJsonResponse(false, 'Invalid amount or balance update failed', [], 422);
            return;
        }
        if (is_callable([\Faoxima\Wallet\Ledger\Ledger::class, 'record'])) {
            \Faoxima\Wallet\Ledger\Ledger::record($pdo, $data['chat_id'], 'credit', $data['amount'], 'admin_credit', 'افزایش موجودی توسط ادمین');
        }
        $text_balance = "💎 کاربر عزیز مبلغ " . \Faoxima\Core\Support\Formatting::rxFormatToman($data['amount']) . " تومان به موجودی کیف پول تان اضافه گردید.";
        sendmessage($data['chat_id'], $text_balance, null, 'html');
        EndpointSupport::sendJsonResponse(true, "Successful");
    }

    public static function withdrawal(PDO $pdo, string $method, array $data): void
    {
        EndpointSupport::validateMethod('POST', $method);


        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 200);
        }
        if (!isset($data['amount']) || empty($data['amount'])) {
            EndpointSupport::sendJsonResponse(false, "amount empty", [], 200);
        }
        $amount = filter_var($data['amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($amount === false || !\Faoxima\Wallet\Balance\Balances::charge($pdo, $data['chat_id'], $amount)['ok']) {
            EndpointSupport::sendJsonResponse(false, 'Invalid amount or insufficient balance', [], 422);
            return;
        }
        if (is_callable([\Faoxima\Wallet\Ledger\Ledger::class, 'record'])) {
            \Faoxima\Wallet\Ledger\Ledger::record($pdo, $data['chat_id'], 'debit', $data['amount'], 'admin_debit', 'کاهش موجودی توسط ادمین');
        }
        $text_balance = "❌ کاربر عزیز مبلغ " . \Faoxima\Core\Support\Formatting::rxFormatToman($data['amount']) . " تومان از  موجودی کیف پول تان کسر گردید.";
        sendmessage($data['chat_id'], $text_balance, null, 'html');
        EndpointSupport::sendJsonResponse(true, "Successful");
    }

    public static function zeroBalance(string $method, array $data): void
    {
        EndpointSupport::validateMethod('POST', $method);


        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 500);
        }
        \Faoxima\Core\Database\Db::update("user", "Balance", 0, "id", $data['chat_id']);
        EndpointSupport::sendJsonResponse(true, "Successful");
    }

    public static function setBecomingNegative(string $method, array $data): void
    {
        EndpointSupport::validateMethod('POST', $method);


        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 200);
        }
        if (!isset($data['amount'])) {
            EndpointSupport::sendJsonResponse(false, "amount empty", [], 200);
        }
        $amount = $data['amount'];
        if (!is_int($amount) && !is_string($amount)) {
            EndpointSupport::sendJsonResponse(false, 'Invalid credit limit', [], 422);
            return;
        }
        try {
            $amount = (string) $amount;
            $mode = $data['mode'] ?? match ($amount) {
                '0', 'inherit' => 'inherit',
                'unlimited' => 'unlimited',
                default => 'fixed',
            };
            \Faoxima\Wallet\Balance\ResellerCredit::updateUser(
                \Faoxima\Core\Database\Db::getDatabaseConnection(), (string) $data['chat_id'],
                is_string($mode) ? $mode : '', $amount
            );
        } catch (\InvalidArgumentException $exception) {
            EndpointSupport::sendJsonResponse(false, $exception->getMessage(), [], 422);
            return;
        }
        EndpointSupport::sendJsonResponse(true, "Successful");
    }

    public static function setPercentageDiscount(string $method, array $data): void
    {
        EndpointSupport::validateMethod('POST', $method);


        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 200);
        }
        if (!isset($data['percentage'])) {
            EndpointSupport::sendJsonResponse(false, "percentage empty", [], 200);
        }
        \Faoxima\Core\Database\Db::update("user", "pricediscount", $data['percentage'], "id", $data['chat_id']);
        EndpointSupport::sendJsonResponse(true, "Successful");
    }
}
