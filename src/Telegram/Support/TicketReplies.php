<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Support;

use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class TicketReplies
{
    public static function record(PDO $pdo, string $tracking, string $owner, string $body, int $replyTo = 0): string
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($tracking, $owner, $body, $replyTo): string {
            $root = $pdo->prepare('SELECT iduser, idsupport, name_departman FROM support_message
                WHERE Tracking = ? ORDER BY id LIMIT 1 FOR UPDATE');
            $root->execute([$tracking]);
            $ticket = $root->fetch(PDO::FETCH_ASSOC);
            if (!$ticket || (string) $ticket['iduser'] !== $owner) {
                return 'missing';
            }
            $status = $pdo->prepare('SELECT status FROM support_message WHERE Tracking = ? ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $status->execute([$tracking]);
            if ($status->fetchColumn() === 'close') {
                return 'closed';
            }
            if ($replyTo > 0) {
                $check = $pdo->prepare('SELECT 1 FROM support_message WHERE id = ? AND Tracking = ?');
                $check->execute([$replyTo, $tracking]);
                if ($check->fetchColumn() === false) {
                    $replyTo = 0;
                }
            }
            if ($replyTo > 0) {
                $insert = $pdo->prepare("INSERT INTO support_message (Tracking,idsupport,iduser,name_departman,text,result,time,status,reply_to_id)
                    VALUES (?,?,?,?,?,'user',?,'Customerresponse',?)");
                $insert->execute([$tracking, $ticket['idsupport'], $owner, $ticket['name_departman'], $body, date('Y/m/d H:i:s'), $replyTo]);
            } else {
                $insert = $pdo->prepare("INSERT INTO support_message (Tracking,idsupport,iduser,name_departman,text,result,time,status)
                    VALUES (?,?,?,?,?,'user',?,'Customerresponse')");
                $insert->execute([$tracking, $ticket['idsupport'], $owner, $ticket['name_departman'], $body, date('Y/m/d H:i:s')]);
            }
            $pdo->prepare("UPDATE support_message SET status = 'Customerresponse' WHERE Tracking = ?")->execute([$tracking]);
            return 'recorded';
        });
    }
}
