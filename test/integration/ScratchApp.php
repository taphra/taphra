<?php

use Taphra\Console\Commands\ServeCommand;

/**
 * A copy of templates/skeleton in the temp folder, for tests that run the
 * CLI, the app's code or its web server the way a new project would.
 *
 * Its lib/autoload.php stands in for `composer install`: it loads this
 * repository's autoloader and adds the skeleton's own rules, PSR-4 for App\
 * and a classmap of the .class.php files that exist when the copy is made
 * (a classmap is fixed at install time, so a file a generator writes later
 * must be found through PSR-4, as in a real app).
 */
final class ScratchApp
{
    public readonly string $root;

    /** @var array{0: resource, 1: int}|null */
    private ?array $server = null;

    /** @var array<string, string> cookies the server set, sent back on later requests */
    private array $cookies = [];

    public function __construct(string $tag)
    {
        $repo       = dirname(__DIR__, 2);
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'taphra-' . $tag . '-' . bin2hex(random_bytes(4));
        self::copyTree($repo . '/templates/skeleton', $this->root);

        $json = json_decode((string) file_get_contents($this->root . '/composer.json'), true);
        $json['config']['vendor-dir'] = 'lib';
        file_put_contents($this->root . '/composer.json', json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $map = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/app', FilesystemIterator::SKIP_DOTS)) as $file) {
            $rel = substr($file->getPathname(), strlen($this->root . '/app/'));
            if (str_ends_with($rel, '.class.php') && !preg_match('~^(Static|Views|Layouts|Elements|tmp)/~', $rel)) {
                $map['App\\' . str_replace('/', '\\', substr($rel, 0, -10))] = $file->getPathname();
            }
        }
        self::makeDir($this->root . '/lib');
        file_put_contents($this->root . '/lib/autoload.php', '<?php
$loader = require ' . var_export($repo . '/vendor/autoload.php', true) . ';
$loader->addPsr4("App\\\\", dirname(__DIR__) . "/app/");
$loader->addClassMap(' . var_export($map, true) . ');
return $loader;
');
    }

    public function write(string $relative, string $content): void
    {
        self::makeDir(dirname($this->root . '/' . $relative));
        file_put_contents($this->root . '/' . $relative, $content);
    }

    public function read(string $relative): string
    {
        return (string) file_get_contents($this->root . '/' . $relative);
    }

    /**
     * Install a fixture package from test/fixtures/packages/<fixture> the way
     * Composer would: its files under lib/<fixture>/, PSR-4 autoloading of
     * $namespace from its src/ folder, and, when given, its service provider
     * listed in app.providers.
     */
    public function installPackage(string $fixture, string $namespace, ?string $provider = null): void
    {
        $from = dirname(__DIR__) . '/fixtures/packages/' . $fixture;
        self::copyTree($from, $this->root . '/lib/' . $fixture);
        $autoload = $this->read('lib/autoload.php');
        $line     = '$loader->addPsr4(' . var_export(rtrim($namespace, '\\') . '\\', true) . ', dirname(__DIR__) . "/lib/' . $fixture . '/src/");';
        $this->write('lib/autoload.php', str_replace('return $loader;', $line . "\nreturn \$loader;", $autoload));
        if ($provider !== null) {
            $yaml = $this->read('app/Config/app.yml');
            $this->write('app/Config/app.yml', (string) preg_replace('~^all:\n~m', "all:\n  providers:\n    - " . $provider . "\n", $yaml, 1));
        }
    }

    /**
     * Run `php taphra <args>` in the app.
     *
     * @param list<string>          $args
     * @param array<string, string> $env
     * @param string|null           $stdin  input for an interactive command
     * @return array{0: string, 1: int} output (stdout then stderr) and exit code
     */
    public function taphra(array $args, array $env = [], ?string $stdin = null): array
    {
        $flags = $stdin === null ? ['--no-interaction'] : [];
        return $this->exec(array_merge([PHP_BINARY, $this->root . '/taphra'], $args, $flags), $env, $stdin);
    }

    /**
     * Run PHP code in the booted app (indexcommon.php loaded, the framework's
     * error handlers removed so a failure shows as plain PHP output).
     *
     * @param array<string, string> $env
     * @return array{0: string, 1: int}
     */
    public function php(string $code, array $env = []): array
    {
        $boot = 'require "app/Static/indexcommon.php"; restore_error_handler(); restore_exception_handler(); ';
        return $this->exec([PHP_BINARY, '-r', $boot . $code], $env);
    }

    /**
     * Send a request to the app's dev server (started on first use).
     *
     * @param array<string, string> $headers
     * @return array{0: int, 1: list<string>, 2: string} status, headers, body
     */
    public function request(string $method, string $path, string $body = '', array $headers = []): array
    {
        $this->server ??= $this->startServer(['APP_ENV' => 'dev', 'JWT_SECRET' => self::jwtSecret()]);
        if ($this->cookies !== []) {
            $headers['Cookie'] = implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        $context = stream_context_create(['http' => [
            'method'          => $method,
            'header'          => implode("\r\n", $lines),
            'content'         => $body,
            'ignore_errors'   => true,
            'follow_location' => 0,
            'timeout'         => 20,
        ]]);
        $response = file_get_contents('http://127.0.0.1:' . $this->server[1] . $path, false, $context);
        $received = $http_response_header ?? [];
        foreach ($received as $line) {
            if (preg_match('~^Set-Cookie:\s*([^=;\s]+)=([^;]*)~i', $line, $m)) {
                $this->cookies[$m[1]] = $m[2];
            }
        }
        preg_match('~^HTTP/\S+ (\d{3})~', $received[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), $received, (string) $response];
    }

    /** The JWT_SECRET the dev server runs with. */
    public static function jwtSecret(): string
    {
        return str_repeat('scratch-app-secret-', 2);
    }

    /** Stop the server and delete the copy (only inside the temp folder). */
    public function remove(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server[0]);
            proc_close($this->server[0]);
            $this->server = null;
        }
        if (!str_starts_with($this->root, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'taphra-') || !is_dir($this->root)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * @param list<string>          $cmd
     * @param array<string, string> $env
     * @return array{0: string, 1: int}
     */
    private function exec(array $cmd, array $env = [], ?string $stdin = null): array
    {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, self::env($env));
        fwrite($pipes[0], (string) $stdin);
        fclose($pipes[0]);
        $out  = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [trim((string) $out), proc_close($proc)];
    }

    /**
     * @param array<string, string> $env
     * @return array{0: resource, 1: int}
     */
    private function startServer(array $env): array
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port  = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $log  = $this->root . '/server.log';
        $cmd  = [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $this->root . '/app/Static', ServeCommand::routerScript()];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $this->root, self::env($env));
        for ($i = 0; $i < 100; $i++) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($sock) {
                fclose($sock);
                return [$proc, $port];
            }
            usleep(50000);
        }
        proc_terminate($proc);
        throw new RuntimeException('php -S did not start: ' . @file_get_contents($log));
    }

    /**
     * This process's environment without a mode override, plus $extra.
     *
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private static function env(array $extra = []): array
    {
        $env = getenv();
        unset($env['APP_ENV'], $env['IS_PRODUCTION']);
        return array_merge($env, $extra);
    }

    private static function makeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    private static function copyTree(string $from, string $to): void
    {
        self::makeDir($to);
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $target = $to . DIRECTORY_SEPARATOR . substr($item->getPathname(), strlen($from) + 1);
            $item->isDir() ? self::makeDir($target) : copy($item->getPathname(), $target);
        }
    }
}
