<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\Builder\AppBuilder;
use Taphra\Ai\Builder\TokenTracker;

require_once __DIR__ . '/BuilderTestSupport.php';

/**
 * AppBuilder::iterate() context trimming: the context is trimmed once when
 * it grows past the threshold, tokens are then counted from the trimmed
 * context (so the next requests are not trimmed again), the trimmed run's
 * own answer is returned, and the syntax self-correct step still runs.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('ai-builder')]
class AppBuilderFixTest extends TestCase
{
    private BuilderFixture $fx;

    protected function setUp(): void
    {
        $this->fx = new BuilderFixture();
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    /** Content of the last message the provider got in one call. */
    private static function lastMessage(array $call): string
    {
        $messages = $call['messages'];
        return (string) ($messages[count($messages) - 1]['content'] ?? '');
    }

    public function testContextIsTrimmedOnceThenCountedFromTheTrimmedContext(): void
    {
        $tracker  = new TokenTracker();
        $provider = new ScriptedProvider([
            ScriptedProvider::text('First answer.'),
            ScriptedProvider::text('Second answer.'),
        ]);
        $builder = new AppBuilder($provider, $tracker, $this->fx->root, fn() => true);
        $tracker->add(90_000, 0);   // a long session so far

        $first  = $builder->iterate('first request');
        $second = $builder->iterate('second request');

        $this->assertCount(2, $provider->calls);
        $this->assertStringStartsWith('Session context trimmed', self::lastMessage($provider->calls[0]));
        $this->assertStringEndsWith('Continue with: first request', self::lastMessage($provider->calls[0]));
        $this->assertSame('second request', self::lastMessage($provider->calls[1]));

        $this->assertSame('First answer.', $first['content']);
        $this->assertSame('Second answer.', $second['content']);
    }

    public function testSyntaxSelfCorrectRunsAfterATrimmedIteration(): void
    {
        $tracker  = new TokenTracker();
        $path     = 'app/Controllers/BrokenController.class.php';
        $provider = new ScriptedProvider([
            ScriptedProvider::toolCalls([['create_file', ['path' => $path, 'content' => "<?php\nclass BrokenController {\n"]]]),
            ScriptedProvider::text('Written.'),
            ScriptedProvider::toolCalls([['create_file', ['path' => $path, 'content' => "<?php\nclass BrokenController {}\n"]]]),
            ScriptedProvider::text('Fixed.'),
        ]);
        $builder = new AppBuilder($provider, $tracker, $this->fx->root, fn() => true);
        $reported = [];
        $builder->onValidationError(function (array $errors) use (&$reported): void {
            $reported[] = $errors;
        });
        $tracker->add(90_000, 0);

        $result = $builder->iterate('add a controller');

        $this->assertCount(1, $reported);
        $this->assertStringContainsString('BrokenController.class.php', $reported[0][0]);
        $this->assertSame('Fixed.', $result['content']);
        $this->assertSame("<?php\nclass BrokenController {}\n", file_get_contents($this->fx->root . '/' . $path));
    }
}
