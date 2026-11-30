<?php

use Taphra\Ai\AiTool;
use Taphra\Ai\ProviderInterface;

/**
 * Shared fixtures for the AI builder tests: throwaway project folders, a
 * fake project CLI, fake programs on PATH, and a scripted AI provider.
 * Nothing here calls a real AI provider or the network.
 */
final class BuilderFixture
{
    /** Folder holding this fixture: <base>/taphra-builder-<random> */
    public string $dir;
    /** Project root: <dir>/p */
    public string $root;
    /** Sibling folder whose name starts with the root's name: <dir>/p2 */
    public string $sibling;
    /** Folder outside the project: <dir>/outside */
    public string $outside;
    /** Log written by the fake CLI and fake programs. */
    public string $callLog;

    private ?string $savedPath = null;
    private mixed   $savedEnvPath = null;

    public function __construct()
    {
        $base = rtrim(getenv('TAPHRA_TEST_TMP') ?: sys_get_temp_dir(), '/');
        if (!is_dir($base)) {
            mkdir($base, 0777, true);
        }
        $this->dir     = $base . '/taphra-builder-' . bin2hex(random_bytes(6));
        $this->root    = $this->dir . '/p';
        $this->sibling = $this->dir . '/p2';
        $this->outside = $this->dir . '/outside';
        $this->callLog = $this->dir . '/calls.log';

        foreach ([$this->root . '/app/Controllers', $this->root . '/app/Config', $this->sibling . '/app', $this->outside] as $d) {
            mkdir($d, 0777, true);
        }
        file_put_contents($this->root . '/app/Config/routes.yml', "all:\n  GET home: home/index\n");
        $this->dir     = realpath($this->dir);
        $this->root    = $this->dir . '/p';
        $this->sibling = $this->dir . '/p2';
        $this->outside = $this->dir . '/outside';
        $this->callLog = $this->dir . '/calls.log';
    }

    /**
     * Install a fake `app/taphra` CLI that logs its arguments and working
     * directory, and optionally a `taphra/` directory at the root (the
     * framework folder in a monorepo checkout).
     */
    public function installFakeCli(bool $withFrameworkDir = true): void
    {
        if ($withFrameworkDir) {
            @mkdir($this->root . '/taphra/src', 0777, true);
        }
        $log = var_export($this->callLog, true);
        file_put_contents($this->root . '/app/taphra', <<<PHP
<?php
\$args = array_slice(\$argv, 1);
file_put_contents({$log}, json_encode(['cli' => \$args, 'cwd' => getcwd()]) . "\\n", FILE_APPEND);
if ((\$args[0] ?? '') === 'sleep') { sleep(5); }
if ((\$args[0] ?? '') === 'make:controller' && isset(\$args[1])) {
    file_put_contents(__DIR__ . '/Controllers/' . \$args[1] . 'Controller.class.php', "<?php\\nclass {\$args[1]}Controller {}\\n");
}
echo 'fake cli: ' . implode(' ', \$args) . "\\n";
PHP);
    }

    /** Put fake programs (each logs its name and arguments) first on PATH. */
    public function installFakePrograms(string ...$names): void
    {
        $bin = $this->dir . '/bin';
        @mkdir($bin, 0777, true);
        foreach ($names as $name) {
            $path = $bin . '/' . $name;
            file_put_contents($path, "#!/bin/sh\necho \"{$name} \$*\" >> " . escapeshellarg($this->callLog) . "\n");
            chmod($path, 0755);
        }
        $this->savedPath    = getenv('PATH') ?: '';
        $this->savedEnvPath = $_ENV['PATH'] ?? null;
        $newPath            = $bin . ':' . $this->savedPath;
        putenv('PATH=' . $newPath);
        $_ENV['PATH']    = $newPath;
        $_SERVER['PATH'] = $newPath;
    }

    /** @return string[] lines written by the fake CLI and programs */
    public function calls(): array
    {
        return is_file($this->callLog) ? file($this->callLog, FILE_IGNORE_NEW_LINES) : [];
    }

    public function writeMigrationState(array $ids): void
    {
        @mkdir($this->root . '/app/Migrations', 0777, true);
        $ran = [];
        foreach ($ids as $id) {
            $ran[(string) $id] = ['description' => 'M' . $id, 'batch' => 1, 'ran_at' => '2026-01-01 00:00:00'];
        }
        file_put_contents($this->root . '/app/Migrations/migration_state.json', json_encode(['batch' => 1, 'ran' => $ran]));
    }

    /** Remove the fixture folder (only this folder, never following links). */
    public function cleanup(): void
    {
        if ($this->savedPath !== null) {
            putenv('PATH=' . $this->savedPath);
            $_SERVER['PATH'] = $this->savedPath;
            if ($this->savedEnvPath === null) {
                unset($_ENV['PATH']);
            } else {
                $_ENV['PATH'] = $this->savedEnvPath;
            }
            $this->savedPath = null;
        }

        $base = rtrim(getenv('TAPHRA_TEST_TMP') ?: sys_get_temp_dir(), '/');
        $base = realpath($base) ?: $base;
        if (!str_starts_with($this->dir, $base . '/taphra-builder-') || is_link($this->dir) || !is_dir($this->dir)) {
            return;
        }
        self::removeTree($this->dir);
    }

    private static function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path) || !is_dir($path)) {
                @unlink($path);
            } else {
                self::removeTree($path);
            }
        }
        @rmdir($dir);
    }
}

/**
 * Scripted provider: returns queued responses in order and records every
 * call. A queued Throwable is thrown; a queued callable is called with
 * ($messages, $options) and must return a response array.
 */
class ScriptedProvider implements ProviderInterface
{
    /** @var array<int,array|callable|\Throwable> */
    public array $script = [];

    /** @var array<int,array{messages:array, options:array}> */
    public array $calls = [];

    public function __construct(array $script = [])
    {
        $this->script = $script;
    }

    public static function text(string $content): array
    {
        return ['content' => $content, 'role' => 'assistant', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'stop_reason' => 'end_turn', 'raw' => []];
    }

    /** @param array<int,array{0:string,1:array}> $calls [toolName, input] */
    public static function toolCalls(array $calls): array
    {
        $out = self::text('');
        $out['stop_reason'] = 'tool_use';
        $out['tool_calls']  = [];
        foreach ($calls as $i => [$name, $input]) {
            $out['tool_calls'][] = ['id' => 'call_' . $i . '_' . bin2hex(random_bytes(3)), 'name' => $name, 'input' => $input];
        }
        return $out;
    }

    public static function plan(array $files = []): array
    {
        return self::text(json_encode([
            'summary' => 'Test plan',
            'files'   => $files ?: [['path' => 'app/Controllers/PostController.class.php', 'type' => 'controller', 'description' => 'Posts']],
            'routes'  => [['method' => 'GET', 'path' => '/posts', 'description' => 'List posts']],
        ]));
    }

    public function complete(array $messages, array $options = []): array
    {
        $this->calls[] = ['messages' => $messages, 'options' => $options];
        if ($this->script === []) {
            return self::text('Done.');
        }
        $next = array_shift($this->script);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        if (is_callable($next)) {
            return $next($messages, $options);
        }
        return $next;
    }

    public function stream(array $messages, array $options = []): \Generator
    {
        yield $this->complete($messages, $options)['content'];
    }

    public function embed($input, array $options = [])
    {
        return [0.0];
    }

    public function getName(): string { return 'scripted'; }

    public function withOutputSchema(array $schema): ProviderInterface { return $this; }

    /** @param AiTool[] $tools */
    public function withTools(array $tools): ProviderInterface { return $this; }
}

/**
 * Provider reachable through AI::provider('builderfake') (the factory looks
 * for a class named "<Name>Provider"). Uses a shared static script.
 */
class BuilderfakeProvider extends ScriptedProvider
{
    public static ?ScriptedProvider $shared = null;

    public function __construct(array $config = [])
    {
        parent::__construct();
    }

    public function complete(array $messages, array $options = []): array
    {
        return (self::$shared ??= new ScriptedProvider())->complete($messages, $options);
    }

    public function getName(): string { return 'builderfake'; }
}
