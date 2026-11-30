<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Dev\Commands\UpgradeCheckCommand;
use Taphra\Dev\UpgradeDocs;

/**
 * upgrade:check took docs/upgrade from its own location: dirname(__DIR__, 4),
 * which is the repository root in this repository but vendor/ once taphra/dev
 * is installed through Composer, so an app never found the framework's notes.
 */
class UpgradeCheckCommandFixTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        // An app installed through Composer: its own root has no docs/upgrade,
        // the framework package in vendor/ has the notes.
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tphr-upgrade-check-fix-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/app/vendor/taphra/taphra/docs/upgrade', 0777, true);
        file_put_contents($this->tmp . '/app/vendor/taphra/taphra/docs/upgrade/.current-version', "1.0.0\n");
        file_put_contents(
            $this->tmp . '/app/vendor/taphra/taphra/docs/upgrade/1.0.0-1.1.0.md',
            "---\nversion: \"1.1.0\"\nbreaking: true\n---\n\n# Upgrade Guide: 1.0.0 → 1.1.0\n\nRename the cache key setting.\n"
        );
    }

    protected function tearDown(): void
    {
        $docs = $this->tmp . '/app/vendor/taphra/taphra/docs/upgrade';
        foreach (['.current-version', '1.0.0-1.1.0.md'] as $file) {
            if (is_file("$docs/$file")) {
                unlink("$docs/$file");
            }
        }
        foreach (['/app/vendor/taphra/taphra/docs/upgrade', '/app/vendor/taphra/taphra/docs', '/app/vendor/taphra/taphra', '/app/vendor/taphra', '/app/vendor', '/app', ''] as $dir) {
            rmdir($this->tmp . $dir);
        }
    }

    public function testTheFrameworkPackagesNotesAreFoundWhenTheAppHasNone(): void
    {
        $folders = UpgradeDocs::folders($this->tmp . '/app', $this->tmp . '/app/vendor/taphra/taphra');
        $this->assertSame(realpath($this->tmp . '/app/vendor/taphra/taphra/docs/upgrade'), UpgradeDocs::find($folders));

        $tester = new CommandTester(new UpgradeCheckCommand($folders));
        $this->assertSame(0, $tester->execute([]), $tester->getDisplay());
        $this->assertStringContainsString('Rename the cache key setting.', $tester->getDisplay());
        $this->assertStringContainsString('1 breaking change in this upgrade range', $tester->getDisplay());
    }

    public function testInThisRepositoryTheProjectsOwnFolderComesFirst(): void
    {
        $candidates = UpgradeDocs::candidates(true);
        $this->assertSame(realpath(dirname(__DIR__, 2) . '/docs/upgrade'), UpgradeDocs::find($candidates));
        foreach ($candidates as $folder) {
            $this->assertStringNotContainsString(DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'docs', $folder);
        }
    }

    public function testNoFolderFoundIsReportedWithThePlacesLookedIn(): void
    {
        $missing = UpgradeDocs::folders($this->tmp . '/elsewhere');
        $tester  = new CommandTester(new UpgradeCheckCommand($missing));
        $this->assertSame(1, $tester->execute([]));
        $this->assertStringContainsString('No docs/upgrade folder found. Looked in: ' . $missing[0], $tester->getDisplay());
    }
}
