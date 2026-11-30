<?php
// Production install footprint: Composer packages and vendor size on disk.
// Usage: php sizes.php /app/vendor
declare(strict_types=1);

$vendor = rtrim($argv[1] ?? '/app/vendor', '/');
$out = ['packages' => 0, 'package_versions' => [], 'vendor_bytes' => 0, 'vendor_php_files' => 0, 'vendor_files' => 0];

if (is_dir($vendor)) {
    $installed = json_decode((string) file_get_contents($vendor . '/composer/installed.json'), true);
    $list = $installed['packages'] ?? $installed;
    $dev = $installed['dev-package-names'] ?? [];
    foreach ($list as $p) {
        if (in_array($p['name'], $dev, true)) {
            continue;
        }
        $out['package_versions'][$p['name']] = $p['version'];
    }
    ksort($out['package_versions']);
    $out['packages'] = count($out['package_versions']);

    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($vendor, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isLink() || !$f->isFile()) {
            continue;
        }
        $out['vendor_files']++;
        $out['vendor_bytes'] += $f->getSize();
        if ($f->getExtension() === 'php') {
            $out['vendor_php_files']++;
        }
    }
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
