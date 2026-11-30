<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Cache\Cache;
use Taphra\Console\Commands\CacheClearCommand;

/**
 * `cache:clear --tag=x` printed "Clearing cache entries with tag: x" and then
 * cleared the whole cache. No cache backend keeps tags, so --tag is now
 * refused: nothing is cleared and the command fails.
 */
class CacheClearCommandFixTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>}> */
    public static function tagInputs(): array
    {
        return [
            'with a tag'       => [['--tag' => 'posts']],
            'without a value'  => [['--tag' => null]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tagInputs')]
    public function testTagIsRefusedAndNothingIsCleared(array $input): void
    {
        $cache = Cache::getInstance();
        $key   = 'cache-clear-fix-' . bin2hex(random_bytes(4));
        $cache->write($key, 'kept', 60);

        try {
            $tester = new CommandTester(new CacheClearCommand());
            $code   = $tester->execute($input);

            $this->assertSame(Command::FAILURE, $code);
            $this->assertStringContainsString('--tag is not supported', $tester->getDisplay());
            $this->assertStringContainsString('Nothing was cleared', $tester->getDisplay());
            $this->assertSame('kept', $cache->read($key));
        } finally {
            $cache->delete($key);
        }
    }
}
