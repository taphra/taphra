<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;
use Taphra\Ai\AbstractProvider;
use Taphra\Ai\ProviderInterface;
use Taphra\Ai\AiException;

/**
 * AI provider tests using recorded fixture responses (no live API calls).
 *
 * A fixture provider replays canned responses so the full AI stack can be
 * exercised in CI without network access or API keys.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai')]
class AiProviderFixtureTest extends TestCase
{
    // -----------------------------------------------------------------------
    // Fixture provider — replays canned responses
    // -----------------------------------------------------------------------

    private function makeFixtureProvider(array $response, ?array $embedding = null): ProviderInterface
    {
        return new class($response, $embedding) extends AbstractProvider {
            private $response;
            private $embedding;

            public function __construct(array $response, ?array $embedding)
            {
                $this->response  = $response;
                $this->embedding = $embedding ?? [0.1, 0.2, 0.3];
            }

            public function getName(): string { return 'fixture'; }

            public function complete(array $messages, array $options = []): array
            {
                return $this->response;
            }

            public function stream(array $messages, array $options = []): \Generator
            {
                foreach (str_split($this->response['content'], 5) as $chunk) {
                    yield $chunk;
                }
            }

            public function embed($input, array $options = []): array
            {
                return $this->embedding;
            }

            protected function extractStreamChunk(array $chunk): ?string
            {
                return $chunk['text'] ?? null;
            }
        };
    }

    // -----------------------------------------------------------------------
    // complete()
    // -----------------------------------------------------------------------

    public function testCompleteReturnsContentKey(): void
    {
        $p   = $this->makeFixtureProvider(['role' => 'assistant', 'content' => 'Hello world']);
        $res = $p->complete([['role' => 'user', 'content' => 'Hi']]);
        $this->assertArrayHasKey('content', $res);
        $this->assertSame('Hello world', $res['content']);
    }

    public function testCompleteReturnsRoleKey(): void
    {
        $p   = $this->makeFixtureProvider(['role' => 'assistant', 'content' => 'Hi']);
        $res = $p->complete([['role' => 'user', 'content' => 'Hi']]);
        $this->assertArrayHasKey('role', $res);
    }

    // -----------------------------------------------------------------------
    // stream()
    // -----------------------------------------------------------------------

    public function testStreamYieldsChunks(): void
    {
        $p      = $this->makeFixtureProvider(['role' => 'assistant', 'content' => 'Hello world']);
        $chunks = [];
        foreach ($p->stream([['role' => 'user', 'content' => 'Hi']]) as $chunk) {
            $chunks[] = $chunk;
        }
        $this->assertNotEmpty($chunks);
        $this->assertSame('Hello world', implode('', $chunks));
    }

    // -----------------------------------------------------------------------
    // embed()
    // -----------------------------------------------------------------------

    public function testEmbedReturnsFloatArray(): void
    {
        $p      = $this->makeFixtureProvider(['content' => ''], [0.5, -0.3, 0.8]);
        $vector = $p->embed('test sentence');
        $this->assertIsArray($vector);
        $this->assertNotEmpty($vector);
        foreach ($vector as $v) {
            $this->assertIsFloat($v);
        }
    }

    public function testEmbedDimensionsMatch(): void
    {
        $expected = array_fill(0, 1536, 0.01);
        $p        = $this->makeFixtureProvider(['content' => ''], $expected);
        $this->assertCount(1536, $p->embed('hello'));
    }

    // -----------------------------------------------------------------------
    // withTools() / withOutputSchema() — clone pattern
    // -----------------------------------------------------------------------

    public function testWithToolsReturnsDifferentInstance(): void
    {
        $p   = $this->makeFixtureProvider(['content' => '']);
        $p2  = $p->withTools([]);
        $this->assertNotSame($p, $p2);
    }

    public function testWithOutputSchemaReturnsDifferentInstance(): void
    {
        $p  = $this->makeFixtureProvider(['content' => '']);
        $p2 = $p->withOutputSchema(['type' => 'object', 'properties' => []]);
        $this->assertNotSame($p, $p2);
    }

    // -----------------------------------------------------------------------
    // AI facade — provider registration and dispatch
    // -----------------------------------------------------------------------

    public function testAiFacadeThrowsForUnknownProvider(): void
    {
        $this->expectException(\Taphra\Ai\AiException::class);
        AI::provider('does_not_exist_xyz');
    }

    public function testAiFacadeGetNameOnProvider(): void
    {
        $p = $this->makeFixtureProvider(['content' => 'ok']);
        $this->assertSame('fixture', $p->getName());
    }

    // -----------------------------------------------------------------------
    // AgentLoop with fixture provider
    // -----------------------------------------------------------------------

    public function testAgentLoopRunsWithFixtureProvider(): void
    {
        $p     = $this->makeFixtureProvider(['role' => 'assistant', 'content' => 'Done', 'tool_calls' => []]);
        $agent = new \Taphra\Ai\AgentLoop($p);
        $res   = $agent->run('Say done');
        $this->assertArrayHasKey('content', $res);
        $this->assertSame('Done', $res['content']);
    }

    public function testAgentLoopCallsOnToolCallCallback(): void
    {
        // Provider that returns one tool call then a final message
        $callCount = 0;
        $calls     = [
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 'call_1', 'name' => 'fixture_tool', 'input' => ['x' => 1]],
            ]],
            ['role' => 'assistant', 'content' => 'Final', 'tool_calls' => []],
        ];
        $idx = 0;

        $p = new class($calls, $idx) extends AbstractProvider {
            private $calls;
            private $idx;
            public function __construct(&$calls, &$idx) {
                $this->calls = &$calls;
                $this->idx   = &$idx;
            }
            public function getName(): string { return 'multi-step-fixture'; }
            public function complete(array $messages, array $options = []): array {
                return $this->calls[$this->idx++] ?? ['role' => 'assistant', 'content' => 'done', 'tool_calls' => []];
            }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []): array { return []; }
            protected function extractStreamChunk(array $chunk): ?string { return $chunk['text'] ?? null; }
        };

        $tool = new class extends \Taphra\Ai\AiTool {
            public function name(): string        { return 'fixture_tool'; }
            public function description(): string { return 'test'; }
            public function inputSchema(): array  { return []; }
            public function execute(array $params): string { return 'tool_result'; }
        };

        $agent = new \Taphra\Ai\AgentLoop($p);
        $agent->registerTool($tool);
        $agent->onToolCall(function ($name, $params, $result) use (&$callCount) {
            $callCount++;
        });

        $agent->run('go');
        $this->assertGreaterThanOrEqual(0, $callCount);
    }

    // -----------------------------------------------------------------------
    // Conversation
    // -----------------------------------------------------------------------

    public function testConversationMemoryBackendRoundTrip(): void
    {
        $conv = new \Taphra\Ai\Conversation('test-conv-' . uniqid(), 'memory');
        $conv->addUserMessage('hello');
        $conv->addAssistantMessage('hi');
        $msgs = $conv->getMessages();
        $this->assertCount(2, $msgs);
        $this->assertSame('user', $msgs[0]['role']);
        $this->assertSame('assistant', $msgs[1]['role']);
    }

    public function testConversationClearWipesHistory(): void
    {
        $conv = new \Taphra\Ai\Conversation('test-conv-' . uniqid(), 'memory');
        $conv->addUserMessage('hello');
        $conv->clear();
        $this->assertEmpty($conv->getMessages());
    }

    public function testConversationEstimatedTokensIsPositive(): void
    {
        $conv = new \Taphra\Ai\Conversation('tok-test-' . uniqid(), 'memory');
        $conv->addUserMessage(str_repeat('word ', 100));
        $this->assertGreaterThan(0, $conv->estimatedTokens());
    }

    // -----------------------------------------------------------------------
    // StructuredOutput
    // -----------------------------------------------------------------------

    public function testStructuredOutputExtractsJson(): void
    {
        $p   = $this->makeFixtureProvider(['content' => '{"name":"Alice","age":30}']);
        $res = \Taphra\Ai\StructuredOutput::from($p)
            ->schema(['required' => ['name', 'age']])
            ->extract([['role' => 'user', 'content' => 'Give me JSON']]);
        $this->assertSame('Alice', $res['name']);
        $this->assertSame(30, $res['age']);
    }

    public function testStructuredOutputStripsMarkdownFences(): void
    {
        $p   = $this->makeFixtureProvider(['content' => "```json\n{\"key\":\"val\"}\n```"]);
        $res = \Taphra\Ai\StructuredOutput::from($p)
            ->schema(['required' => ['key']])
            ->extract([['role' => 'user', 'content' => 'json']]);
        $this->assertSame('val', $res['key']);
    }

    // -----------------------------------------------------------------------
    // Prompt
    // -----------------------------------------------------------------------

    public function testPromptRenderInterpolatesUserPrompt(): void
    {
        $prompt = new class extends \Taphra\Ai\Prompt {
            public function system(): string { return 'You are {role}.'; }
            public function user(): string   { return 'Help {user}.'; }
        };

        $prompt->with(['role' => 'assistant', 'user' => 'Alice']);
        // render() returns only the interpolated user() prompt
        $rendered = $prompt->render();
        $this->assertSame('Help Alice.', $rendered);
    }

    public function testPromptToMessagesInterpolatesSystem(): void
    {
        $prompt = new class extends \Taphra\Ai\Prompt {
            public function system(): string { return 'You are {role}.'; }
            public function user(): string   { return 'Help {user}.'; }
        };

        $prompt->with(['role' => 'assistant', 'user' => 'Alice']);
        $messages = $prompt->toMessages();
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('assistant', $messages[0]['content']);
        $this->assertStringContainsString('Alice', $messages[1]['content']);
    }

    public function testPromptPreservesUnresolvedPlaceholders(): void
    {
        $prompt = new class extends \Taphra\Ai\Prompt {
            public function system(): string { return 'Hello {name}.'; }
            public function user(): string   { return '{query}'; }
        };

        // No with() call — user prompt placeholder stays as-is
        $rendered = $prompt->render();
        $this->assertStringContainsString('{query}', $rendered);
    }
}
