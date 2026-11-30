<?php
// Measurement pass only: loaded with auto_prepend_file when BENCH_PROBE=1.
// The inner shutdown function is registered during shutdown, so it runs
// after every shutdown function the framework registered.
register_shutdown_function(static function (): void {
    register_shutdown_function(static function (): void {
        // Read memory and files first, so the probe's own work is not counted.
        $peak = memory_get_peak_usage();
        $peakReal = memory_get_peak_usage(true);
        $files = count(get_included_files()) - 1; // minus this probe file
        $op = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        $line = json_encode([
            'uri'             => $_SERVER['REQUEST_URI'] ?? '',
            'status'          => http_response_code(),
            'peak_bytes'      => $peak,
            'peak_real_bytes' => $peakReal,
            'files'           => $files,
            // Proof that OPcache served the request and JIT was off.
            'opcache_enabled' => is_array($op) && !empty($op['opcache_enabled']),
            'opcache_scripts' => is_array($op) ? ($op['opcache_statistics']['num_cached_scripts'] ?? null) : null,
            'jit_enabled'     => is_array($op) && !empty($op['jit']['enabled']),
        ]) . "\n";
        file_put_contents('/var/log/bench-probe/probe.log', $line, FILE_APPEND | LOCK_EX);
        // The included files of the latest request to each path, so the raw
        // output shows what a request loads (for example a compiled config).
        $list = array_values(array_filter(get_included_files(), static fn(string $f): bool => $f !== __FILE__));
        $name = trim((string) preg_replace('/[^a-z0-9]+/i', '-', (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)), '-');
        file_put_contents('/var/log/bench-probe/files-' . ($name ?: 'root') . '.txt', implode("\n", $list) . "\n", LOCK_EX);
    });
});
