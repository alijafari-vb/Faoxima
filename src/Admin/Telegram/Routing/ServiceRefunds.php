<?php

namespace Faoxima\Admin\Telegram\Routing;

/**
 * Handler stage. Inherited by value: $ManagePanel, $adminExecution, $adminrulecheck, $backadmin, $callback_query_id, $datain, $from_id, $keyboardadmin, $message_id, $otherreport, $pdo, $setting, $text, $textbotlang, $user.
 * Inherited or exported by reference: $adminAction, $adminRouteMatched, $dataget.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ServiceRefunds
{
    public static function handle(
        $ManagePanel,
        &$adminAction,
        $adminExecution,
        &$adminRouteMatched,
        $adminrulecheck,
        $backadmin,
        $callback_query_id,
        &$dataget,
        $datain,
        $from_id,
        $keyboardadmin,
        $message_id,
        $otherreport,
        $pdo,
        $setting,
        $text,
        $textbotlang,
        $user
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        $adminAction = null;
        if ($adminRouteMatched) {
            return true;
        }

        if (($adminrulecheck['rule'] ?? '') !== 'administrator') {
            return true;
        }
        $data = (string) $datain;
        $step = (string) ($user['step'] ?? '');
        if (preg_match('/^subrf:(auto|manual|reject|confirm|confirm_auto|confirm_manual|show):([1-9][0-9]{0,9})(?::([0-9]{1,10}))?$/D', $data, $dataget)
            || preg_match('/^(mafurefauto|mafurefmanu|remoceserviceadmin|remoceserviceadminmanual|rejectremoceserviceadmin)-([A-Za-z0-9_-]+)$/D', $data, $dataget)
            || ($data === '' && in_array($step, ['subrf_amount', 'subrf_reject', 'mafurefamount'], true))) {
            $adminRouteMatched = true;
            return \Faoxima\Admin\Telegram\Handlers\SubscriptionRefundReview::handle(
                $pdo, $ManagePanel, $from_id, $message_id, $callback_query_id, $data, (string) $text, $user, $dataget, $backadmin, $setting, $otherreport
            );
        }
        if (preg_match('/^nmrefokdef_([A-Za-z0-9_-]+)$/D', $data, $dataget)) {
            $adminAction = 4;
        }

        if (!isset($adminAction)) {
            return true;
        }
        $adminRouteMatched = true;

        return \Faoxima\Admin\Telegram\Handlers\ServiceRefunds::handle(
            ManagePanel: $ManagePanel ?? null,
            adminAction: $adminAction ?? null,
            adminExecution: $adminExecution ?? null,
            backadmin: $backadmin ?? null,
            callback_query_id: $callback_query_id ?? null,
            dataget: $dataget ?? null,
            from_id: $from_id ?? null,
            keyboardadmin: $keyboardadmin ?? null,
            message_id: $message_id ?? null,
            otherreport: $otherreport ?? null,
            pdo: $pdo ?? null,
            setting: $setting ?? null,
            text: $text ?? null,
            textbotlang: $textbotlang ?? null,
            user: $user ?? null
        );
    }
}
