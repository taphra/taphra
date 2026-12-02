<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for #10: the starters declare PHP ^8.2, but
 * `composer create-project` on PHP 8.4 locked packages that need PHP 8.4
 * (symfony/process and symfony/string 8.x), and `composer install` from that
 * lock failed on PHP 8.2 and 8.3. Each starter now sets
 * config.platform.php to the lowest PHP version it supports, so Composer
 * resolves the lock for that version whatever PHP runs it.
 *
 * The end-to-end check (create on 8.4, install on 8.2) needs Docker and
 * network access; it is described in docs/deployment.md and was run by hand.
 */
#[Group('unit')]
class StarterPlatformFixTest extends TestCase
{
    /** @return array<string, array{0: string}> starter name => [path to its composer.json] */
    public static function starters(): array
    {
        $out = [];
        foreach (glob(dirname(__DIR__, 2) . '/templates/*/composer.json') as $file) {
            $out[basename(dirname($file))] = [$file];
        }
        return $out;
    }

    public function testThereAreFourStarters(): void
    {
        $this->assertSame(['ai-chat', 'api-starter', 'mcp-server', 'skeleton'], array_keys(self::starters()));
    }

    #[DataProvider('starters')]
    public function testThePlatformIsTheLowestSupportedPhp(string $file): void
    {
        $manifest = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('^8.2', $manifest['require']['php']);
        $this->assertSame('8.2.0', $manifest['config']['platform']['php'] ?? null, 'config.platform.php pins the lock to PHP 8.2');
    }
}
