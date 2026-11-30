<?php

require_once __DIR__ . '/Support/AiProviderTestCase.php';

use Taphra\Ai\AgentLoop;
use Taphra\Ai\AiException;
use Taphra\Ai\AiStructuredOutputException;
use Taphra\Ai\AnthropicProvider;
use Taphra\Ai\Http\FakeTransport;
use Taphra\Ai\StructuredOutput;

/**
 * AnthropicProvider against recorded Messages API answers: the exact request bodies it sends,
 * how it reads answers, and how it streams. No network.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai')]
class AiAnthropicProviderTest extends AiProviderTestCase
{
    private function provider(FakeTransport $http, array $config = []): AnthropicProvider
    {
        return (new AnthropicProvider($config + ['api_key' => 'test-key']))->withTransport($http);
    }

    private function message(array $content, string $stop = 'end_turn', array $usage = []): array
    {
        return [
            'id'          => 'msg_1',
            'type'        => 'message',
            'role'        => 'assistant',
            'model'       => 'claude-opus-5-5',
            'content'     => $content,
            'stop_reason' => $stop,
            'usage'       => $usage + ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }

    // ── Structured answer ─────────────────────────────────────────────────────

    public function testStructuredAnswerSendsOutputFormatAndReturnsParsedAnswer(): void
    {
        $http = (new FakeTransport())->queueJson($this->message([
            ['type' => 'text', 'text' => '{"name":"Alice","age":30}'],
        ]));

        $result = StructuredOutput::from($this->provider($http))
            ->schema($this->personSchema())
            ->extract([
                ['role' => 'system', 'content' => 'Return JSON.'],
                ['role' => 'user', 'content' => 'Extract: Alice, 30'],
            ]);

        $this->assertSame(['name' => 'Alice', 'age' => 30], $result);

        $request = $http->lastRequest();
        $this->assertSame('https://api.anthropic.com/v1/messages', $request->url);
        $this->assertSame('test-key', $request->headers['x-api-key']);
        $this->assertSame('2023-06-01', $request->headers['anthropic-version']);
        $this->assertArrayNotHasKey('anthropic-beta', $request->headers);
        $this->assertBody('{
            "model": "claude-opus-5-5",
            "max_tokens": 16000,
            "messages": [{"role": "user", "content": "Extract: Alice, 30"}],
            "system": "Return JSON.",
            "output_config": {"format": {"type": "json_schema", "schema": {
                "type": "object",
                "properties": {"name": {"type": "string"}, "age": {"type": "integer"}},
                "required": ["name", "age"],
                "additionalProperties": false
            }}}
        }', $request);
    }

    public function testStructuredAnswerThatMissesTheSchemaThrows(): void
    {
        $http = (new FakeTransport())->queueJson($this->message([
            ['type' => 'text', 'text' => '{"name":"Alice","age":"thirty"}'],
        ]));

        $this->expectException(AiStructuredOutputException::class);
        $this->expectExceptionMessage('$.age: expected integer');
        $this->provider($http)->withOutputSchema($this->personSchema())
            ->complete([['role' => 'user', 'content' => 'Extract: Alice, 30']]);
    }

    public function testStructuredAnswerCutAtTheOutputLimitSaysSo(): void
    {
        $http = (new FakeTransport())->queueJson($this->message([
            ['type' => 'text', 'text' => '{"name":"Al'],
        ], 'max_tokens'));

        $this->expectException(AiStructuredOutputException::class);
        $this->expectExceptionMessage('cut at the output limit');
        $this->provider($http)->withOutputSchema($this->personSchema())
            ->complete([['role' => 'user', 'content' => 'Extract']]);
    }

    public function testThreeSeriesModelsUseTheForcedToolForStructuredAnswers(): void
    {
        $http = (new FakeTransport())->queueJson($this->message([
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => '__json_output__', 'input' => ['name' => 'Alice', 'age' => 30]],
        ], 'tool_use'));

        $response = $this->provider($http, ['model' => 'claude-3-5-haiku-20241022'])
            ->withOutputSchema($this->personSchema())
            ->complete([['role' => 'user', 'content' => 'Extract']]);

        $this->assertSame(['name' => 'Alice', 'age' => 30], $response['parsed']);
        $this->assertBody('{
            "model": "claude-3-5-haiku-20241022",
            "max_tokens": 16000,
            "messages": [{"role": "user", "content": "Extract"}],
            "tools": [{
                "name": "__json_output__",
                "description": "Output structured JSON matching the provided schema.",
                "input_schema": {
                    "type": "object",
                    "properties": {"name": {"type": "string"}, "age": {"type": "integer"}},
                    "required": ["name", "age"]
                }
            }],
            "tool_choice": {"type": "tool", "name": "__json_output__"}
        }', $http->lastRequest());
    }

    // ── Payload per model family ──────────────────────────────────────────────

    public function testCurrentModelsGetNoSamplingSettings(): void
    {
        $http = (new FakeTransport())->queueJson($this->message([['type' => 'text', 'text' => 'Hi']]));

        $this->provider($http, ['temperature' => 0.2, 'top_p' => 0.9])->complete(
            [['role' => 'user', 'content' => 'Hi']],
            ['thinking' => ['type' => 'adaptive', 'display' => 'summarized'], 'effort' => 'high', 'betas' => ['fast-mode-2026-02-01']]
        );

        $request = $http->lastRequest();
        $this->assertSame('fast-mode-2026-02-01', $request->headers['anthropic-beta']);
        $this->assertBody('{
            "model": "claude-opus-5-5",
            "max_tokens": 16000,
            "messages": [{"role": "user", "content": "Hi"}],
            "thinking": {"type": "adaptive", "display": "summarized"},
            "output_config": {"effort": "high"}
        }', $request);
    }

    public function testOlderModelsKeepTheirSamplingSettings(): void
    {
        $http = (new FakeTransport())->queueJson($this->message([['type' => 'text', 'text' => 'Hi']]));

        $this->provider($http, ['model' => 'claude-sonnet-4-5', 'max_tokens' => 1024, 'temperature' => 0.2])
            ->complete([['role' => 'user', 'content' => 'Hi']]);

        $this->assertBody('{
            "model": "claude-sonnet-4-5",
            "max_tokens": 1024,
            "messages": [{"role": "user", "content": "Hi"}],
            "temperature": 0.2
        }', $http->lastRequest());
    }

    public function testApiVersionThatRejectsSamplingGetsNone(): void
    {
        $http = (new FakeTransport())->queueJson($this->message([['type' => 'text', 'text' => 'Hi']]));

        $this->provider($http, ['model' => 'claude-sonnet-4-5', 'api_version' => '2026-10-21', 'temperature' => 0.2])
            ->complete([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame('2026-10-21', $http->lastRequest()->headers['anthropic-version']);
        $this->assertArrayNotHasKey('temperature', $http->lastRequest()->json());
    }

    // ── Two-turn tool loop ────────────────────────────────────────────────────

    public function testToolLoopSendsThinkingAndToolUseBackAndToolResultsAsBlocks(): void
    {
        $firstTurn = [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-abc'],
            ['type' => 'text', 'text' => 'Let me check.'],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_weather', 'input' => ['city' => 'Paris']],
            ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'get_time', 'input' => []],
        ];
        $http = (new FakeTransport())
            ->queueJson($this->message($firstTurn, 'tool_use'))
            ->queueJson($this->message([['type' => 'text', 'text' => 'It is 18 degrees at noon.']]));

        $calls = [];
        $agent = (new AgentLoop($this->provider($http)))
            ->registerTool($this->weatherTool())
            ->registerTool($this->clockTool())
            ->onToolCall(function (string $name, array $params, $result) use (&$calls) {
                $calls[] = [$name, $params, $result];
            });

        $result = $agent->run('Weather in Paris?');

        $this->assertSame('It is 18 degrees at noon.', $result['content']);
        $this->assertSame([['get_weather', ['city' => 'Paris'], '{"temp":18}'], ['get_time', [], '12:00']], $calls);

        $requests = $http->requests();
        $this->assertCount(2, $requests);
        $tools = '[
            {"name": "get_weather", "description": "Get the weather for a city.", "input_schema": {
                "type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"], "additionalProperties": false}},
            {"name": "get_time", "description": "Get the current time.", "input_schema": {"type": "object", "properties": {}}}
        ]';
        $this->assertBody('{
            "model": "claude-opus-5-5",
            "max_tokens": 16000,
            "messages": [{"role": "user", "content": "Weather in Paris?"}],
            "tools": ' . $tools . '
        }', $requests[0]);
        $this->assertBody('{
            "model": "claude-opus-5-5",
            "max_tokens": 16000,
            "messages": [
                {"role": "user", "content": "Weather in Paris?"},
                {"role": "assistant", "content": [
                    {"type": "thinking", "thinking": "", "signature": "sig-abc"},
                    {"type": "text", "text": "Let me check."},
                    {"type": "tool_use", "id": "toolu_1", "name": "get_weather", "input": {"city": "Paris"}},
                    {"type": "tool_use", "id": "toolu_2", "name": "get_time", "input": {}}
                ]},
                {"role": "user", "content": [
                    {"type": "tool_result", "tool_use_id": "toolu_1", "content": "{\"temp\":18}"},
                    {"type": "tool_result", "tool_use_id": "toolu_2", "content": "12:00"}
                ]}
            ],
            "tools": ' . $tools . '
        }', $requests[1]);
    }

    public function testToolLoopHistoryWrittenInOpenAiShapeIsConverted(): void
    {
        // A history from another provider: no native blocks, so content and tool_calls are used.
        $http = (new FakeTransport())->queueJson($this->message([['type' => 'text', 'text' => 'Done']]));

        $this->provider($http)->complete([
            ['role' => 'user', 'content' => 'Weather?'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 'call_9', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Oslo"}']],
            ], 'native' => ['format' => 'openai.responses', 'items' => [['type' => 'reasoning']]]],
            ['role' => 'tool', 'tool_call_id' => 'call_9', 'name' => 'get_weather', 'content' => 'cold', 'is_error' => true],
        ]);

        $this->assertSame([
            ['role' => 'user', 'content' => 'Weather?'],
            ['role' => 'assistant', 'content' => [
                ['type' => 'tool_use', 'id' => 'call_9', 'name' => 'get_weather', 'input' => ['city' => 'Oslo']],
            ]],
            ['role' => 'user', 'content' => [
                ['type' => 'tool_result', 'tool_use_id' => 'call_9', 'content' => 'cold', 'is_error' => true],
            ]],
        ], $http->lastRequest()->json()['messages']);
    }

    // ── Server tools, pause_turn, usage ───────────────────────────────────────

    public function testServerToolPassesThroughAndPausedTurnIsResumed(): void
    {
        $search = ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 3];
        $paused = [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'php 8.5']]];
        $http   = (new FakeTransport())
            ->queueJson($this->message($paused, 'pause_turn', [
                'input_tokens' => 100, 'output_tokens' => 20,
                'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 400,
                'server_tool_use' => ['web_search_requests' => 1],
            ]))
            ->queueJson($this->message([
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [['type' => 'web_search_result', 'url' => 'https://php.net', 'title' => 'PHP']]],
                ['type' => 'text', 'text' => 'PHP 8.5 is out.'],
            ], 'end_turn', [
                'input_tokens' => 50, 'output_tokens' => 30,
                'cache_read_input_tokens' => 400, 'cache_creation_input_tokens' => 0,
                'server_tool_use' => ['web_search_requests' => 1, 'web_fetch_requests' => 0],
            ]));

        $response = $this->provider($http)->withTools([$search])
            ->complete([['role' => 'user', 'content' => 'Is PHP 8.5 out?']]);

        $this->assertSame('PHP 8.5 is out.', $response['content']);
        $this->assertSame('end_turn', $response['stop_reason']);
        $this->assertSame([], $response['tool_calls']);
        $this->assertCount(3, $response['native']['blocks']);
        $this->assertSame([
            'input_tokens'          => 150,
            'output_tokens'         => 50,
            'cache_read_tokens'     => 400,
            'cache_write_tokens'    => 400,
            'uncached_input_tokens' => 150,
            'total_input_tokens'    => 950,
            'reasoning_tokens'      => 0,
            'server_tool_use'       => ['web_search_requests' => 2, 'web_fetch_requests' => 0],
        ], $response['usage']);

        $requests = $http->requests();
        $this->assertCount(2, $requests);
        $this->assertBody('{
            "model": "claude-opus-5-5",
            "max_tokens": 16000,
            "messages": [{"role": "user", "content": "Is PHP 8.5 out?"}],
            "tools": [{"type": "web_search_20260209", "name": "web_search", "max_uses": 3}]
        }', $requests[0]);
        $this->assertBody('{
            "model": "claude-opus-5-5",
            "max_tokens": 16000,
            "messages": [
                {"role": "user", "content": "Is PHP 8.5 out?"},
                {"role": "assistant", "content": [
                    {"type": "server_tool_use", "id": "srvtoolu_1", "name": "web_search", "input": {"query": "php 8.5"}}
                ]}
            ],
            "tools": [{"type": "web_search_20260209", "name": "web_search", "max_uses": 3}]
        }', $requests[1]);
    }

    public function testPausedTurnStopsAfterTheContinuationLimit(): void
    {
        $paused = $this->message([['type' => 'server_tool_use', 'id' => 's1', 'name' => 'web_search', 'input' => ['query' => 'q']]], 'pause_turn');
        $http   = (new FakeTransport())->queueJson($paused)->queueJson($paused);

        $response = $this->provider($http, ['max_continuations' => 1])
            ->complete([['role' => 'user', 'content' => 'Search']]);

        $this->assertSame('pause_turn', $response['stop_reason']);
        $this->assertCount(2, $http->requests());
    }

    // ── Streaming ─────────────────────────────────────────────────────────────

    public function testStreamYieldsTextDeltasFromChunkedSse(): void
    {
        $body = "event: message_start\n" . $this->sse([['type' => 'message_start', 'message' => ['id' => 'msg_1']]])
            . "event: content_block_delta\n" . $this->sse([['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'hmm']]])
            . "event: content_block_delta\n" . $this->sse([['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Hel']]])
            . "event: content_block_delta\n" . $this->sse([['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'lo']]])
            . "event: message_stop\n" . $this->sse([['type' => 'message_stop']]);
        $http = (new FakeTransport())->queueStream(str_split($body, 11));

        $chunks = iterator_to_array($this->provider($http)->stream([['role' => 'user', 'content' => 'Hi']]), false);

        $this->assertSame(['Hel', 'lo'], $chunks);
        $this->assertTrue($http->lastRequest()->json()['stream']);
    }

    public function testStreamHttpErrorRaisesTheProviderMessage(): void
    {
        $http = (new FakeTransport())->queueStream(
            ['{"type":"error","error":{"type":"invalid_request_error","message":"max_tokens: too large"}}'],
            400
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('AI provider error (HTTP 400): max_tokens: too large');
        iterator_to_array($this->provider($http)->stream([['role' => 'user', 'content' => 'Hi']]));
    }

    public function testStreamErrorEventRaises(): void
    {
        $body = $this->sse([['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'Hi']]])
            . "event: error\n" . $this->sse([['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]]);
        $http = (new FakeTransport())->queueStream([$body]);

        $seen = [];
        try {
            foreach ($this->provider($http)->stream([['role' => 'user', 'content' => 'Hi']]) as $chunk) {
                $seen[] = $chunk;
            }
            $this->fail('An error event must raise.');
        } catch (AiException $e) {
            $this->assertSame('AI provider stream error: Overloaded', $e->getMessage());
        }
        $this->assertSame(['Hi'], $seen);
    }

    public function testHttpErrorOnCompleteRaisesTheProviderMessage(): void
    {
        $http = (new FakeTransport())->queueJson(['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'model: nope']], 404);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('AI provider error (HTTP 404): model: nope');
        $this->provider($http)->complete([['role' => 'user', 'content' => 'Hi']]);
    }
}
