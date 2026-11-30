<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AiConfig;
use Taphra\Ai\AiException;
use Taphra\Ai\Http\FakeTransport;
use Taphra\Ai\OllamaProvider;

/**
 * app/tmp/Log/ai.log: usage and errors by default; the prompts and answers
 * (personal data, often) only with logging.payloads: true.
 */
#[Group('unit')]
#[Group('ai')]
class AiRequestLogTest extends TestCase
{
    private array $saved;
    private string $log;

    protected function setUp(): void
    {
        $this->saved = AiConfig::snapshot();
        $this->log   = APP_TMP_PATH . '/Log/ai.log';
        @unlink($this->log);
    }

    protected function tearDown(): void
    {
        AiConfig::restore($this->saved);
        @unlink($this->log);
    }

    public function testByDefaultUsageIsLoggedButNotThePromptOrTheAnswer(): void
    {
        $this->useConfig([]);
        $this->provider()->complete([['role' => 'user', 'content' => 'my phone is 555-0100']]);

        $entry = $this->lastEntry();
        $this->assertSame('llama3', $entry['model']);
        $this->assertArrayHasKey('usage', $entry);
        $this->assertArrayNotHasKey('request', $entry);
        $this->assertArrayNotHasKey('response', $entry);
        $this->assertStringNotContainsString('555-0100', (string) file_get_contents($this->log));
        $this->assertStringNotContainsString('the answer', (string) file_get_contents($this->log));
    }

    public function testErrorsAreLogged(): void
    {
        $this->useConfig([]);
        $http = (new FakeTransport())->queueJson(['error' => 'model not found'], 404);

        try {
            (new OllamaProvider([]))->withTransport($http)->complete([['role' => 'user', 'content' => 'x']]);
            $this->fail('the provider error must be thrown');
        } catch (AiException $e) {
            // expected
        }

        $this->assertStringContainsString('model not found', $this->lastEntry()['error'] ?? '');
    }

    public function testPayloadsAreLoggedOnlyWhenAskedFor(): void
    {
        $this->useConfig(['payloads' => true, 'redact_fields' => ['api_key', 'authorization']]);
        $this->provider()->complete([['role' => 'user', 'content' => 'my phone is 555-0100']]);

        $entry = $this->lastEntry();
        $this->assertSame('my phone is 555-0100', $entry['request']['messages'][0]['content']);
        $this->assertSame('the answer', $entry['response']['message']['content']);
    }

    public function testLoggingCanBeTurnedOff(): void
    {
        $this->useConfig(['enabled' => false]);
        $this->provider()->complete([['role' => 'user', 'content' => 'x']]);

        $this->assertFileDoesNotExist($this->log);
    }

    private function useConfig(array $logging): void
    {
        AiConfig::restore(['config' => ['default_provider' => 'ollama', 'logging' => $logging], 'resolver' => null]);
    }

    private function provider(): OllamaProvider
    {
        $http = (new FakeTransport())->queueJson([
            'model'             => 'llama3',
            'message'           => ['role' => 'assistant', 'content' => 'the answer'],
            'done'              => true,
            'done_reason'       => 'stop',
            'prompt_eval_count' => 12,
            'eval_count'        => 9,
        ]);
        return (new OllamaProvider([]))->withTransport($http);
    }

    private function lastEntry(): array
    {
        $this->assertFileExists($this->log);
        $lines = array_filter(explode("\n", (string) file_get_contents($this->log)));
        return json_decode((string) end($lines), true);
    }
}
