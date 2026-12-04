<?php

declare(strict_types=1);

namespace Faoxima\Admin\Activity;

use PDO;
use RuntimeException;

final class ActivitySources
{
    public const TABLES = [
        'user', 'invoice', 'wallet_ledger', 'Payment_report', 'checkout_order', 'payment_fulfillment',
        'service_other', 'queued_renewal', 'renewal_operation', 'cancel_service', 'support_message',
        'Giftcodeconsumed', 'test_account_user_override', 'user_card_block', 'affiliate_referral_claims',
        'Requestagent', 'Discount', 'DiscountSell', 'admin',
    ];

    public static function definitions(PDO $pdo): array
    {
        $tables = [];
        foreach (self::TABLES as $table) {
            $query = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $query->execute([$table]);
            $tables[$table] = array_fill_keys($query->fetchAll(PDO::FETCH_COLUMN), true);
        }
        foreach (['user', 'invoice', 'wallet_ledger', 'Payment_report', 'service_other', 'cancel_service', 'queued_renewal', 'renewal_operation'] as $required) {
            if ($tables[$required] === []) {
                throw new RuntimeException("Missing activity source $required. Run the Faoxima schema update first.");
            }
        }
        $account = ['user' => 'NEW.id', 'legacy_time' => self::date('NEW.register'), 'kind' => "'registration'"];
        $userUpdates = [];
        $accountFields = [
            'User_Status' => 'user_status', 'agent' => 'user_role', 'expire' => 'agent_expiry',
            'pricediscount' => 'user_discount', 'maxbuyagent' => 'agent_limit', 'limit_usertest' => 'test_quota',
            'limitchangeloc' => 'relocation_limit', 'status_cron' => 'notifications', 'verify' => 'user_verification',
            'card_verify_bypass' => 'payment_access', 'cardpayment' => 'payment_access', 'number' => 'phone',
            'namecustom' => 'account_name', 'username' => 'telegram_name', 'roll_Status' => 'terms',
            'auth_exempt' => 'user_verification', 'affiliates' => 'referral', 'score' => 'reward_points',
        ];
        foreach (array_intersect_key($accountFields, $tables['user']) as $field => $kind) {
            $userUpdates[] = [
                'user' => 'NEW.id', 'kind' => "'$kind'", 'when' => self::changed($field),
                'details' => in_array($field, ['number', 'namecustom'], true) ? 'NULL' : self::difference([$field]),
            ];
        }
        $userUpdates[] = [
            'user' => 'NEW.id', 'kind' => "'wallet_balance'", 'when' => self::changed('Balance'),
            'amount' => 'COALESCE(' . self::number('NEW.Balance') . ', 0) - COALESCE(' . self::number('OLD.Balance') . ', 0)',
            'details' => self::difference(['Balance']),
        ];
        $invoice = ['id' => 'NEW.id_invoice', 'user' => 'NEW.id_user', 'invoice' => 'NEW.id_invoice'];
        $purchase = $invoice + [
            'kind' => "CASE WHEN NEW.name_product = 'سرویس تست' THEN 'trial' ELSE 'purchase' END",
            'state' => 'NEW.Status', 'amount' => self::number('NEW.price_product'),
            'legacy_time' => self::date('NEW.time_sell'),
            'details' => self::object(['username' => 'NEW.username', 'panel' => 'NEW.Service_location',
                'plan' => 'NEW.name_product', 'volume' => 'NEW.Volume', 'volume_unit' => 'NEW.Volume_unit', 'days' => 'NEW.Service_time']),
        ];
        $invoiceUpdates = [
            $invoice + ['kind' => "CASE WHEN @fx_observing_subscription = 1 THEN 'subscription_sync'
                WHEN NEW.Status IN ('removebyuser','removebyadmin','removed','deleted','cancel') THEN 'subscription_delete'
                WHEN OLD.Status IN ('unpaid','processing','manual_review','pending') THEN " . $purchase['kind'] . " ELSE 'subscription_status' END",
                'state' => 'NEW.Status', 'when' => self::changed('Status'), 'details' => self::difference(['Status']),
                'system_when' => '@fx_observing_subscription = 1'],
            $invoice + ['kind' => "'transfer'", 'related' => 'OLD.id_user', 'when' => self::changed('id_user'), 'details' => self::difference(['id_user'])],
            $invoice + ['kind' => "'relocation'", 'when' => self::changed('Service_location'), 'details' => self::difference(['Service_location'])],
            $invoice + ['kind' => "'subscription_name'", 'when' => self::changed('username'), 'details' => self::difference(['username'])],
            $invoice + ['kind' => "'subscription_plan'", 'when' => self::changed('Volume', 'Service_time', 'name_product', 'Volume_unit'),
                'details' => self::difference(['Volume', 'Service_time', 'name_product', 'Volume_unit'])],
            $invoice + ['kind' => "'subscription_note'", 'when' => self::changed('note')],
        ];
        $limits = array_keys(array_intersect_key($tables['invoice'], array_flip(['ip_limit', 'hwid_limit', 'symbolic_limit_enabled', 'symbolic_limit_users'])));
        if ($limits !== []) {
            $invoiceUpdates[] = $invoice + ['kind' => "'subscription_limits'", 'when' => self::changed(...$limits), 'details' => self::difference($limits)];
        }

        $reference = self::invoiceReference('NEW.id_invoice');
        $operationInvoice = self::operationInvoice('NEW');
        $isOperationRef = "NEW.ref_table = 'service_other' AND NEW.ref_id REGEXP '^[0-9]{1,10}$'";
        // A subquery can evaluate its lookup key before the outer CASE chooses a branch.
        $walletOperationId = "CAST(CASE WHEN $isOperationRef THEN NEW.ref_id END AS UNSIGNED)";
        $walletOperation = '(SELECT ' . self::operationInvoice('o') . " FROM service_other o WHERE o.id = $walletOperationId)";
        $wallet = [
            'user' => 'NEW.id_user', 'kind' => "CASE
                WHEN NEW.category IN ('admin_credit', 'admin_debit') THEN 'wallet_admin'
                WHEN NEW.category IN ('transfer_in', 'transfer_out') THEN 'wallet_transfer'
                WHEN NEW.category LIKE '%refund%' THEN 'wallet_refund'
                WHEN NEW.category IN ('deposit', 'topup', 'wallet_topup', 'wallet_deposit', 'charge_wallet') OR LEFT(NEW.category, 6) = 'topup_' THEN 'wallet_topup'
                WHEN NEW.category LIKE '%gift%' OR NEW.category LIKE '%bonus%' THEN 'wallet_gift'
                ELSE 'wallet_entry' END",
            'invoice' => self::invoiceReference("CASE WHEN NEW.ref_table = 'invoice' THEN NEW.ref_id
                WHEN $isOperationRef THEN $walletOperation ELSE NEW.id_order END"),
            'amount' => "CASE WHEN NEW.direction = 'debit' THEN -CAST(NEW.amount AS SIGNED) ELSE CAST(NEW.amount AS SIGNED) END",
            'legacy_time' => 'UNIX_TIMESTAMP(NEW.created_at)',
            'details' => self::object(['category' => 'NEW.category', 'balance' => 'NEW.balance_after']),
            'legacy_role' => "CASE WHEN NEW.category IN ('admin_credit', 'admin_debit') THEN 'admin' ELSE 'unknown' END",
        ];
        $payment = [
            'user' => 'NEW.id_user', 'invoice' => $reference, 'kind' => "'payment'", 'state' => 'NEW.payment_Status',
            'amount' => self::number('NEW.price'), 'legacy_time' => 'COALESCE(' . self::date('NEW.at_updated') . ', ' . self::date('NEW.time') . ')',
            'details' => self::object(['method' => 'NEW.Payment_Method']),
        ];
        $operationRef = self::invoiceReference($operationInvoice);
        $adminRole = "CASE WHEN NEW.type IN ('admin_subscription_status', 'extend_user_by_admin') THEN 'admin' ELSE 'unknown' END";
        $adminId = "CASE WHEN NEW.type = 'extend_user_by_admin' THEN NEW.id_user WHEN NEW.type = 'admin_subscription_status' THEN "
            . self::json('NEW.output', 'admin') . ' END';
        $operation = [
            'user' => "CASE WHEN NEW.type = 'extend_user_by_admin' THEN " . self::invoiceOwner($operationRef) . ' ELSE NEW.id_user END',
            'invoice' => $operationRef, 'kind' => "CASE
                WHEN NEW.type = 'extend_user' THEN 'renewal'
                WHEN NEW.type = 'wallet_renewal' THEN 'renewal_funding'
                WHEN NEW.type = 'extend_user_by_admin' THEN 'admin_renewal'
                WHEN NEW.type = 'extra_user' THEN 'volume'
                WHEN NEW.type = 'extra_time_user' THEN 'time'
                WHEN NEW.type = 'change_location' THEN 'relocation_order'
                WHEN NEW.type = 'transfertouser' THEN 'transfer_order'
                WHEN NEW.type = 'admin_subscription_status' THEN 'admin_subscription_status'
                ELSE 'service_operation' END",
            'state' => 'NEW.status', 'amount' => self::number('NEW.price'), 'legacy_time' => self::date('NEW.time'),
            'actor' => $adminId, 'role' => $adminRole, 'legacy_actor' => $adminId, 'legacy_role' => $adminRole,
            'details' => self::object(['operation' => 'NEW.type', 'username' => 'NEW.username',
                'days' => 'COALESCE(' . self::number(self::json('NEW.value', 'day')) . ', ' . self::number(self::json('NEW.value', 'time')) . ')',
                'volume' => 'COALESCE(' . self::number(self::json('NEW.value', 'volume_value')) . ', ' . self::number(self::json('NEW.value', 'volume')) . ')',
                'before_bytes' => self::number(self::json('NEW.value', 'old_volume')),
                'before_expiry' => self::number(self::json('NEW.value', 'expire_old'))]),
        ];
        $reservation = [
            'user' => 'NEW.id_user', 'invoice' => $reference, 'kind' => "'reservation'", 'state' => 'NEW.status',
            'amount' => self::number('NEW.price'), 'legacy_time' => 'COALESCE(' . self::date('NEW.applied_at') . ', ' . self::date('NEW.created_at') . ')',
            'details' => self::object(['volume' => 'NEW.new_limit_gb', 'days' => 'NEW.time_day', 'trigger' => 'NEW.trigger_type', 'trigger_at' => 'NEW.trigger_at']),
        ];
        $renewal = [
            'user' => "COALESCE(" . self::json('NEW.finalize_context', 'uid') . ', ' . self::invoiceOwner($reference) . ')',
            'invoice' => $reference, 'kind' => "CASE WHEN NEW.source = 'admin' THEN CASE "
                . self::json('NEW.finalize_context', 'quick') . " WHEN 'vol' THEN 'admin_volume' WHEN 'days' THEN 'admin_time' ELSE 'admin_renewal' END ELSE 'renewal_execution' END",
            'state' => 'NEW.state', 'legacy_time' => 'NULLIF(NEW.updated_at, 0)',
            'legacy_role' => "CASE WHEN NEW.source = 'admin' THEN 'admin' ELSE 'unknown' END",
            'legacy_actor' => self::json('NEW.finalize_context', 'adm'),
            'details' => self::object(['method' => 'NEW.method', 'policy' => 'NEW.policy',
                'before_bytes' => self::number(self::json('NEW.before_state', 'data_limit')),
                'after_bytes' => 'COALESCE(' . self::number(self::json('NEW.result_state', 'data_limit')) . ', ' . self::number(self::json('NEW.target_state', 'data_limit')) . ')',
                'before_expiry' => self::number(self::json('NEW.before_state', 'expire')),
                'after_expiry' => 'COALESCE(' . self::number(self::json('NEW.result_state', 'expire')) . ', ' . self::number(self::json('NEW.target_state', 'expire')) . ')']),
        ];
        $refund = [
            'user' => 'NEW.id_user', 'invoice' => $reference, 'kind' => "'refund'", 'state' => 'NEW.status',
            'amount' => 'NEW.refund_amount', 'legacy_time' => self::date('NEW.resolved_at'),
            'details' => self::object(['username' => 'NEW.username']),
        ];
        $sources = [
            'user' => ['i' => [$account], 'u' => $userUpdates, 'd' => [['id' => 'OLD.id', 'user' => 'OLD.id', 'kind' => "'user_delete'"]]],
            'invoice' => ['i' => [$purchase], 'u' => $invoiceUpdates,
                'd' => [['id' => 'OLD.id_invoice', 'user' => 'OLD.id_user', 'invoice' => 'OLD.id_invoice', 'kind' => "'subscription_delete'",
                    'details' => self::object(['username' => 'OLD.username', 'panel' => 'OLD.Service_location'])]]],
            'wallet_ledger' => ['i' => [$wallet]],
            'Payment_report' => ['i' => [$payment], 'u' => [$payment + ['when' => self::changed('payment_Status', 'Payment_Method', 'price', 'id_invoice')]]],
            'service_other' => ['i' => [$operation], 'u' => [$operation + ['when' => self::changed('status')]]],
            'queued_renewal' => ['i' => [$reservation], 'u' => [$reservation + ['when' => self::changed('status')]]],
            'renewal_operation' => ['i' => [$renewal], 'u' => [$renewal + ['when' => self::changed('state', 'finalize_state')]]],
            'cancel_service' => ['i' => [$refund], 'u' => [$refund + ['when' => self::changed('status', 'refund_amount')]]],
        ];
        return $sources + self::optional($tables);
    }

    private static function optional(array $tables): array
    {
        $sources = [];
        $checkout = [
            'user' => 'NEW.id_user', 'invoice' => self::invoiceReference('NEW.target'), 'kind' => "'checkout'",
            'state' => 'NEW.status', 'amount' => 'NEW.final_price', 'legacy_time' => 'NULLIF(NEW.updated_at, 0)',
            'details' => self::object(['operation' => 'NEW.operation', 'method' => 'NEW.payment_method',
                'wallet_amount' => 'NEW.wallet_amount', 'external_amount' => 'NEW.external_amount']),
        ];
        $ticket = ['user' => 'NEW.iduser', 'kind' => "'ticket'", 'state' => 'NEW.status', 'legacy_time' => self::date('NEW.time'),
            'details' => self::object(['tracking' => 'NEW.Tracking'])];
        if (isset($tables['support_message']['result'])) {
            $ticket += ['legacy_actor' => "CASE WHEN NEW.result = 'user' THEN NEW.iduser END",
                'legacy_role' => "CASE WHEN NEW.result = 'user' THEN 'user' ELSE 'unknown' END"];
        }
        $override = ['user' => 'NEW.user_id', 'kind' => "'test_quota'", 'legacy_time' => 'NULLIF(NEW.updated_at, 0)',
            'legacy_actor' => 'NEW.updated_by', 'legacy_role' => "CASE WHEN NEW.updated_by IS NOT NULL THEN 'admin' ELSE 'unknown' END",
            'details' => self::object(['remaining' => 'NEW.remaining_limit', 'enabled' => 'NEW.active'])];
        $paymentField = static fn (string $field): string => "(SELECT p.$field FROM Payment_report p WHERE p.id = NEW.payment_report_id)";
        $fulfillment = ['user' => $paymentField('id_user'), 'invoice' => self::invoiceReference($paymentField('id_invoice')),
            'kind' => "'payment_fulfillment'", 'state' => 'NEW.state', 'legacy_time' => 'NULLIF(NEW.updated_at, 0)',
            'details' => self::object(['operation' => 'NEW.operation_type', 'payment_id' => 'NEW.payment_report_id'])];
        $referral = ['user' => 'NEW.invitee_id', 'related' => 'NEW.reagent', 'kind' => "'referral'", 'legacy_time' => self::date('NEW.time'),
            'details' => self::object(['referrer' => 'NEW.reagent', 'invitee' => 'NEW.invitee_id'])];
        $agent = ['user' => 'NEW.id', 'kind' => "'agent_request'", 'state' => 'NEW.status', 'legacy_time' => self::date('NEW.time'),
            'details' => self::object(['agent' => 'NEW.type'])];
        $codeUse = ['user' => 'NEW.id_user', 'kind' => "'gift_code'", 'legacy_time' => 'NULL'];
        if (isset($tables['Giftcodeconsumed']['kind'], $tables['Giftcodeconsumed']['consumed_at'], $tables['Giftcodeconsumed']['related_order'])) {
            $codeUse = array_replace($codeUse, [
                'kind' => "CASE WHEN NEW.kind = 'sell' THEN 'discount_use' ELSE 'gift_code' END",
                'legacy_time' => self::date('NEW.consumed_at'), 'invoice' => self::invoiceReference('NEW.related_order'),
            ]);
        }
        $admin = ['id' => 'NEW.id_admin', 'user' => 'NEW.id_admin', 'kind' => "'admin_role'", 'legacy_time' => 'NULL',
            'details' => self::object(['rule' => 'NEW.rule'])];
        foreach ([
            'checkout_order' => ['i' => [$checkout], 'u' => [$checkout + ['when' => self::changed('status', 'fulfillment_state')]]],
            'payment_fulfillment' => ['i' => [$fulfillment], 'u' => [$fulfillment + ['when' => self::changed('state')]]],
            'support_message' => ['i' => [$ticket], 'u' => [$ticket + ['when' => self::changed('status')]]],
            'test_account_user_override' => ['i' => [$override], 'u' => [$override + ['when' => self::changed('remaining_limit', 'active')]]],
            'Giftcodeconsumed' => ['i' => [$codeUse]],
            'Requestagent' => ['i' => [$agent], 'u' => [$agent + ['when' => self::changed('status', 'type')]]],
            'admin' => ['i' => [$admin], 'u' => [array_replace($admin, ['when' => self::changed('rule'), 'details' => self::difference(['rule'])])],
                'd' => [['id' => 'OLD.id_admin', 'user' => 'OLD.id_admin', 'kind' => "'admin_role'", 'state' => "'deleted'"]]],
            'affiliate_referral_claims' => ['i' => [$referral]],
            'user_card_block' => ['i' => [['user' => 'NEW.user_id', 'kind' => "'card_block'", 'legacy_time' => 'NULL']],
                'd' => [['user' => 'OLD.user_id', 'kind' => "'card_unblock'"]]],
        ] as $table => $rules) {
            if ($tables[$table] !== []) {
                $sources[$table] = $rules;
            }
        }
        foreach (['Discount' => ['gift_code_manage', 'code', 'limituse'], 'DiscountSell' => ['discount_manage', 'codeDiscount', 'limitDiscount']] as $table => [$kind, $code, $limit]) {
            if (!isset($tables[$table]['target_user'], $tables[$table]['status'])) {
                continue;
            }
            $fields = array_keys(array_intersect_key($tables[$table], array_flip(['price', $limit, 'section', 'value_type'])));
            $base = ['user' => 'NEW.target_user', 'kind' => "'$kind'", 'state' => 'NEW.status',
                'legacy_time' => 'NULL', 'details' => self::object(['value' => 'NEW.price', 'limit' => "NEW.$limit"])];
            $sources[$table] = ['i' => [$base], 'u' => [array_replace($base, [
                'when' => self::changed($code, 'target_user', 'status', ...$fields), 'related' => 'OLD.target_user',
                'details' => $fields === [] ? 'NULL' : self::difference($fields),
            ])], 'd' => [['user' => 'OLD.target_user', 'kind' => "'$kind'", 'state' => "'deleted'"]]];
        }
        return $sources;
    }

    private static function changed(string ...$fields): string
    {
        return implode(' OR ', array_map(static fn (string $field): string => "NOT (BINARY NEW.`$field` <=> BINARY OLD.`$field`)", $fields));
    }

    private static function difference(array $fields): string
    {
        $before = $after = [];
        foreach ($fields as $field) {
            $before[$field] = "OLD.`$field`";
            $after[$field] = "NEW.`$field`";
        }
        return self::object(['before' => self::object($before), 'after' => self::object($after)]);
    }

    private static function object(array $fields): string
    {
        $args = [];
        foreach ($fields as $key => $value) {
            $args[] = "'$key', $value";
        }
        return 'JSON_OBJECT(' . implode(', ', $args) . ')';
    }

    private static function json(string $field, string $key): string
    {
        return "CASE WHEN JSON_VALID($field) THEN NULLIF(JSON_UNQUOTE(JSON_EXTRACT($field, '$.$key')), 'null') END";
    }

    private static function date(string $field): string
    {
        return "CASE WHEN $field REGEXP '^[0-9]{10}$' THEN CAST($field AS UNSIGNED)
            WHEN REPLACE($field, '/', '-') REGEXP '^(19|20)[0-9]{2}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'
                THEN UNIX_TIMESTAMP(STR_TO_DATE(REPLACE($field, '/', '-'), '%Y-%m-%d %H:%i:%s')) END";
    }

    private static function number(string $field): string
    {
        return "CASE WHEN ($field) REGEXP '^-?[0-9]{1,18}$' THEN CAST(($field) AS SIGNED) END";
    }

    private static function invoiceReference(string $field): string
    {
        return "CASE WHEN LENGTH($field) BETWEEN 1 AND 200 AND ($field) NOT IN ('none','0')
            AND ($field) REGEXP '^[A-Za-z0-9_-]+$'
            THEN (SELECT i.id_invoice FROM invoice i WHERE i.id_invoice = CONVERT(($field) USING utf8mb4) COLLATE utf8mb4_unicode_ci
                AND BINARY i.id_invoice = BINARY ($field) LIMIT 1) END";
    }

    private static function invoiceOwner(string $reference): string
    {
        return "(SELECT i.id_user FROM invoice i WHERE i.id_invoice = ($reference) AND BINARY i.id_invoice = BINARY ($reference) LIMIT 1)";
    }

    private static function operationInvoice(string $row): string
    {
        return 'COALESCE(' . self::json("$row.value", 'invoice_id') . ', ' . self::json("$row.value", 'ledger_invoice') . ', '
            . self::json("$row.output", 'invoice_id') . ", CASE WHEN $row.type = 'admin_subscription_status' THEN $row.value END)";
    }
}
