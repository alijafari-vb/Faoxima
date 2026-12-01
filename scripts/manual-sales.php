<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? null) !== 'install') {
    fwrite(STDERR, "Usage: php scripts/manual-sales.php install\n");
    exit(2);
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);

chdir(dirname(__DIR__));
require_once 'src/bootstrap.php';
require 'config.php';

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('database_unavailable');
    }
    ManualSales::install($pdo);
    if (!ManualSales::available($pdo)) {
        throw new RuntimeException('schema_unavailable');
    }
    echo "MANUAL SALES READY\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Manual sales setup failed (' . $error::class . ' ' . $error->getCode() . ").\n");
    exit(1);
}
