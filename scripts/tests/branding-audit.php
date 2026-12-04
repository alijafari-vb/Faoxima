<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
chdir($root);
$failures = [];
$files = [];
exec('git ls-files -z | xargs -0 -r -n 1 printf "%s\n"', $files, $status);
if ($status !== 0 || !$files) {
    throw new RuntimeException('Cannot enumerate tracked files');
}
$removed = [
    'panel/logo/faoxima.jpg',
    'installer/assets/img/faoxima.jpg',
    'app/assets/branding/default_logo.jpg',
    'images.jpeg',
    'logogit.png',
];
foreach ($removed as $path) {
    if (is_file($path)) $failures[] = "Legacy artwork still exists: $path";
}
$visible = [];
$internal = [];
foreach ($files as $path) {
    if (str_starts_with($path, 'vendor/') ||
        str_starts_with($path, 'scripts/tests/') ||
        str_starts_with($path, 'docs/') ||
        str_starts_with($path, '.git') ||
        $path === 'LICENSE' ||
        !preg_match('/\.(?:php|js|css|json|html|sh|yml|ini|md)$/i', $path)) continue;
    $contents = file_get_contents($path);
    if ($contents === false) {
        $failures[] = "Unreadable: $path";
        continue;
    }
    if (!preg_match('/(?:faoxima|foxima|faxima|فاکسیما)/iu', $contents)) {
        // Image references can be independent of brand text.
    } else {
        $internal[] = $path;
    }
    foreach (explode("\n", $contents) as $i => $line) {
        if (preg_match('~(?:logo/faoxima[.]jpg|assets/img/faoxima[.]jpg|images[.]jpeg|logogit[.]png)~i', $line) &&
            $path !== 'scripts/upgrade-branding.sh') {
            $failures[] = "Removed artwork referenced: $path:" . ($i+1);
        }
        // Report candidate display names and upstream promotional links separately
        // from namespaces, environment variables, and migration compatibility keys.
        if (preg_match('~فاکسیما|Mmd-Amir/Faoxima|t[.]me/faoxima|["\x27]faoxima["\x27]|Faoxima (?:Bot|Installer|Panel)~iu', $line) &&
            !preg_match('~(?:legacyBrand|oldBrand|preg_replace|preg_match|upgrade-branding[.]sh)~i', $line)) {
            $visible[] = "$path:" . ($i+1) . ' ' . substr(trim($line), 0, 230);
        }
    }
}
foreach (['panel/login.php','panel/header.php','installer/index.php'] as $path) {
    $text = file_get_contents($path);
    if (preg_match('~فاکسیما|t[.]me/faoxima|Mmd-Amir/Faoxima|fxAdBanner|fxAdModalHost~iu', $text)) {
        $failures[] = "Branding regression: $path";
    }
}
exec('bash -n scripts/upgrade-branding.sh', $out, $syntax);
if ($syntax !== 0) $failures[] = 'Upgrade script shell syntax failed';
echo 'Files with legacy technical identifiers: ' . count($internal) . PHP_EOL;
echo 'Potential display/configuration references (review separately): ' . count($visible) . PHP_EOL;
foreach ($visible as $line) echo $line . PHP_EOL;
if ($failures) throw new RuntimeException(implode(PHP_EOL, $failures));
echo "BRANDING_ARTWORK_AND_UPGRADE_SYNTAX_OK\n";
