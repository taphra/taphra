<?php

require_once __DIR__ . '/Support/ArrayPsr16Cache.php';

use PHPUnit\Framework\TestCase;
use Taphra\Ai\AiException;
use Taphra\Ai\CachedProvider;
use Taphra\Ai\Conversation;
use Taphra\Ai\ProviderInterface;
use Taphra\Ai\SessionConversationStore;
use Taphra\Session;

/**
 * taphra/ai without the framework, CachedProvider with a PSR-16 cache, and the
 * session conversation backend.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai')]
class AiStandaloneWiringTest extends TestCase
{
    // ── Package used alone ────────────────────────────────────────────────────

    public function testAiPackageRunsWithoutTheFramework(): void
    {
        $src  = dirname(__DIR__, 2) . '/packages/ai/src/';
        $code = <<<'PHP'
spl_autoload_register(function ($class) use ($src) {
    if (strncmp($class, 'Taphra\\Ai\\', 10) === 0) {
        $file = $src . str_replace('\\', '/', substr($class, 10)) . '.php';
        if (is_file($file)) { require $file; }
    } elseif (strncmp($class, 'Taphra\\', 7) === 0) {
        // taphra/container, the package's one Taphra dependency.
        $file = $src . '../../container/src/' . str_replace('\\', '/', substr($class, 7)) . '.php';
        if (is_file($file)) { require $file; }
    }
});
$out = [];
$out[] = class_exists('Taphra\\PackageWiring') ? 'core-present' : 'core-absent';
$out[] = 'default=' . \Taphra\Ai\AiConfig::defaultProvider();
$conv = new \Taphra\Ai\Conversation('alone');
$conv->addUserMessage('hi');
$out[] = 'messages=' . count($conv->getMessages());
try {
    \Taphra\Ai\Prompt::load('missing');
} catch (\Taphra\Ai\AiException $e) {
    $out[] = 'prompt=AiException';
    $out[] = $e instanceof \Taphra\TaphraExceptionInterface ? 'marker' : 'no-marker';
}
$inner = new class implements \Taphra\Ai\ProviderInterface {
    public int $calls = 0;
    public function complete(array $m, array $o = []): array { $this->calls++; return ['content' => 'ok']; }
    public function stream(array $m, array $o = []): \Generator { yield 'x'; }
    public function embed($i, array $o = []) { return []; }
    public function getName(): string { return 'fake'; }
    public function withOutputSchema(array $s): \Taphra\Ai\ProviderInterface { return $this; }
    public function withTools(array $t): \Taphra\Ai\ProviderInterface { return $this; }
};
$cached = new \Taphra\Ai\CachedProvider($inner);
$cached->complete([['role' => 'user', 'content' => 'a']]);
$out[] = 'cached-reply=' . $cached->complete([['role' => 'user', 'content' => 'a']])['content'];
echo implode(',', $out);
PHP;
        $cmd = escapeshellarg(PHP_BINARY) . ' -n -d display_errors=stderr -r '
            . escapeshellarg('$src = ' . var_export($src, true) . ';' . $code) . ' 2>&1';
        exec($cmd, $lines, $status);
        $output = implode("\n", $lines);

        $this->assertSame(0, $status, $output);
        $this->assertSame(
            'core-absent,default=anthropic,messages=1,prompt=AiException,marker,cached-reply=ok',
            $output
        );
    }

    // ── CachedProvider ────────────────────────────────────────────────────────

    private function counting(?\Throwable $fail = null): ProviderInterface
    {
        return new class($fail) implements ProviderInterface {
            public int $calls = 0;
            public array $tools = [];
            public function __construct(private ?\Throwable $fail) {}
            public function complete(array $messages, array $options = []): array
            {
                $this->calls++;
                if ($this->fail) {
                    throw $this->fail;
                }
                return ['content' => 'reply ' . $this->calls];
            }
            public function stream(array $messages, array $options = []): \Generator { yield 'chunk'; }
            public function embed($input, array $options = []) { return [0.1]; }
            public function getName(): string { return 'counting'; }
            public function withOutputSchema(array $schema): ProviderInterface { return $this; }
            public function withTools(array $tools): ProviderInterface { $c = clone $this; $c->tools = $tools; return $c; }
        };
    }

    public function testCachedProviderUsesTheGivenPsr16Cache(): void
    {
        $inner  = $this->counting();
        $cache  = new ArrayPsr16Cache();
        $cached = new CachedProvider($inner, 60, $cache);
        $msgs   = [['role' => 'user', 'content' => 'hello']];

        $this->assertSame('reply 1', $cached->complete($msgs)['content']);
        $this->assertSame('reply 1', $cached->complete($msgs)['content']);
        $this->assertSame(1, $inner->calls);
        $this->assertCount(1, $cache->items);

        $this->assertSame('reply 2', $cached->complete([['role' => 'user', 'content' => 'other']])['content']);
    }

    public function testZeroTtlMeansNoExpiryForPsr16(): void
    {
        $cache  = new ArrayPsr16Cache();
        $cached = new CachedProvider($this->counting(), 0, $cache);
        $cached->complete([['role' => 'user', 'content' => 'x']]);

        $this->assertNull(array_values($cache->items)[0][1]);
    }

    public function testProviderErrorsAreNotRetriedOrCached(): void
    {
        $inner  = $this->counting(new AiException('rate limited'));
        $cache  = new ArrayPsr16Cache();
        $cached = new CachedProvider($inner, 60, $cache);

        try {
            $cached->complete([['role' => 'user', 'content' => 'x']]);
            $this->fail('The provider error must propagate');
        } catch (AiException $e) {
            $this->assertSame('rate limited', $e->getMessage());
        }
        $this->assertSame(1, $inner->calls, 'A failing provider must be called once, not twice');
        $this->assertSame([], $cache->items);
    }

    public function testDerivedProvidersKeepTheCache(): void
    {
        $cache   = new ArrayPsr16Cache();
        $derived = (new CachedProvider($this->counting(), 60, $cache))->withTools([]);
        $derived->complete([['role' => 'user', 'content' => 'x']]);

        $this->assertCount(1, $cache->items);
    }

    public function testBrokenCacheFallsThroughToTheProvider(): void
    {
        $broken = new class extends ArrayPsr16Cache {
            public function get(string $key, mixed $default = null): mixed { throw new \RuntimeException('down'); }
            public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool { throw new \RuntimeException('down'); }
        };
        $inner = $this->counting();
        $reply = (new CachedProvider($inner, 60, $broken))->complete([['role' => 'user', 'content' => 'x']]);

        $this->assertSame('reply 1', $reply['content']);
        $this->assertSame(1, $inner->calls);
    }

    // ── Session conversation backend ──────────────────────────────────────────

    private static function useMemorySessionHandler(): void
    {
        session_set_save_handler(new class implements \SessionHandlerInterface {
            private array $data = [];
            public function open(string $path, string $name): bool { return true; }
            public function close(): bool { return true; }
            public function read(string $id): string|false { return $this->data[$id] ?? ''; }
            public function write(string $id, string $data): bool { $this->data[$id] = $data; return true; }
            public function destroy(string $id): bool { unset($this->data[$id]); return true; }
            public function gc(int $max): int|false { return 0; }
        }, false);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testSessionStoreWritesThroughTheSessionFacade(): void
    {
        self::useMemorySessionHandler();
        $store = new SessionConversationStore();
        $msgs  = [['role' => 'user', 'content' => 'hello']];

        $this->assertNull($store->get('ai_conv_k'));
        $store->put('ai_conv_k', $msgs);

        $this->assertTrue(Session::isActive(), 'The store starts the session when needed');
        $this->assertSame($msgs, Session::get('ai_conv_k'));
        $this->assertSame($msgs, $store->get('ai_conv_k'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testSessionBackendKeepsTheConversationAcrossInstances(): void
    {
        self::useMemorySessionHandler();
        Conversation::registerBackend('session', static fn() => new SessionConversationStore());

        (new Conversation('chat-1', 'session'))->addUserMessage('first question');
        $again = new Conversation('chat-1', 'session');

        $this->assertSame([['role' => 'user', 'content' => 'first question']], $again->getMessages());
    }
}
