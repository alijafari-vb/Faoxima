<?php

declare(strict_types=1);

namespace Faoxima\Cashback;

use Faoxima\Core\Database\Db;
use PDO;

final class RenewalReward
{
    public static function amount(PDO $pdo, array $user, float $basePrice, int $payable, ?string $order = null): int
    {
        if ($payable <= 0 || $basePrice <= 0) {
            return 0;
        }
        $agent = (string) ($user['agent'] ?? 'f');
        $key = $agent === 'f' ? 'chashbackextend' : 'chashbackextend_agent';
        $setting = Db::select('shopSetting', '*', 'Namevalue', $key, 'select');
        $value = (string) ($setting['value'] ?? '');
        $roleRates = $agent === 'f' ? [] : json_decode($value, true);
        $rate = $agent === 'f' ? (int) $value : (int) ($roleRates[$agent] ?? 0);
        if ($rate <= 0 || !Eligibility::shopCashbackEligible(
            $pdo, 'chashbackextend', $user['register'] ?? null, 'getextenduser', $user['id'] ?? null, $order
        )) {
            return 0;
        }
        return min($payable, (int) round($basePrice * min($rate, 100) / 100));
    }
}
