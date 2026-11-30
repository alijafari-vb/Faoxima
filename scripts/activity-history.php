<?php

declare(strict_types=1);

use Faoxima\Admin\Activity\ActivitySchema;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$action = $argv[1] ?? '';
if (!in_array($action, ['install', 'upgrade', 'stop'], true)) {
    fwrite(STDERR, "Usage: php scripts/activity-history.php install|upgrade|stop\n");
    exit(2);
}

chdir(dirname(__DIR__));
require_once 'src/bootstrap.php';
require 'config.php';

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Faoxima database is unavailable.');
    }
    if ($action === 'stop') {
        ActivitySchema::stop($pdo);
        echo "Activity recording stopped. Existing activity is retained.\n";
        exit;
    }
    foreach (ActivitySchema::install($pdo, $action === 'install') as $source => $count) {
        printf("%s: %d legacy rows added\n", $source, $count);
    }
    echo "ACTIVITY READY\n";
} catch (Throwable $error) {
    if ($error instanceof PDOException && in_array((int) ($error->errorInfo[1] ?? 0), [1142, 1227, 1419], true)) {
        fwrite(STDERR, "Database permission denied. The configured account must be allowed to create triggers.\n");
    }
    fwrite(STDERR, 'Activity setup failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
