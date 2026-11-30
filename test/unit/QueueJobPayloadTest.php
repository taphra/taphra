<?php

use PHPUnit\Framework\TestCase;
use Taphra\Queue\JobInterface;
use Taphra\Queue\Queue;

final class QueuePayloadTestJob implements JobInterface
{
    public static $ran = [];
    public static function handle(int $id): bool { self::$ran[] = $id; return true; }
    public function instanceMethod(): bool { return true; }
    protected static function hidden(): bool { return true; }
    public static function __callStatic($n, $a) { return true; }
}

final class QueuePayloadNotAJob
{
    public static function handle(): bool { return true; }
}

/**
 * queue:work and Queue::processJobs() only run job classes: a payload can
 * never name a plain PHP function or an arbitrary class method.
 */
class QueueJobPayloadTest extends TestCase
{
    public function testJobClassStaticMethodIsAccepted(): void
    {
        $callable = Queue::resolveJobCallable(['class' => '\\' . QueuePayloadTestJob::class, 'method' => 'handle']);
        $this->assertSame([QueuePayloadTestJob::class, 'handle'], $callable);
        $this->assertTrue(call_user_func_array($callable, [7]));
        $this->assertSame([7], QueuePayloadTestJob::$ran);
    }

    public function testEmailJobIsAccepted(): void
    {
        $this->assertSame([\Taphra\Email::class, 'processQueue'], Queue::resolveJobCallable(['class' => 'Email', 'method' => 'processQueue']));
        $this->assertSame([\Taphra\Email::class, 'processQueue'], Queue::resolveJobCallable(['class' => \Taphra\Email::class, 'method' => 'processQueue']));
    }

    /** @return array<string, array{0: array}> */
    public static function refusedPayloads(): array
    {
        return [
            'bare function'          => [['method' => 'phpinfo']],
            'bare function, empty class' => [['class' => '', 'method' => 'system', 'params' => ['id']]],
            'other class'            => [['class' => QueuePayloadNotAJob::class, 'method' => 'handle']],
            'framework class'        => [['class' => \Taphra\Security::class, 'method' => 'cleanXSS']],
            'other Email method'     => [['class' => \Taphra\Email::class, 'method' => 'send']],
            'instance method'        => [['class' => QueuePayloadTestJob::class, 'method' => 'instanceMethod']],
            'protected method'       => [['class' => QueuePayloadTestJob::class, 'method' => 'hidden']],
            'magic method'           => [['class' => QueuePayloadTestJob::class, 'method' => '__callStatic']],
            'missing method'         => [['class' => QueuePayloadTestJob::class, 'method' => 'nope']],
            'bad class name'         => [['class' => '../x', 'method' => 'handle']],
            'array method'           => [['class' => QueuePayloadTestJob::class, 'method' => ['x']]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedPayloads')]
    public function testOtherPayloadsAreRefused(array $msg): void
    {
        $this->expectException(\Throwable::class);
        Queue::resolveJobCallable($msg);
    }

    public function testEmailQueuePayloadNamesTheFrameworkClass(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/taphra/src/Email.php');
        $this->assertStringContainsString("'class'  => self::class", $src);
    }
}
