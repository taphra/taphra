<?php
// Turns the raw files of one run into results.json and results.md.
// Usage: php report.php <run dir>    (the folder holding raw/)
// Every number in the report is computed here from raw/, nothing is typed in.
declare(strict_types=1);

$dir = rtrim($argv[1] ?? '', '/');
if ($dir === '' || !is_dir("$dir/raw")) {
    fwrite(STDERR, "usage: php report.php <run dir with raw/>\n");
    exit(2);
}

const NAMES = [
    'plain'        => 'Plain PHP',
    'taphra'       => 'Taphra',
    'taphra-pconn' => 'Taphra, persistent DB handle',
    'laravel'      => 'Laravel',
    'symfony'      => 'Symfony',
    'slim'         => 'Slim',
    'codeigniter'  => 'CodeIgniter',
    'codeigniter-runtime-cache' => 'CodeIgniter, config cache filled at run time',
    'plain-worker'       => 'Plain PHP, worker mode',
    'taphra-worker'      => 'Taphra, worker mode',
    'laravel-worker'     => 'Laravel, worker mode (Octane)',
    'symfony-worker'     => 'Symfony, worker mode',
    'codeigniter-worker' => 'CodeIgniter, worker mode',
];
const MAIN_PACKAGE = [
    'taphra'       => 'taphra/taphra',
    'taphra-pconn' => 'taphra/taphra',
    'laravel'      => 'laravel/framework',
    'symfony'      => 'symfony/framework-bundle',
    'slim'         => 'slim/slim',
    'codeigniter'  => 'codeigniter4/framework',
    'codeigniter-runtime-cache' => 'codeigniter4/framework',
    'taphra-worker'      => 'taphra/taphra',
    'laravel-worker'     => 'laravel/framework',
    'symfony-worker'     => 'symfony/framework-bundle',
    'codeigniter-worker' => 'codeigniter4/framework',
];
const SCENARIO_TITLES = [
    'hello' => 'Plain-text hello',
    'json'  => 'JSON with a route parameter',
    'db'    => 'One SQLite row as JSON',
    'html'  => 'HTML page, layout and 20 escaped items',
];

function median(array $v): ?float
{
    $v = array_values(array_filter($v, static fn($x) => $x !== null));
    if ($v === []) {
        return null;
    }
    sort($v);
    $n = count($v);
    return $n % 2 ? (float) $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
}

function jsonl(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $out = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $d = json_decode($line, true);
        if (is_array($d)) {
            $out[] = $d;
        }
    }
    return $out;
}

function fmt(?float $v, int $dec = 0): string
{
    return $v === null ? 'n/a' : number_format($v, $dec, '.', ',');
}

$env = json_decode((string) file_get_contents("$dir/raw/environment.json"), true) ?? [];
$settings = $env['settings'] ?? [];
$order = preg_split('/\s+/', trim($settings['frameworks'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
// Extra rows kept in raw/ (for example a variant measured separately) go last.
foreach (glob("$dir/raw/*", GLOB_ONLYDIR) ?: [] as $extra) {
    if (!in_array(basename($extra), $order, true)) {
        $order[] = basename($extra);
    }
}
$scenarios = preg_split('/\s+/', trim($settings['scenarios'] ?? 'hello json db html'), -1, PREG_SPLIT_NO_EMPTY);

$results = [
    'run_id'      => $env['run_id'] ?? basename($dir),
    'label'       => $env['label'] ?? '',
    'environment' => $env,
    'loadavg_end' => trim((string) @file_get_contents("$dir/raw/loadavg-end.txt")),
    'frameworks'  => [],
];

foreach ($order as $fw) {
    $fdir = "$dir/raw/$fw";
    if (!is_dir($fdir)) {
        continue;
    }
    $sizes = json_decode((string) @file_get_contents("$fdir/sizes.json"), true) ?? [];
    $version = isset(MAIN_PACKAGE[$fw]) ? ($sizes['package_versions'][MAIN_PACKAGE[$fw]] ?? null) : null;
    if (str_starts_with($fw, 'taphra')) {
        // Built from a checkout, not a release: name the commit, not a version.
        $version = 'commit ' . substr($env['taphra_commit'] ?? 'unknown', 0, 7) . (!empty($env['taphra_dirty']) ? ' with local changes' : '');
    }
    $verify = jsonl("$fdir/verify.jsonl");
    $entry = [
        'name'        => NAMES[$fw] ?? $fw,
        'version'     => $version,
        'verified'    => $verify !== [] && !in_array(false, array_column($verify, 'ok'), true),
        // Written by hand after a run, outside raw/: how a row was produced.
        'notes'       => trim((string) @file_get_contents("$dir/notes/$fw.txt")),
        'footprint'   => [
            'composer_packages' => $sizes['packages'] ?? 0,
            'vendor_bytes'      => $sizes['vendor_bytes'] ?? 0,
            'vendor_php_files'  => $sizes['vendor_php_files'] ?? 0,
            'package_versions'  => $sizes['package_versions'] ?? [],
        ],
        'scenarios'   => [],
    ];
    foreach ($scenarios as $sc) {
        $runs = [];
        foreach (glob("$fdir/$sc.run*.json") ?: [] as $file) {
            $r = json_decode((string) file_get_contents($file), true);
            if (!is_array($r) || !isset($r['wrk'])) {
                continue;
            }
            $w = $r['wrk'];
            $secs = $w['duration_us'] / 1e6;
            $errors = array_sum($w['errors']);
            $runs[] = [
                'file'                  => basename($file),
                'requests'              => $w['requests'],
                'rps'                   => $secs > 0 ? $w['requests'] / $secs : null,
                'latency_p50_ms'        => $w['latency_us']['p50'] / 1000,
                'latency_p99_ms'        => $w['latency_us']['p99'] / 1000,
                'latency_mean_ms'       => $w['latency_us']['mean'] / 1000,
                'errors'                => $errors,
                'error_detail'          => $w['errors'],
                'bytes_per_response'    => $w['requests'] > 0 ? $w['bytes'] / $w['requests'] : null,
                'server_cpu_ms_per_req' => $w['requests'] > 0 ? $r['server_cpu_usec'] / $w['requests'] / 1000 : null,
                'loadavg'               => $r['loadavg'] ?? null,
            ];
        }
        $probe = array_values(array_filter(jsonl("$fdir/probe-$sc.jsonl"), static fn($p) => ($p['status'] ?? 0) === 200));
        $rps = array_column($runs, 'rps');
        $entry['scenarios'][$sc] = [
            'runs'                  => $runs,
            'rps_median'            => median($rps),
            'rps_min'               => $rps ? min($rps) : null,
            'rps_max'               => $rps ? max($rps) : null,
            'latency_p50_ms'        => median(array_column($runs, 'latency_p50_ms')),
            'latency_p99_ms'        => median(array_column($runs, 'latency_p99_ms')),
            'server_cpu_ms_per_req' => median(array_column($runs, 'server_cpu_ms_per_req')),
            'bytes_per_response'    => median(array_column($runs, 'bytes_per_response')),
            'errors'                => array_sum(array_column($runs, 'errors')),
            'peak_memory_bytes'     => median(array_column($probe, 'peak_bytes')),
            'included_files'        => median(array_column($probe, 'files')),
            'probe_requests'        => count($probe),
            'probe_opcache_on'      => $probe !== [] && !in_array(false, array_column($probe, 'opcache_enabled'), true),
            'probe_jit_on'          => in_array(true, array_column($probe, 'jit_enabled'), true),
        ];
    }
    $results['frameworks'][$fw] = $entry;
}

file_put_contents("$dir/results.json", json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

// ── Markdown ────────────────────────────────────────────────────────────────

$fws = $results['frameworks'];
// "Name version, variant": the version goes after the name, before a variant.
$label = function (string $fw) use ($fws): string {
    [$base, $variant] = array_pad(explode(', ', $fws[$fw]['name'], 2), 2, null);
    $v = $fws[$fw]['version'];
    $v = $v ? (str_starts_with($v, 'commit') ? ' (' . $v . ')' : ' ' . ltrim($v, 'v')) : '';
    return $base . $v . ($variant !== null ? ', ' . $variant : '');
};
$md = [];
$md[] = '# Benchmark results: ' . $results['run_id'] . ($results['label'] !== '' ? ' (' . $results['label'] . ')' : '');
$md[] = '';
$md[] = sprintf(
    'PHP %s, nginx %s, wrk %s. %s, %d CPUs, %.1f GB RAM, kernel %s, Docker %s.',
    $env['php'] ?? '?', $env['nginx'] ?? '?', $env['wrk'] ?? '?', $env['cpu_model'] ?? '?', $env['cpus'] ?? 0,
    ($env['mem_total_kb'] ?? 0) / 1048576, $env['kernel'] ?? '?', $env['docker'] ?? '?'
);
$md[] = '';
$md[] = sprintf(
    'App container on CPUs %s%s, wrk on CPUs %s (%d threads, %d connections). %d php-fpm workers (static). '
    . '%d runs of %d s per scenario after a %d s warm-up; each value in the tables is the median over the runs. '
    . 'Load average at start %s, at end %s. Taphra package from %s, commit %s%s (composer.json version %s, console version %s, '
    . 'content sha256 %s), skeleton from commit %s%s.',
    $settings['server_cpus'] ?? '?', ($settings['cpu_limit'] ?? '') !== '' ? ' capped at ' . $settings['cpu_limit'] . ' CPUs' : '',
    $settings['client_cpus'] ?? '?', $settings['threads'] ?? 0, $settings['connections'] ?? 0, $settings['fpm_workers'] ?? 0,
    $settings['runs'] ?? 0, $settings['duration_s'] ?? 0, $settings['warmup_s'] ?? 0,
    $env['loadavg_start'] ?? '?', $results['loadavg_end'] ?: '?',
    $env['taphra_src'] ?? '?', substr($env['taphra_commit'] ?? '?', 0, 12), !empty($env['taphra_dirty']) ? ' with uncommitted changes' : '',
    $env['taphra_composer_version'] ?? '?', $env['taphra_console_version'] ?? '?', substr($env['taphra_src_sha256'] ?? '?', 0, 16),
    substr($env['taphra_skeleton_commit'] ?? '?', 0, 12), !empty($env['taphra_skeleton_dirty']) ? ' with uncommitted changes' : ''
);
$md[] = '';
$md[] = '## Requests per second';
$md[] = '';
$md[] = '| Framework | ' . implode(' | ', array_map(fn($s) => SCENARIO_TITLES[$s] ?? $s, $scenarios)) . ' |';
$md[] = '|---|' . str_repeat('---:|', count($scenarios));
foreach ($fws as $fw => $e) {
    $cells = array_map(fn($s) => ($e['scenarios'][$s]['runs'] ?? []) === [] ? 'not measured' : fmt($e['scenarios'][$s]['rps_median']), $scenarios);
    $md[] = '| ' . $label($fw) . ' | ' . implode(' | ', $cells) . ' |';
}
$md[] = '';

foreach ($scenarios as $sc) {
    $md[] = '## ' . (SCENARIO_TITLES[$sc] ?? $sc);
    $md[] = '';
    $md[] = '| Framework | req/s | lowest to highest run | p50 ms | p99 ms | app CPU ms per request | bytes per response | errors |';
    $md[] = '|---|---:|---:|---:|---:|---:|---:|---:|';
    $rows = $fws;
    uasort($rows, fn($a, $b) => ($b['scenarios'][$sc]['rps_median'] ?? 0) <=> ($a['scenarios'][$sc]['rps_median'] ?? 0));
    foreach ($rows as $fw => $e) {
        $s = $e['scenarios'][$sc] ?? [];
        if (($s['runs'] ?? []) === []) {
            continue;
        }
        $md[] = sprintf(
            '| %s | %s | %s to %s | %s | %s | %s | %s | %d |',
            $label($fw), fmt($s['rps_median'] ?? null), fmt($s['rps_min'] ?? null), fmt($s['rps_max'] ?? null),
            fmt($s['latency_p50_ms'] ?? null, 2), fmt($s['latency_p99_ms'] ?? null, 2),
            fmt($s['server_cpu_ms_per_req'] ?? null, 3), fmt($s['bytes_per_response'] ?? null), $s['errors'] ?? 0
        );
    }
    $md[] = '';
}

$md[] = '## Footprint';
$md[] = '';
$md[] = 'Peak memory is `memory_get_peak_usage()` at the end of the request; included files is `count(get_included_files())`. '
    . 'Both come from a separate pass (' . ($settings['probe_requests'] ?? '?') . ' requests per scenario, median), not from the timed runs.';
$md[] = '';
$md[] = '| Framework | Composer packages | vendor size | vendor PHP files | included files ' . implode(' / ', $scenarios) . ' | peak memory KB ' . implode(' / ', $scenarios) . ' |';
$md[] = '|---|---:|---:|---:|---:|---:|';
foreach ($fws as $fw => $e) {
    $f = $e['footprint'];
    $md[] = sprintf(
        '| %s | %d | %s MB | %s | %s | %s |',
        $label($fw), $f['composer_packages'], fmt($f['vendor_bytes'] / 1048576, 1), fmt((float) $f['vendor_php_files']),
        implode(' / ', array_map(fn($s) => fmt($e['scenarios'][$s]['included_files'] ?? null), $scenarios)),
        implode(' / ', array_map(fn($s) => fmt(isset($e['scenarios'][$s]['peak_memory_bytes']) ? $e['scenarios'][$s]['peak_memory_bytes'] / 1024 : null), $scenarios))
    );
}
$md[] = '';
$notes = array_filter(array_map(fn($e) => $e['notes'] !== '' ? '- ' . $e['name'] . ': ' . str_replace("\n", ' ', $e['notes']) : null, $fws));
if ($notes) {
    $md[] = '## Notes';
    $md[] = '';
    array_push($md, ...array_values($notes));
    $md[] = '';
}
file_put_contents("$dir/results.md", implode("\n", $md));
echo "wrote $dir/results.json and $dir/results.md\n";
