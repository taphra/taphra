<?php

use PHPUnit\Framework\TestCase;
use Taphra\Console\Commands\MakePolicyCommand;

/**
 * `make:policy User` wrote view(mixed $user, mixed $user): a parameter named
 * twice, so the generated file did not compile. The record parameter is now
 * $record when the resource name is taken ($user) or not allowed ($this).
 */
class MakePolicyCommandFixTest extends TestCase
{
    private function stub(string $name): string
    {
        return (new ReflectionMethod(MakePolicyCommand::class, 'stub'))->invoke(new MakePolicyCommand(), $name, $name . 'Policy', 'App');
    }

    private function assertCompiles(string $source): void
    {
        $file = tempnam(sys_get_temp_dir(), 'policy-fix');
        file_put_contents($file, $source);
        try {
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        } finally {
            unlink($file);
        }
        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function testUserPolicyCompiles(): void
    {
        $source = $this->stub('User');

        $this->assertStringContainsString('public function update(mixed $user, mixed $record): bool', $source);
        $this->assertCompiles($source);
    }

    public function testThisPolicyCompiles(): void
    {
        $this->assertCompiles($this->stub('This'));
    }

    public function testOtherResourcesKeepTheirName(): void
    {
        $source = $this->stub('Post');

        $this->assertStringContainsString('public function delete(mixed $user, mixed $post): bool', $source);
        $this->assertCompiles($source);
    }
}
