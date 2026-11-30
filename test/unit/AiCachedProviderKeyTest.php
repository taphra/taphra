<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AbstractProvider;
use Taphra\Ai\AiTool;
use Taphra\Ai\CachedProvider;
use Taphra\Ai\FallbackProvider;

require_once __DIR__ . '/AiStandaloneWiringTest.php'; // ArrayPsr16Cache

/**
 * CachedProvider answers from the cache only for the same request: the same
 * messages and options to the same provider with the same model settings,
 * output schema and tools.
 */
#[Group('unit')]
#[Group('ai')]
class AiCachedProviderKeyTest extends TestCase
{
    public function testEverySettingThatChangesTheAnswerIsPartOfTheKey(): void
    {
        $cache = new ArrayPsr16Cache();
        $msgs  = [['role' => 'user', 'content' => 'hello']];
        $tool  = new class extends AiTool {
            public function name(): string        { return 'lookup'; }
            public function description(): string { return 'Look up.'; }
            public function inputSchema(): array  { return ['type' => 'object']; }
            public function execute(array $params) { return []; }
        };
        $schema = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]];

        $small = new CachedProvider(self::provider(['model' => 'small', 'api_key' => 'k1']), 60, $cache);
        $first = $small->complete($msgs)['content'];

        $this->assertSame($first, $small->complete($msgs)['content'], 'same request: from the cache');
        $this->assertSame($first, (new CachedProvider(self::provider(['model' => 'small', 'api_key' => 'k2']), 60, $cache))->complete($msgs)['content'], 'the API key is not part of the key');

        $answers = [
            'model'          => (new CachedProvider(self::provider(['model' => 'large']), 60, $cache))->complete($msgs),
            'temperature'    => (new CachedProvider(self::provider(['model' => 'small', 'temperature' => 0.9]), 60, $cache))->complete($msgs),
            'schema'         => $small->withOutputSchema($schema)->complete($msgs),
            'tools'          => $small->withTools([$tool])->complete($msgs),
            'inner schema'   => (new CachedProvider(self::provider(['model' => 'small'])->withOutputSchema($schema), 60, $cache))->complete($msgs),
            'inner tools'    => (new CachedProvider(self::provider(['model' => 'small'])->withTools([$tool]), 60, $cache))->complete($msgs),
            'options'        => $small->complete($msgs, ['max_tokens' => 10]),
            'fallback chain' => (new CachedProvider(new FallbackProvider([self::provider(['model' => 'other'])]), 60, $cache))->complete($msgs),
        ];
        foreach ($answers as $what => $answer) {
            $this->assertNotSame($first, $answer['content'], "a different $what must not be answered from the cache");
        }
    }

    /** A provider whose answers are all different (a counter), with the given settings. */
    private static function provider(array $config): AbstractProvider
    {
        return new class($config) extends AbstractProvider {
            public static int $calls = 0;
            public function getName(): string { return 'probe'; }
            public function complete(array $messages, array $options = []): array { return ['content' => 'answer ' . ++self::$calls]; }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            protected function extractStreamChunk(array $chunk): ?string { return null; }
        };
    }
}
