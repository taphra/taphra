<?php

require_once __DIR__ . '/Support/AiProviderTestCase.php';

use Taphra\Ai\AgentLoop;
use Taphra\Ai\AiException;
use Taphra\Ai\AiStructuredOutputException;
use Taphra\Ai\Http\FakeTransport;
use Taphra\Ai\OllamaProvider;
use Taphra\Ai\StructuredOutput;

/**
 * OllamaProvider against recorded /api/chat answers: the exact request bodies, structured
 * answers through "format", tool calls, and NDJSON streaming. No network.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai')]
class AiOllamaProviderTest extends AiProviderTestCase
{
    private function provider(FakeTransport $http, array $config = []): OllamaProvider
    {
        return (new OllamaProvider($config))->withTransport($http);
    }

    private function answer(array $message, array $extra = []): array
    {
        return $extra + [
            'model'             => 'llama3',
            'message'           => $message + ['role' => 'assistant', 'content' => ''],
            'done'              => true,
            'done_reason'       => 'stop',
            'prompt_eval_count' => 12,
            'eval_count'        => 9,
        ];
    }

    public function testStructuredAnswerSendsTheSchemaAsFormat(): void
    {
        $http = (new FakeTransport())->queueJson($this->answer(['content' => '{"name":"Alice","age":30}']));

        $result = StructuredOutput::from($this->provider($http))
            ->schema($this->personSchema())
            ->extract([['role' => 'user', 'content' => 'Extract: Alice, 30']]);

        $this->assertSame(['name' => 'Alice', 'age' => 30], $result);
        $request = $http->lastRequest();
        $this->assertSame('http://localhost:11434/api/chat', $request->url);
        $this->assertBody('{
            "model": "llama3",
            "messages": [{"role": "user", "content": "Extract: Alice, 30"}],
            "stream": false,
            "options": {"temperature": 0, "num_predict": 4096},
            "format": {"type": "object", "properties": {"name": {"type": "string"}, "age": {"type": "integer"}}, "required": ["name", "age"]}
        }', $request);
    }

    public function testStructuredAnswerOffSchemaThrows(): void
    {
        $http = (new FakeTransport())->queueJson($this->answer(['content' => '{"name":"Alice"}']));

        $this->expectException(AiStructuredOutputException::class);
        $this->expectExceptionMessage('missing required property "age"');
        $this->provider($http)->withOutputSchema($this->personSchema())->complete([['role' => 'user', 'content' => 'x']]);
    }

    public function testAnswerCutAtTheLimitStopsOnLength(): void
    {
        $http = (new FakeTransport())->queueJson($this->answer(['content' => 'Once upon'], ['done_reason' => 'length']));

        $response = $this->provider($http)->complete([['role' => 'user', 'content' => 'Story']]);
        $this->assertSame('length', $response['stop_reason']);
        $this->assertSame(12, $response['usage']['input_tokens']);
        $this->assertSame(9, $response['usage']['output_tokens']);
    }

    public function testToolLoopSendsToolsAndOllamaShapedHistory(): void
    {
        $http = (new FakeTransport())
            ->queueJson($this->answer(['content' => '', 'tool_calls' => [
                ['function' => ['name' => 'get_weather', 'arguments' => ['city' => 'Paris']]],
            ]]))
            ->queueJson($this->answer(['content' => 'It is 18 degrees.']));

        $result = (new AgentLoop($this->provider($http, ['model' => 'qwen3', 'temperature' => 0.1])))
            ->registerTool($this->weatherTool())
            ->run('Weather in Paris?');

        $this->assertSame('It is 18 degrees.', $result['content']);

        $tools = '[{"type": "function", "function": {"name": "get_weather", "description": "Get the weather for a city.", "parameters": {
            "type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"], "additionalProperties": false}}}]';
        $requests = $http->requests();
        $this->assertBody('{
            "model": "qwen3",
            "messages": [{"role": "user", "content": "Weather in Paris?"}],
            "stream": false,
            "options": {"temperature": 0.1, "num_predict": 4096},
            "tools": ' . $tools . '
        }', $requests[0]);
        $this->assertBody('{
            "model": "qwen3",
            "messages": [
                {"role": "user", "content": "Weather in Paris?"},
                {"role": "assistant", "content": "", "tool_calls": [
                    {"type": "function", "function": {"index": 0, "name": "get_weather", "arguments": {"city": "Paris"}}}
                ]},
                {"role": "tool", "tool_name": "get_weather", "content": "{\"temp\":18}"}
            ],
            "stream": false,
            "options": {"temperature": 0.1, "num_predict": 4096},
            "tools": ' . $tools . '
        }', $requests[1]);
    }

    public function testImagesTravelAsBase64(): void
    {
        $http = (new FakeTransport())->queueJson($this->answer(['content' => 'A cat.']));

        $this->provider($http)->complete([['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => 'What is this?'],
            ['type' => 'image', 'base64' => 'aGVsbG8=', 'mime' => 'image/png'],
        ]]]);

        $this->assertSame(
            [['role' => 'user', 'content' => 'What is this?', 'images' => ['aGVsbG8=']]],
            $http->lastRequest()->json()['messages']
        );
    }

    public function testStreamParsesChunkedNdjson(): void
    {
        $body = json_encode(['message' => ['role' => 'assistant', 'content' => 'Hel'], 'done' => false]) . "\n"
            . json_encode(['message' => ['role' => 'assistant', 'content' => 'lo'], 'done' => false]) . "\n"
            . json_encode(['message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'eval_count' => 2]) . "\n";
        $http = (new FakeTransport())->queueStream(str_split($body, 10));

        $chunks = iterator_to_array($this->provider($http)->stream([['role' => 'user', 'content' => 'Hi']]), false);

        $this->assertSame('Hello', implode('', $chunks));
        $this->assertTrue($http->lastRequest()->json()['stream']);
    }

    public function testStreamErrorLineRaises(): void
    {
        $http = (new FakeTransport())->queueStream(['{"error":"an error was encountered while running the model"}' . "\n"]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('an error was encountered while running the model');
        iterator_to_array($this->provider($http)->stream([['role' => 'user', 'content' => 'Hi']]));
    }

    public function testStreamHttpErrorRaisesTheProviderMessage(): void
    {
        $http = (new FakeTransport())->queueStream(['{"error":"model \"nope\" not found, try pulling it first"}'], 404);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('AI provider error (HTTP 404): model "nope" not found');
        iterator_to_array($this->provider($http, ['model' => 'nope'])->stream([['role' => 'user', 'content' => 'Hi']]));
    }
}
