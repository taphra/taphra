<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\AiConfig;
use Taphra\Ai\AiTool;
use Taphra\Ai\Http\HttpRequest;

/**
 * Base for provider tests: no request logging, no retry delay, and helpers to check the exact
 * request body a provider sends through a FakeTransport.
 */
abstract class AiProviderTestCase extends TestCase
{
    private array $savedConfig = [];

    protected function setUp(): void
    {
        $this->savedConfig = AiConfig::snapshot();
        AiConfig::restore(['config' => [
            'logging'       => ['enabled' => false],
            'rate_limiting' => ['retry_attempts' => 1, 'retry_base_delay_ms' => 0],
        ]]);
    }

    protected function tearDown(): void
    {
        AiConfig::restore($this->savedConfig);
    }

    /**
     * Assert the request body is exactly $expectedJson: same keys in the same order, same
     * types, and {} kept apart from [].
     */
    protected function assertBody(string $expectedJson, HttpRequest $request): void
    {
        $expected = json_decode($expectedJson);
        $this->assertNotNull($expected, 'The expected JSON in the test is not valid JSON.');
        $this->assertSame(json_encode($expected), $request->body);
    }

    /**
     * Chunks of an SSE body, each "data:" event given as an array.
     *
     * @param list<array|string> $events
     */
    protected function sse(array $events): string
    {
        $out = '';
        foreach ($events as $event) {
            $out .= 'data: ' . (is_string($event) ? $event : json_encode($event)) . "\n\n";
        }
        return $out;
    }

    protected function weatherTool(): AiTool
    {
        return new class extends AiTool {
            public function name(): string        { return 'get_weather'; }
            public function description(): string { return 'Get the weather for a city.'; }
            public function inputSchema(): array
            {
                return [
                    'type'                 => 'object',
                    'properties'           => ['city' => ['type' => 'string']],
                    'required'             => ['city'],
                    'additionalProperties' => false,
                ];
            }
            public function execute(array $params) { return ['temp' => 18]; }
        };
    }

    protected function clockTool(): AiTool
    {
        return new class extends AiTool {
            public function name(): string        { return 'get_time'; }
            public function description(): string { return 'Get the current time.'; }
            public function inputSchema(): array  { return []; }
            public function execute(array $params) { return '12:00'; }
        };
    }

    protected function personSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => ['name' => ['type' => 'string'], 'age' => ['type' => 'integer']],
            'required'   => ['name', 'age'],
        ];
    }
}
