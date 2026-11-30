<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Dev\Commands\UpgradePrepCommand;

/**
 * upgrade:prep replaced X.Y.Z before the heading placeholder "X.Y.0 → X.Y.Z",
 * so every new note started "Upgrade Guide: X.Y.0 → <new>". It also took
 * docs/upgrade from its own location, which is vendor/ once installed.
 */
class UpgradePrepCommandFixTest extends TestCase
{
    private string $root;
    private string $docs;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tphr-upgrade-prep-fix-' . bin2hex(random_bytes(4));
        $this->docs = $this->root . '/docs/upgrade';
        mkdir($this->docs, 0777, true);
        copy(dirname(__DIR__, 2) . '/docs/upgrade/TEMPLATE.md', $this->docs . '/TEMPLATE.md');
        file_put_contents($this->docs . '/.current-version', "1.0.0\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->docs . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->docs);
        rmdir($this->root . '/docs');
        rmdir($this->root);
    }

    public function testTheNewNoteNamesBothVersionsInItsHeading(): void
    {
        $tester = new CommandTester(new UpgradePrepCommand([$this->docs]));
        $this->assertSame(0, $tester->execute(['version' => '1.1.0']), $tester->getDisplay());

        $note = (string) file_get_contents($this->docs . '/1.0.0-1.1.0.md');
        $this->assertStringContainsString('# Upgrade Guide: 1.0.0 → 1.1.0', $note);
        $this->assertStringContainsString('version: "1.1.0"', $note);
        $this->assertStringNotContainsString('X.Y', $note);
        $this->assertSame('1.1.0', trim((string) file_get_contents($this->docs . '/.current-version')));
    }

    public function testAMissingDocsFolderIsReportedWithThePlacesLookedIn(): void
    {
        $missing = $this->root . '/no-such-project/docs/upgrade';
        $tester  = new CommandTester(new UpgradePrepCommand([$missing]));
        $this->assertSame(1, $tester->execute(['version' => '1.1.0']));
        $this->assertStringContainsString('No docs/upgrade folder found. Looked in: ' . $missing, $tester->getDisplay());
    }
}
