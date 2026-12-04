<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Support;

use CURLFile;
use Throwable;

final class SubscriptionQr
{
    public static function send(string $chat, string $link, string $caption, ?array &$delivery = null): bool
    {
        $delivery = null;
        $file = null;
        try {
            $qr = QrAndKeys::createqrcode($link, margin: 100);
            if ($qr === null || ($file = @tmpfile()) === false) {
                return false;
            }
            $png = $qr->getString();
            if (@fwrite($file, $png) !== strlen($png)) {
                return false;
            }
            $photo = new CURLFile(stream_get_meta_data($file)['uri'], 'image/png', 'subscription-qr.png');
            sendphoto($chat, $photo, $caption, $delivery);
            return ($delivery['delivery_status'] ?? null) === 'completed';
        } catch (Throwable $error) {
            error_log('[subscription QR] Delivery failed ' . $error::class);
            return false;
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }
}
