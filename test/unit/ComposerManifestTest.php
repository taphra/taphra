<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The root composer.json describes the framework package that apps install.
 */
#[Group('unit')]
class ComposerManifestTest extends TestCase
{
    /** @return array<string, mixed> */
    private function manifest(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);
    }

    public function testSymfonyProcessIsARunTimeDependency(): void
    {
        // AppBuilder, BuildReceipt, RunCommandTool and AiFixCommand use it, so a
        // composer install --no-dev must still have it.
        $this->assertArrayHasKey('symfony/process', $this->manifest()['require']);
        $this->assertArrayNotHasKey('symfony/process', $this->manifest()['require-dev'] ?? []);
    }

    public function testTheSampleAppIsNotAutoloadedIntoInstalledApps(): void
    {
        // Apps use the App\ namespace themselves; the framework's own sample
        // app and test app must only be autoloaded in this repository.
        $psr4 = $this->manifest()['autoload']['psr-4'] ?? [];
        $this->assertNotEmpty($psr4);
        foreach (array_keys($psr4) as $prefix) {
            $this->assertStringStartsWith('Taphra\\', $prefix, 'only the framework namespace is autoloaded');
        }
        $this->assertArrayNotHasKey('classmap', $this->manifest()['autoload']);
    }
}
