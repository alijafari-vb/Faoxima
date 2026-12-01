<?php

declare(strict_types=1);

use Faoxima\Payments\Crypto\ManualCrypto;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$action = $argv[1] ?? '';
if (!in_array($action, ['install', 'check-retired'], true)) {
    fwrite(STDERR, "Usage: php scripts/crypto-hash.php install|check-retired\n");
    exit(2);
}
$root = getenv('FAOXIMA_CRYPTO_APP_ROOT') ?: dirname(__DIR__);
if (!chdir($root)) {
    exit(2);
}
require_once 'src/bootstrap.php';
require 'config.php';

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('pdo_unavailable');
    }
    if ($action === 'check-retired') {
        $enabled = $pdo->query("SELECT ValuePay FROM PaySetting WHERE NamePay='bep20_auto' LIMIT 1")->fetchColumn();
        $open = $pdo->query("SELECT COUNT(*) FROM Payment_report WHERE Payment_Method='bep20 auto'
            AND (payment_Status IN ('Unpaid','AwaitingHash','processing','reconciling','manual_review')
                OR (payment_Status='paid' AND COALESCE(direct_payment_done,0)=0))")->fetchColumn();
        if ($enabled === '1' || (int) $open > 0) {
            fwrite(STDERR, 'Pause automatic BEP20 issuance and resolve its open payments before upgrading.' . PHP_EOL);
            exit(3);
        }
        echo "BEFORE UPGRADE CHECK OK\n";
        exit;
    }
    if (!ManualCrypto::crypto_has_mode_column($pdo)) {
        try {
            $pdo->exec('ALTER TABLE Payment_report ADD COLUMN crypto_verification_mode VARCHAR(10) NULL');
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1060 || !ManualCrypto::crypto_has_mode_column($pdo)) {
                throw $error;
            }
        }
    }
    echo "CRYPTO HASH SCHEMA READY\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Crypto hash upgrade failed (' . $error::class . ' ' . $error->getCode() . ").\n");
    exit(1);
}
