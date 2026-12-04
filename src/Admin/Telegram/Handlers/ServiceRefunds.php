<?php

namespace Faoxima\Admin\Telegram\Handlers;

use PDO;
use Throwable;

/**
 * Handler stage. Inherited by value: $ManagePanel, $adminAction, $adminExecution, $backadmin, $callback_query_id, $dataget, $from_id, $keyboardadmin, $message_id, $otherreport, $pdo, $setting, $text, $textbotlang, $user.
 * Inherited or exported by reference: none.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ServiceRefunds
{
    public static function handle(
        $ManagePanel,
        $adminAction,
        $adminExecution,
        $backadmin,
        $callback_query_id,
        $dataget,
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

        switch ($adminAction) {
        case 4:
            SubscriptionRefundReview::legacyNational($pdo, $ManagePanel, $dataget[1], 'auto', $from_id,
                $callback_query_id, $message_id, '', $user, $backadmin, $setting, $otherreport);
            break;
        }

        return true;
    }
}
