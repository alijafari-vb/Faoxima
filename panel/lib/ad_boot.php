<?php
\Faoxima\Admin\Web\Support\PanelAccess::protect(
    ($pdo ?? null) instanceof PDO ? $pdo : null,
    strtolower(basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''))),
    $adminnumber ?? null
);
