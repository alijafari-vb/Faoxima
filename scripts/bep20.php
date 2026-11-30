<?php

declare(strict_types=1);

use Faoxima\Payments\Crypto\Bep20;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? '') !== 'install') {
    fwrite(STDERR, "Usage: php scripts/bep20.php install\n");
    exit(2);
}
chdir(dirname(__DIR__));
require_once 'src/bootstrap.php';
require 'config.php';

try {
    Bep20::install($pdo);
    echo "BEP20 SCHEMA READY\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'BEP20 setup failed (' . $error::class . ' ' . $error->getCode() . ").\n");
    exit(1);
}
