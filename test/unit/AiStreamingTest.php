<?php

require_once __DIR__ . '/Support/AiProviderTestCase.php';

use Taphra\Ai\AiException;
use Taphra\Ai\AnthropicProvider;
use Taphra\Ai\FallbackProvider;
use Taphra\Ai\Http\FakeTransport;
use Taphra\Ai\OpenAiProvider;

/**
 * Streaming through a fake chunked transport: output reaches the caller chunk by chunk, and
 * FallbackProvider moves on only when a provider fails before it produced any output.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai')]
class AiStreamingTest extends AiProviderTestCase
{
    private function textEvent(string $text): string
    {
        return $this->sse([['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]]]);
    }

    public function testTextReachesTheCallerBeforeTheResponseIsComplete(): void
    {
        $sent   = 0;
        $source = (function () use (&$sent) {
            foreach (['Hel', 'lo', ' world'] as $text) {
                $sent++;
                yield $this->textEvent($text);
            }
        })();
        $http   = (new FakeTransport())->queueStream($source);
        $stream = (new AnthropicProvider(['api_key' => 'k']))->withTransport($http)
            ->stream([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame('Hel', $stream->current());
        $this->assertSame(1, $sent, 'Only the first chunk may have been read when the first text arrives.');
        $stream->next();
        $this->assertSame('lo', $stream->current());
        $this->assertSame(2, $sent);
    }

    public function testFallbackMovesOnWhenTheFirstProviderFailsBeforeAnyOutput(): void
    {
        $first  = (new FakeTransport())->queueStream(['{"error":{"type":"overloaded_error","message":"Overloaded"}}'], 529);
        $second = (new FakeTransport())->queueStream([$this->sse([
            ['choices' => [['delta' => ['content' => 'From the second']]]],
            '[DONE]',
        ])]);

        $fallback = new FallbackProvider([
            (new AnthropicProvider(['api_key' => 'k']))->withTransport($first),
            (new OpenAiProvider(['api_key' => 'k']))->withTransport($second),
        ]);

        $chunks = iterator_to_array($fallback->stream([['role' => 'user', 'content' => 'Hi']]), false);

        $this->assertSame(['From the second'], $chunks);
        $this->assertCount(1, $first->requests());
        $this->assertCount(1, $second->requests());
    }

    public function testFallbackMovesOnWhenTheFirstProviderCannotConnect(): void
    {
        $first  = (new FakeTransport())->queueConnectionError('Could not resolve host');
        $second = (new FakeTransport())->queueStream([$this->sse([['choices' => [['delta' => ['content' => 'ok']]]]])]);

        $fallback = new FallbackProvider([
            (new OpenAiProvider(['api_key' => 'k']))->withTransport($first),
            (new OpenAiProvider(['api_key' => 'k']))->withTransport($second),
        ]);

        $this->assertSame(['ok'], iterator_to_array($fallback->stream([['role' => 'user', 'content' => 'Hi']]), false));
    }

    public function testFallbackDoesNotMoveOnOnceOutputHasStarted(): void
    {
        $first  = (new FakeTransport())->queueStream([
            $this->textEvent('Partial'),
            "event: error\n" . $this->sse([['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Broken']]]),
        ]);
        $second = (new FakeTransport())->queueStream([$this->sse([['choices' => [['delta' => ['content' => 'never']]]]])]);

        $fallback = new FallbackProvider([
            (new AnthropicProvider(['api_key' => 'k']))->withTransport($first),
            (new OpenAiProvider(['api_key' => 'k']))->withTransport($second),
        ]);

        $seen = [];
        try {
            foreach ($fallback->stream([['role' => 'user', 'content' => 'Hi']]) as $chunk) {
                $seen[] = $chunk;
            }
            $this->fail('A failure after output must be thrown.');
        } catch (AiException $e) {
            $this->assertStringContainsString('Broken', $e->getMessage());
        }
        $this->assertSame(['Partial'], $seen);
        $this->assertCount(0, $second->requests());
    }

    public function testFallbackThrowsTheLastErrorWhenEveryProviderFails(): void
    {
        $fallback = new FallbackProvider([
            (new OpenAiProvider(['api_key' => 'k']))->withTransport((new FakeTransport())->queueStream(['{"error":{"message":"first"}}'], 500)),
            (new OpenAiProvider(['api_key' => 'k']))->withTransport((new FakeTransport())->queueStream(['{"error":{"message":"second"}}'], 503)),
        ]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('second');
        iterator_to_array($fallback->stream([['role' => 'user', 'content' => 'Hi']]));
    }
}
