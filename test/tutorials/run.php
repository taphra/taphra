<?php
/**
 * Runs a tutorial from docs/tutorials/ step by step and checks its output.
 *
 *   php test/tutorials/run.php docs/tutorials/01-hello-world.md WORK_DIR [--fake-anthropic=PORT]
 *
 * Every fenced code block in the tutorial must follow a marker line, an HTML
 * comment the rendered page does not show:
 *
 *   <!-- test: run -->             a shell block: each command runs in order
 *   <!-- test: output -->          the output of the commands of the run block
 *                                  before it; "..." in a line matches any text,
 *                                  a line that is only "..." any number of lines
 *   <!-- test: output contains --> each line of the block appears, in order
 *   <!-- test: write PATH -->      the block is written to PATH (in the app)
 *   <!-- test: show LANG -->       not run; checked as LANG (json, yaml, php) or,
 *                                  without LANG, only shown
 *
 * Commands run with bash in the current folder (`cd` changes it; `export
 * NAME=value` sets a variable for the commands after it). Three are
 * handled specially:
 *   - `composer create-project taphra/<template> <dir>` installs the template
 *     and this checkout of the framework from path repositories (version
 *     1.0.0), as Packagist will serve them;
 *   - `php taphra serve [--port=N]` starts in the background; the next
 *     command runs once the port answers;
 *   - a command ending in `&` is not supported.
 *
 * --fake-anthropic=PORT starts test/templates/fake-anthropic.php on PORT
 * and, each time the tutorial writes app/Config/ai.yml, points its anthropic
 * provider there (base_url). Nothing else in the tutorial changes.
 */

[$self, $doc, $work] = $argv + [null, null, null];
if ($doc === null || $work === null) {
    fwrite(STDERR, "usage: php run.php TUTORIAL.md WORK_DIR [--fake-anthropic=PORT]\n");
    exit(2);
}
$fakePort = null;
foreach (array_slice($argv, 3) as $arg) {
    if (preg_match('/^--fake-anthropic=(\d+)$/', $arg, $m)) {
        $fakePort = (int) $m[1];
    }
}

$root = dirname(__DIR__, 2);
$doc  = realpath($doc) ?: $doc;
if (!is_dir($work)) {
    mkdir($work, 0775, true);
}
$work = realpath($work);

$cwd        = $work;
$background = [];
$lastOutput = null;
$failures   = 0;
$steps      = 0;

register_shutdown_function(static function () use (&$background): void {
    foreach ($background as $proc) {
        $status = proc_get_status($proc);
        if ($status['running']) {
            // php taphra serve runs php -S as a child: stop the whole group.
            posix_kill(-$status["pid"], 15);
            posix_kill($status["pid"], 15);
        }
        proc_close($proc);
    }
});

function say(string $line): void
{
    echo $line, "\n";
}

function check(bool $ok, string $what, string $detail = ''): void
{
    global $failures;
    say(($ok ? '  ok   ' : '  FAIL ') . $what);
    if (!$ok) {
        $failures++;
        if ($detail !== '') {
            say(preg_replace('/^/m', '       ', rtrim($detail)));
        }
    }
}

function waitForPort(int $port): bool
{
    for ($i = 0; $i < 100; $i++) {
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($sock) {
            fclose($sock);
            return true;
        }
        usleep(100000);
    }
    return false;
}

/** Start a command in the background, in its own process group. */
function startBackground(string $command, string $dir, string $log): void
{
    global $background;
    $proc = proc_open(['setsid', 'bash', '-c', $command], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $dir, childEnv());
    $background[] = $proc;
}

/** Variables the tutorial exported (`export NAME=value`). */
$exported = [];

/** The environment of the tutorial's commands: this one without a mode, plus what it exported. */
function childEnv(): array
{
    global $exported;
    $env = getenv();
    unset($env['APP_ENV'], $env['IS_PRODUCTION']);
    return array_merge($env, $exported);
}

/** Run one shell command and return its output (stdout, then stderr). */
function runCommand(string $command, string $dir): array
{
    $proc = proc_open(['bash', '-c', $command], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, childEnv());
    $out  = stream_get_contents($pipes[1]);
    $err  = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return [$out . $err, $code];
}

/** Does $actual match $expected ("..." wildcards)? */
function matchesOutput(string $expected, string $actual): bool
{
    $pattern = [];
    foreach (explode("\n", rtrim($expected)) as $line) {
        $line = rtrim($line);
        if ($line === '...') {
            $pattern[] = '(?:.*\n)*?';
            continue;
        }
        $parts     = array_map(fn($p) => preg_quote($p, '~'), explode('...', $line));
        $pattern[] = implode('.*?', $parts) . '\n';
    }
    $actual = implode("\n", array_map('rtrim', explode("\n", rtrim($actual)))) . "\n";
    return preg_match('~\A' . implode('', $pattern) . '\z~', $actual) === 1;
}

function containsInOrder(string $expected, string $actual): bool
{
    $pos = 0;
    foreach (explode("\n", rtrim($expected)) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $found = strpos($actual, $line, $pos);
        if ($found === false) {
            return false;
        }
        $pos = $found + strlen($line);
    }
    return true;
}

/** Logical lines of a shell block: comments dropped, "\" continuations joined. */
function commands(string $block): array
{
    $out = [];
    $buf = '';
    foreach (explode("\n", $block) as $line) {
        if ($buf === '' && (trim($line) === '' || str_starts_with(ltrim($line), '#'))) {
            continue;
        }
        if (str_ends_with(rtrim($line), '\\')) {
            $buf .= substr(rtrim($line), 0, -1) . ' ';
            continue;
        }
        $out[] = trim($buf . $line);
        $buf   = '';
    }
    return $out;
}

function pointAiAtFake(string $file, int $port): void
{
    $yaml = (string) file_get_contents($file);
    $yaml = preg_replace('/^(\s*)base_url: "http:\/\/127\.0\.0\.1:\d+\/v1"\n/m', '', $yaml);
    $yaml = preg_replace('/^(\s*)anthropic:\s*\n/m', "$0$1  base_url: \"http://127.0.0.1:$port/v1\"\n", $yaml, 1);
    file_put_contents($file, $yaml);
}

if ($fakePort !== null) {
    $fakeLog = $work . '/fake-anthropic.log';
    startBackground('exec php -S 127.0.0.1:' . $fakePort . ' ' . escapeshellarg($root . '/test/templates/fake-anthropic.php'), $work, $fakeLog);
    if (!waitForPort($fakePort)) {
        say("the fake Anthropic API did not start on port $fakePort");
        exit(1);
    }
}

// ── Walk the tutorial ────────────────────────────────────────────────────────

$lines  = file($doc, FILE_IGNORE_NEW_LINES);
$marker = null;
say('tutorial: ' . basename($doc));

for ($i = 0, $n = count($lines); $i < $n; $i++) {
    $line = $lines[$i];
    if (preg_match('/^<!-- test: (.+?) -->$/', $line, $m)) {
        $marker = trim($m[1]);
        continue;
    }
    if (!preg_match('/^```(\w*)/', $line, $fence)) {
        continue;
    }
    $lang  = $fence[1];
    $block = [];
    for ($i++; $i < $n && !str_starts_with($lines[$i], '```'); $i++) {
        $block[] = $lines[$i];
    }
    $code = implode("\n", $block) . "\n";
    $at   = 'line ' . ($i - count($block));

    if ($marker === null) {
        check(false, "$at: a $lang block without a <!-- test: ... --> marker");
        continue;
    }
    $directive = $marker;
    $marker    = null;
    $steps++;

    if (preg_match('/^write (\S+)$/', $directive, $m)) {
        $path = $cwd . '/' . $m[1];
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $code);
        check(true, "write {$m[1]}");
        if ($fakePort !== null && str_ends_with($m[1], 'app/Config/ai.yml')) {
            pointAiAtFake($path, $fakePort);
            say("       (proof only: the anthropic provider points at the local fake on port $fakePort)");
        }
        if (str_ends_with($path, '.php')) {
            [$lint, $code] = runCommand('php -l ' . escapeshellarg($path), $cwd);
            check($code === 0, "php -l {$m[1]}", $lint);
        }
        continue;
    }

    if ($directive === 'run') {
        $lastOutput = '';
        foreach (commands($code) as $command) {
            say("  \$ $command");
            if (preg_match('/^cd (\S+)$/', $command, $c)) {
                $target = str_starts_with($c[1], '/') ? $c[1] : $cwd . '/' . $c[1];
                check(is_dir($target), "cd {$c[1]}");
                $cwd = realpath($target) ?: $cwd;
                continue;
            }
            if (preg_match('/^export ([A-Za-z_]\w*)=(.*)$/', $command, $c)) {
                [$value, $exit] = runCommand('printf %s ' . $c[2], $cwd);
                check($exit === 0 && $value !== '', "export {$c[1]}", $value);
                $exported[$c[1]] = $value;
                continue;
            }
            if (preg_match('/^composer create-project (taphra\/([\w-]+)) (\S+)$/', $command, $c)) {
                $repoTpl = json_encode(['type' => 'path', 'url' => "$root/templates/{$c[2]}", 'options' => ['symlink' => false, 'versions' => [$c[1] => '1.0.0']]]);
                $repoFw  = json_encode(['type' => 'path', 'url' => $root, 'options' => ['symlink' => true]]);
                $command = "composer create-project {$c[1]} {$c[3]} --no-interaction --no-progress --add-repository"
                    . ' --repository ' . escapeshellarg($repoTpl) . ' --repository ' . escapeshellarg($repoFw);
            }
            if (preg_match('/^php taphra serve(?: --port=(\d+))?$/', $command, $c)) {
                $port = (int) ($c[1] ?? 8000) ?: 8000;
                startBackground("exec $command", $cwd, $cwd . "/serve-$port.log");
                check(waitForPort($port), "server on port $port");
                continue;
            }
            [$out, $exit] = runCommand($command, $cwd);
            $lastOutput .= $out;
            if ($exit !== 0) {
                check(false, "exit code $exit", $out);
            }
        }
        continue;
    }

    if ($directive === 'output' || $directive === 'output contains') {
        if ($lastOutput === null) {
            check(false, "$at: output block before any run block");
            continue;
        }
        $ok = $directive === 'output' ? matchesOutput($code, $lastOutput) : containsInOrder($code, $lastOutput);
        check($ok, "$at: $directive", "expected:\n" . rtrim($code) . "\ngot:\n" . rtrim($lastOutput));
        continue;
    }

    if (preg_match('/^show(?: (\w+))?$/', $directive, $m)) {
        $as = $m[1] ?? '';
        if ($as === 'json') {
            json_decode($code);
            check(json_last_error() === JSON_ERROR_NONE, "$at: valid JSON", json_last_error_msg());
        } elseif ($as === 'yaml') {
            [$out, $exit] = runCommand('php -r ' . escapeshellarg('require "vendor/autoload.php"; Symfony\Component\Yaml\Yaml::parse(stream_get_contents(STDIN));') . ' <<\'TUTORIAL_YAML\'' . "\n" . $code . "TUTORIAL_YAML", is_file("$cwd/vendor/autoload.php") ? $cwd : $root);
            check($exit === 0, "$at: valid YAML", $out);
        } elseif ($as === 'php') {
            $tmp = tempnam(sys_get_temp_dir(), 'tut');
            file_put_contents($tmp, str_starts_with(ltrim($code), '<?php') ? $code : "<?php\n" . $code);
            [$out, $exit] = runCommand('php -l ' . escapeshellarg($tmp), $cwd);
            unlink($tmp);
            check($exit === 0, "$at: PHP syntax", $out);
        } else {
            check(true, "$at: shown only");
        }
        continue;
    }

    check(false, "$at: unknown marker '$directive'");
}

say(sprintf('%s: %d steps, %s', basename($doc), $steps, $failures === 0 ? 'all passed' : "$failures failed"));
exit($failures === 0 ? 0 : 1);
