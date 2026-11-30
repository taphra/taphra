<?php
namespace Taphra\Dev\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Dev\UpgradeDocs;

/**
 * upgrade:prep — scaffold a new upgrade note file and bump the version pointer.
 *
 * Usage:
 *   php taphra upgrade:prep 3.1.0
 *
 * What it does:
 *   1. Reads docs/upgrade/.current-version
 *   2. Copies TEMPLATE.md → docs/upgrade/1.0.0-1.1.0.md with placeholders filled
 *   3. Bumps docs/upgrade/.current-version → 3.1.0
 *   4. Prints a reminder to update composer.json and Application::VERSION
 *
 * docs/upgrade is the one in the project's root (see UpgradeDocs), never the
 * installed framework package's copy in vendor/.
 */
class UpgradePrepCommand extends Command
{
    protected static $defaultName = 'upgrade:prep';

    /** @var list<string>|null */
    private ?array $docsDirs;

    /**
     * @param list<string>|null $docsDirs docs/upgrade folders to use, first existing
     *        one wins; null for the project's own (UpgradeDocs::candidates(false)).
     */
    public function __construct(?array $docsDirs = null)
    {
        $this->docsDirs = $docsDirs;
        parent::__construct();
    }

    /** Declare the command name, its description and the required version argument. */
    protected function configure(): void
    {
        $this
            ->setName('upgrade:prep')
            ->setDescription('Scaffold a new upgrade note and bump the version pointer')
            ->addArgument('version', InputArgument::REQUIRED, 'New version (e.g. 3.1.0)');
    }

    /**
     * Create docs/upgrade/<current>-<new>.md from TEMPLATE.md (or the built-in
     * template), leaving an existing note untouched, then write the new
     * version to .current-version and print the remaining release steps.
     * Fails when the version is not MAJOR.MINOR.PATCH or not above the
     * current one, or when there is no docs/upgrade folder (the places looked
     * in are printed).
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $newVersion = trim($input->getArgument('version'));

        if (!preg_match('/^\d+\.\d+\.\d+$/', $newVersion)) {
            $output->writeln('<error>Version must be in semver format: MAJOR.MINOR.PATCH</error>');
            return Command::FAILURE;
        }

        $folders = $this->docsDirs ?? UpgradeDocs::candidates(false);
        $docsDir = UpgradeDocs::find($folders);
        if ($docsDir === null) {
            $output->writeln('<error>' . OutputFormatter::escape(UpgradeDocs::notFound($folders)) . '</error>');
            return Command::FAILURE;
        }
        $currentFile  = $docsDir . '/.current-version';
        $templateFile = $docsDir . '/TEMPLATE.md';

        $currentVersion = is_file($currentFile) ? trim(file_get_contents($currentFile)) : 'unknown';

        if (version_compare($newVersion, $currentVersion, '<=')) {
            $output->writeln("<error>New version {$newVersion} must be greater than current {$currentVersion}</error>");
            return Command::FAILURE;
        }

        // Create the upgrade note from the template
        $upgradeFile = $docsDir . "/{$currentVersion}-{$newVersion}.md";

        if (is_file($upgradeFile)) {
            $output->writeln("<comment>Upgrade note already exists: {$upgradeFile}</comment>");
        } else {
            $template = is_file($templateFile)
                ? file_get_contents($templateFile)
                : $this->defaultTemplate();

            // The heading placeholder first: it contains X.Y.Z, which would
            // otherwise be replaced inside it and leave "X.Y.0 → <new>".
            $today   = date('Y-m-d');
            $content = str_replace(
                ['X.Y.0 → X.Y.Z', 'X.Y.Z', 'YYYY-MM-DD'],
                ["{$currentVersion} → {$newVersion}", $newVersion, $today],
                $template
            );

            file_put_contents($upgradeFile, $content);
            $output->writeln("<info>Created:</info> docs/upgrade/{$currentVersion}-{$newVersion}.md");
        }

        // Bump the version pointer
        file_put_contents($currentFile, $newVersion . PHP_EOL);
        $output->writeln("<info>Bumped:</info>  docs/upgrade/.current-version → {$newVersion}");

        // Reminders
        $output->writeln('');
        $output->writeln('<comment>Next steps:</comment>');
        $output->writeln("  1. Edit <info>docs/upgrade/{$currentVersion}-{$newVersion}.md</info> with real changes");
        $output->writeln('  2. Set <info>Application::VERSION</info> = \'' . $newVersion . '\'  in taphra/src/Console/Application.php');
        $output->writeln('  3. Set <info>"version": "' . $newVersion . '"</info>  in composer.json');
        $output->writeln('  4. Commit everything and tag: <info>git tag v' . $newVersion . '</info>');

        return Command::SUCCESS;
    }

    /** The upgrade note template used when docs/upgrade/TEMPLATE.md is missing. */
    private function defaultTemplate(): string
    {
        return <<<'MD'
---
version: "X.Y.Z"
released: "YYYY-MM-DD"
breaking: false
php_min: "8.2"
---

# Upgrade Guide: X.Y.0 → X.Y.Z

## TL;DR

<!-- One-sentence summary of the most important change in this release. -->

---

## Breaking Changes

<!-- Describe each breaking change. Remove section if none. -->

---

## New Features

<!-- Describe new features. -->

---

## Deprecations

| Deprecated | Replacement | Remove in |
|---|---|---|

---

## Other Notes

<!-- Caveats, migration tips, anything else. -->
MD;
    }
}
