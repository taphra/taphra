<?php

require_once __DIR__ . '/Support/AiProviderTestCase.php';

use Taphra\Ai\AgentLoop;
use Taphra\Ai\AiException;
use Taphra\Ai\AiStructuredOutputException;
use Taphra\Ai\Http\FakeTransport;
use Taphra\Ai\OpenAiProvider;
use Taphra\Ai\StructuredOutput;

/**
 * OpenAiProvider against recorded Chat Completions and Responses API answers: the exact request
 * bodies per model family and API, tool loops, usage, and streaming. No network.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai')]
class AiOpenAiProviderTest extends AiProviderTestCase
{
    private function provider(FakeTransport $http, array $config = []): OpenAiProvider
    {
        return (new OpenAiProvider($config + ['api_key' => 'sk-test']))->withTransport($http);
    }

    private function chatAnswer(array $message, string $finish = 'stop', array $usage = []): array
    {
        return [
            'id'      => 'chatcmpl-1',
            'object'  => 'chat.completion',
            'choices' => [['index' => 0, 'message' => $message + ['role' => 'assistant'], 'finish_reason' => $finish]],
            'usage'   => $usage + ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ];
    }

    private function responsesAnswer(array $output, array $extra = []): array
    {
        return $extra + [
            'id'     => 'resp_1',
            'object' => 'response',
            'status' => 'completed',
            'output' => $output,
            'usage'  => ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }

    private function strictPersonSchema(): array
    {
        return $this->personSchema() + ['additionalProperties' => false];
    }

    // ── Chat Completions: structured answers and strict mode ──────────────────

    public function testClassicModelStructuredAnswerOnChatCompletions(): void
    {
        $http = (new FakeTransport())->queueJson($this->chatAnswer(['content' => '{"name":"Alice","age":30}']));

        $result = StructuredOutput::from($this->provider($http, ['temperature' => 0.2]))
            ->schema($this->personSchema())
            ->extract([['role' => 'system', 'content' => 'Return JSON.'], ['role' => 'user', 'content' => 'Extract: Alice, 30']]);

        $this->assertSame(['name' => 'Alice', 'age' => 30], $result);
        $request = $http->lastRequest();
        $this->assertSame('https://api.openai.com/v1/chat/completions', $request->url);
        $this->assertSame('Bearer sk-test', $request->headers['Authorization']);
        // The schema has an open object, which strict mode refuses: strict is off.
        $this->assertBody('{
            "model": "gpt-4o",
            "messages": [{"role": "system", "content": "Return JSON."}, {"role": "user", "content": "Extract: Alice, 30"}],
            "max_tokens": 4096,
            "temperature": 0.2,
            "response_format": {"type": "json_schema", "json_schema": {
                "name": "structured_output",
                "schema": {"type": "object", "properties": {"name": {"type": "string"}, "age": {"type": "integer"}}, "required": ["name", "age"]},
                "strict": false
            }}
        }', $request);
    }

    public function testStrictModeIsOnWhenTheSchemaFitsAndCanBeTurnedOff(): void
    {
        $http = (new FakeTransport())
            ->queueJson($this->chatAnswer(['content' => '{"name":"A","age":1}']))
            ->queueJson($this->chatAnswer(['content' => '{"name":"A","age":1}']));

        $this->provider($http)->withOutputSchema($this->strictPersonSchema())->complete([['role' => 'user', 'content' => 'x']]);
        $this->assertTrue($http->lastRequest()->json()['response_format']['json_schema']['strict']);

        $this->provider($http, ['strict' => false])->withOutputSchema($this->strictPersonSchema())->complete([['role' => 'user', 'content' => 'x']]);
        $this->assertFalse($http->lastRequest()->json()['response_format']['json_schema']['strict']);
    }

    public function testRefusalIsReportedAsTheStopReason(): void
    {
        $http = (new FakeTransport())->queueJson($this->chatAnswer(['content' => null, 'refusal' => 'I cannot help with that.']));

        $this->expectException(AiStructuredOutputException::class);
        $this->expectExceptionMessage('declined');
        $this->provider($http)->withOutputSchema($this->personSchema())->complete([['role' => 'user', 'content' => 'x']]);
    }

    public function testFailedStructuredAnswerCarriesTheResponseAndUsage(): void
    {
        // A refused or off-schema answer was still billed: the exception must let the caller count it.
        $http = (new FakeTransport())->queueJson($this->chatAnswer(['content' => null, 'refusal' => 'No.'], 'stop', ['prompt_tokens' => 42, 'completion_tokens' => 7]));
        try {
            $this->provider($http)->withOutputSchema($this->personSchema())->complete([['role' => 'user', 'content' => 'x']]);
            $this->fail('a refused structured answer did not throw');
        } catch (AiStructuredOutputException $e) {
            $this->assertNotNull($e->response(), 'the exception has no response');
            $usage = $e->usage();
            $this->assertNotNull($usage, 'the exception has no usage');
            $tokens = is_object($usage) && method_exists($usage, 'toArray') ? $usage->toArray() : (array) $usage;
            $this->assertContains(42, array_values($tokens), 'input tokens are missing from the usage');
            $this->assertInstanceOf(AiStructuredOutputException::class, $e->getPrevious());
        }
    }

    // ── Payload per model family ──────────────────────────────────────────────

    public function testReasoningModelOnChatCompletionsGetsMaxCompletionTokensAndNoSampling(): void
    {
        $http = (new FakeTransport())->queueJson($this->chatAnswer(['content' => 'Hi']));

        $this->provider($http, ['model' => 'gpt-5.2', 'api' => 'chat', 'temperature' => 0.2, 'top_p' => 0.5, 'max_tokens' => 2000, 'effort' => 'low'])
            ->complete([['role' => 'user', 'content' => 'Hi']]);

        $this->assertBody('{
            "model": "gpt-5.2",
            "messages": [{"role": "user", "content": "Hi"}],
            "max_completion_tokens": 2000,
            "reasoning_effort": "low"
        }', $http->lastRequest());
    }

    public function testOSeriesModelsAreReasoningModels(): void
    {
        $http = (new FakeTransport())->queueJson($this->chatAnswer(['content' => 'Hi']));

        $this->provider($http, ['model' => 'o4-mini', 'api' => 'chat', 'temperature' => 1])->complete([['role' => 'user', 'content' => 'Hi']]);

        $this->assertBody('{"model": "o4-mini", "messages": [{"role": "user", "content": "Hi"}], "max_completion_tokens": 4096}', $http->lastRequest());
    }

    public function testReasoningModelOnTheOpenAiApiUsesTheResponsesApi(): void
    {
        $http = (new FakeTransport())->queueJson($this->responsesAnswer([
            ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
            ['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'status' => 'completed',
             'content' => [['type' => 'output_text', 'text' => '{"name":"Alice","age":30}', 'annotations' => []]]],
        ], ['usage' => [
            'input_tokens' => 1000, 'input_tokens_details' => ['cached_tokens' => 800],
            'output_tokens' => 300, 'output_tokens_details' => ['reasoning_tokens' => 250],
        ]]));

        $response = $this->provider($http, ['model' => 'gpt-5.2', 'temperature' => 0.7, 'effort' => 'medium'])
            ->withOutputSchema($this->strictPersonSchema())
            ->complete([['role' => 'system', 'content' => 'Return JSON.'], ['role' => 'user', 'content' => 'Extract: Alice, 30']]);

        $this->assertSame(['name' => 'Alice', 'age' => 30], $response['parsed']);
        $this->assertSame('stop', $response['stop_reason']);
        $this->assertSame(1000, $response['usage']['input_tokens']);
        $this->assertSame(800, $response['usage']['cache_read_tokens']);
        $this->assertSame(200, $response['usage']['uncached_input_tokens']);
        $this->assertSame(1000, $response['usage']['total_input_tokens']);
        $this->assertSame(250, $response['usage']['reasoning_tokens']);

        $request = $http->lastRequest();
        $this->assertSame('https://api.openai.com/v1/responses', $request->url);
        $this->assertBody('{
            "model": "gpt-5.2",
            "input": [{"role": "user", "content": "Extract: Alice, 30"}],
            "instructions": "Return JSON.",
            "max_output_tokens": 4096,
            "reasoning": {"effort": "medium"},
            "text": {"format": {
                "type": "json_schema",
                "name": "structured_output",
                "schema": {"type": "object", "properties": {"name": {"type": "string"}, "age": {"type": "integer"}}, "required": ["name", "age"], "additionalProperties": false},
                "strict": true
            }}
        }', $request);
    }

    public function testCompatibleServerKeepsChatCompletions(): void
    {
        $http = (new FakeTransport())->queueJson($this->chatAnswer(['content' => 'Hi']));

        $this->provider($http, ['base_url' => 'http://localhost:8000/v1', 'model' => 'llama-3.3-70b', 'temperature' => 0.3])
            ->complete([['role' => 'user', 'content' => 'Hi']]);

        $request = $http->lastRequest();
        $this->assertSame('http://localhost:8000/v1/chat/completions', $request->url);
        $this->assertBody('{"model": "llama-3.3-70b", "messages": [{"role": "user", "content": "Hi"}], "max_tokens": 4096, "temperature": 0.3}', $request);
    }

    public function testResponsesApiCanBeChosenByConfigAndStoreOffAsksForEncryptedReasoning(): void
    {
        $http = (new FakeTransport())->queueJson($this->responsesAnswer([
            ['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Hi']]],
        ]));

        $response = $this->provider($http, ['base_url' => 'https://gateway.example.com/v1', 'api' => 'responses', 'model' => 'gpt-5-mini', 'store' => false])
            ->complete([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame('Hi', $response['content']);
        $this->assertSame('https://gateway.example.com/v1/responses', $http->lastRequest()->url);
        $this->assertBody('{
            "model": "gpt-5-mini",
            "input": [{"role": "user", "content": "Hi"}],
            "max_output_tokens": 4096,
            "store": false,
            "include": ["reasoning.encrypted_content"]
        }', $http->lastRequest());
    }

    // ── Two-turn tool loops ───────────────────────────────────────────────────

    public function testChatCompletionsToolLoopUsesOpenAiShapes(): void
    {
        $http = (new FakeTransport())
            ->queueJson($this->chatAnswer(['content' => null, 'tool_calls' => [
                ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Paris"}']],
            ]], 'tool_calls'))
            ->queueJson($this->chatAnswer(['content' => 'It is 18 degrees.'], 'stop', [
                'prompt_tokens' => 300, 'prompt_tokens_details' => ['cached_tokens' => 256], 'completion_tokens' => 7,
            ]));

        $result = (new AgentLoop($this->provider($http)))->registerTool($this->weatherTool())->run('Weather in Paris?');

        $this->assertSame('It is 18 degrees.', $result['content']);
        $this->assertSame(256, $result['usage']['cache_read_tokens']);
        $this->assertSame(44, $result['usage']['uncached_input_tokens']);

        $tools = '[{"type": "function", "function": {"name": "get_weather", "description": "Get the weather for a city.", "parameters": {
            "type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"], "additionalProperties": false}}}]';
        $requests = $http->requests();
        $this->assertBody('{
            "model": "gpt-4o",
            "messages": [{"role": "user", "content": "Weather in Paris?"}],
            "max_tokens": 4096,
            "tools": ' . $tools . '
        }', $requests[0]);
        $this->assertBody('{
            "model": "gpt-4o",
            "messages": [
                {"role": "user", "content": "Weather in Paris?"},
                {"role": "assistant", "content": null, "tool_calls": [
                    {"id": "call_1", "type": "function", "function": {"name": "get_weather", "arguments": "{\"city\":\"Paris\"}"}}
                ]},
                {"role": "tool", "tool_call_id": "call_1", "content": "{\"temp\":18}"}
            ],
            "max_tokens": 4096,
            "tools": ' . $tools . '
        }', $requests[1]);
    }

    public function testResponsesToolLoopSendsReasoningItemsBackVerbatim(): void
    {
        $reasoning = ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'gAAA'];
        $call      = ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'get_weather', 'arguments' => '{"city":"Paris"}', 'status' => 'completed'];
        $http      = (new FakeTransport())
            ->queueJson($this->responsesAnswer([$reasoning, $call]))
            ->queueJson($this->responsesAnswer([
                ['type' => 'message', 'id' => 'msg_2', 'role' => 'assistant', 'status' => 'completed',
                 'content' => [['type' => 'output_text', 'text' => 'It is 18 degrees.', 'annotations' => []]]],
            ]));

        $agent  = (new AgentLoop($this->provider($http, ['model' => 'gpt-5.2'])))
            ->registerTool($this->weatherTool())
            ->addProviderTool(['type' => 'web_search']);
        $result = $agent->run('Weather in Paris?');

        $this->assertSame('It is 18 degrees.', $result['content']);

        $tools = '[
            {"type": "function", "name": "get_weather", "description": "Get the weather for a city.", "parameters": {
                "type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"], "additionalProperties": false}, "strict": true},
            {"type": "web_search"}
        ]';
        $requests = $http->requests();
        $this->assertSame('https://api.openai.com/v1/responses', $requests[1]->url);
        $this->assertBody('{
            "model": "gpt-5.2",
            "input": [{"role": "user", "content": "Weather in Paris?"}],
            "max_output_tokens": 4096,
            "tools": ' . $tools . '
        }', $requests[0]);
        $this->assertBody('{
            "model": "gpt-5.2",
            "input": [
                {"role": "user", "content": "Weather in Paris?"},
                {"type": "reasoning", "id": "rs_1", "summary": [], "encrypted_content": "gAAA"},
                {"type": "function_call", "id": "fc_1", "call_id": "call_1", "name": "get_weather", "arguments": "{\"city\":\"Paris\"}", "status": "completed"},
                {"type": "function_call_output", "call_id": "call_1", "output": "{\"temp\":18}"}
            ],
            "max_output_tokens": 4096,
            "tools": ' . $tools . '
        }', $requests[1]);
    }

    public function testResponsesServerToolCallsAreCounted(): void
    {
        $http = (new FakeTransport())->queueJson($this->responsesAnswer([
            ['type' => 'web_search_call', 'id' => 'ws_1', 'status' => 'completed'],
            ['type' => 'web_search_call', 'id' => 'ws_2', 'status' => 'completed'],
            ['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Found it.']]],
        ]));

        $response = $this->provider($http, ['model' => 'gpt-5.2'])->withTools([['type' => 'web_search']])
            ->complete([['role' => 'user', 'content' => 'Search']]);

        $this->assertSame(['web_search_requests' => 2], $response['usage']['server_tool_use']);
        $this->assertSame([['type' => 'web_search']], $http->lastRequest()->json()['tools']);
    }

    public function testResponsesAnswerCutAtTheLimitStopsOnLength(): void
    {
        $http = (new FakeTransport())->queueJson($this->responsesAnswer([], [
            'status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'],
        ]));

        $response = $this->provider($http, ['model' => 'gpt-5.2'])->complete([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('length', $response['stop_reason']);
    }

    // ── Streaming ─────────────────────────────────────────────────────────────

    public function testChatCompletionsStream(): void
    {
        $body = $this->sse([
            ['choices' => [['delta' => ['role' => 'assistant']]]],
            ['choices' => [['delta' => ['content' => 'Hel']]]],
            ['choices' => [['delta' => ['content' => 'lo']]]],
            '[DONE]',
        ]);
        $http = (new FakeTransport())->queueStream(str_split($body, 9));

        $chunks = iterator_to_array($this->provider($http)->stream([['role' => 'user', 'content' => 'Hi']]), false);

        $this->assertSame(['Hel', 'lo'], $chunks);
        $this->assertTrue($http->lastRequest()->json()['stream']);
    }

    public function testResponsesStream(): void
    {
        $body = "event: response.created\n" . $this->sse([['type' => 'response.created', 'response' => ['id' => 'resp_1']]])
            . "event: response.output_text.delta\n" . $this->sse([['type' => 'response.output_text.delta', 'delta' => 'Hel']])
            . "event: response.output_text.delta\n" . $this->sse([['type' => 'response.output_text.delta', 'delta' => 'lo']])
            . "event: response.completed\n" . $this->sse([['type' => 'response.completed', 'response' => ['id' => 'resp_1', 'error' => null]]]);
        $http = (new FakeTransport())->queueStream(str_split($body, 13));

        $chunks = iterator_to_array($this->provider($http, ['model' => 'gpt-5.2'])->stream([['role' => 'user', 'content' => 'Hi']]), false);

        $this->assertSame(['Hel', 'lo'], $chunks);
        $this->assertSame('https://api.openai.com/v1/responses', $http->lastRequest()->url);
    }

    public function testResponsesStreamFailureRaises(): void
    {
        $body = $this->sse([['type' => 'response.failed', 'response' => ['error' => ['code' => 'server_error', 'message' => 'Something broke']]]]);
        $http = (new FakeTransport())->queueStream([$body]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('Something broke');
        iterator_to_array($this->provider($http, ['model' => 'gpt-5.2'])->stream([['role' => 'user', 'content' => 'Hi']]));
    }

    public function testStreamHttpErrorRaisesTheProviderMessage(): void
    {
        $http = (new FakeTransport())->queueStream(['{"error":{"message":"Incorrect API key provided","type":"invalid_request_error"}}'], 401);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('AI provider error (HTTP 401): Incorrect API key provided');
        iterator_to_array($this->provider($http)->stream([['role' => 'user', 'content' => 'Hi']]));
    }
}
