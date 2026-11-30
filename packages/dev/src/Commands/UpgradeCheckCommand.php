<?php
namespace Taphra\Dev\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Dev\UpgradeDocs;

/**
 * upgrade:check — display upgrade notes between versions.
 *
 * Usage:
 *   php taphra upgrade:check              # all notes after installed version
 *   php taphra upgrade:check --from=1.0.0 # explicitly set the "installed" version
 *   php taphra upgrade:check --list       # list all available upgrade notes
 *   php taphra upgrade:check --breaking   # show only breaking-change notes
 *
 * The notes are read from the project's docs/upgrade when it has one (the
 * framework repository), else from the installed taphra/taphra package's
 * (see UpgradeDocs).
 */
class UpgradeCheckCommand extends Command
{
    protected static $defaultName = 'upgrade:check';

    /** @var list<string>|null */
    private ?array $docsDirs;

    /**
     * @param list<string>|null $docsDirs docs/upgrade folders to read, first existing
     *        one wins; null for the project's, then the framework package's
     *        (UpgradeDocs::candidates(true)).
     */
    public function __construct(?array $docsDirs = null)
    {
        $this->docsDirs = $docsDirs;
        parent::__construct();
    }

    /** Declare the command name, its description and the --from, --to, --list and --breaking options. */
    protected function configure(): void
    {
        $this
            ->setName('upgrade:check')
            ->setDescription('Show upgrade notes between framework versions')
            ->addOption('from',     null, InputOption::VALUE_REQUIRED, 'Your current installed version (default: reads .current-version)')
            ->addOption('to',       null, InputOption::VALUE_REQUIRED, 'Target version (default: latest available)')
            ->addOption('list',     null, InputOption::VALUE_NONE,     'List all available upgrade notes')
            ->addOption('breaking', null, InputOption::VALUE_NONE,     'Show only notes that contain breaking changes');
    }

    /**
     * Print the upgrade notes in the --from/--to range (or list them all with
     * --list) and a warning line when any of them has breaking changes.
     * Fails only when no docs/upgrade folder is found (the places looked in
     * are printed); no notes is a success.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $folders = $this->docsDirs ?? UpgradeDocs::candidates(true);
        $docsDir = UpgradeDocs::find($folders);
        if ($docsDir === null) {
            $output->writeln('<error>' . OutputFormatter::escape(UpgradeDocs::notFound($folders)) . '</error>');
            if ($this->docsDirs === null) {
                // .gitattributes keeps docs/ out of the dist archive Composer installs by default.
                $output->writeln('<comment>taphra/taphra installed from its dist archive has no docs/ folder; composer install --prefer-source keeps it.</comment>');
            }
            return Command::FAILURE;
        }

        $notes = $this->loadNotes($docsDir);

        if (empty($notes)) {
            $output->writeln('<comment>No upgrade notes found in docs/upgrade/.</comment>');
            return Command::SUCCESS;
        }

        // --list mode
        if ($input->getOption('list')) {
            return $this->listNotes($notes, $output);
        }

        $currentVersion = $this->resolveCurrentVersion($input, $docsDir);
        $targetVersion  = $input->getOption('to') ?? $this->latestVersion($notes);
        $breakingOnly   = (bool) $input->getOption('breaking');

        $relevant = $this->filterNotes($notes, $currentVersion, $targetVersion, $breakingOnly);

        if (empty($relevant)) {
            $output->writeln('<info>No upgrade notes found for this version range.</info>');
            if ($breakingOnly) {
                $output->writeln('<comment>(No breaking changes between these versions.)</comment>');
            }
            return Command::SUCCESS;
        }

        $output->writeln('');
        $output->writeln(sprintf(
            '<info>Upgrade notes: %s → %s</info>%s',
            $currentVersion,
            $targetVersion,
            $breakingOnly ? ' <comment>[breaking changes only]</comment>' : ''
        ));
        $output->writeln(str_repeat('─', 60));

        foreach ($relevant as $note) {
            $this->renderNote($note, $output);
        }

        $breakingCount = count(array_filter($relevant, fn($n) => $n['breaking']));
        if ($breakingCount > 0) {
            $output->writeln('');
            $output->writeln(sprintf(
                '<error> ⚠  %d breaking change%s in this upgrade range </error>',
                $breakingCount,
                $breakingCount > 1 ? 's' : ''
            ));
        }

        return Command::SUCCESS;
    }

    /**
     * Print one line per note: breaking marker, version hop and release date.
     *
     * @param list<array<string, mixed>> $notes as built by loadNotes()
     */
    private function listNotes(array $notes, OutputInterface $output): int
    {
        $output->writeln('');
        $output->writeln('<info>Available upgrade notes:</info>');
        $output->writeln('');

        foreach ($notes as $note) {
            $breaking = $note['breaking'] ? '<error> BREAKING </error>' : '<comment>         </comment>';
            $output->writeln(sprintf(
                '  %s  <info>%s → %s</info>  (%s)',
                $breaking,
                $note['from'],
                $note['to'],
                $note['released'] ?? 'unreleased'
            ));
        }

        $output->writeln('');
        return Command::SUCCESS;
    }

    /**
     * Print one note's heading and its Markdown body, without the front matter.
     *
     * @param array<string, mixed> $note as built by loadNotes()
     */
    private function renderNote(array $note, OutputInterface $output): void
    {
        $breaking = $note['breaking'] ? ' <error>[BREAKING]</error>' : '';
        $output->writeln('');
        $output->writeln(sprintf('<comment>%s → %s%s</comment>', $note['from'], $note['to'], $breaking));

        $body = preg_replace('/^---\s*\n.*?\n---\s*\n/s', '', $note['body']);
        $lines = explode("\n", trim($body));
        foreach ($lines as $line) {
            $output->writeln('  ' . $line);
        }
        $output->writeln(str_repeat('─', 60));
    }

    /**
     * Read every <from>-<to>.md note in $docsDir (other .md files are
     * skipped), sorted by target version.
     *
     * @return list<array{from: string, to: string, file: string, body: string, breaking: bool, released: mixed}>
     */
    private function loadNotes(string $docsDir): array
    {
        $notes = [];
        $files = glob($docsDir . DIRECTORY_SEPARATOR . '*.md');

        if (!$files) {
            return [];
        }

        foreach ($files as $file) {
            $basename = basename($file, '.md');
            if (!preg_match('/^(\d+\.\d+\.\d+)-(\d+\.\d+\.\d+)$/', $basename, $m)) {
                continue;
            }

            $body  = file_get_contents($file);
            $meta  = $this->parseFrontMatter($body);

            $notes[] = [
                'from'     => $m[1],
                'to'       => $m[2],
                'file'     => $file,
                'body'     => $body,
                'breaking' => isset($meta['breaking']) && $meta['breaking'] === true,
                'released' => $meta['released'] ?? null,
            ];
        }

        usort($notes, fn($a, $b) => version_compare($a['to'], $b['to']));

        return $notes;
    }

    /**
     * Read the simple "key: value" lines of a note's YAML front matter
     * (quotes stripped, true/false turned into booleans). Not a full YAML parser.
     *
     * @return array<string, string|bool> empty when the note has no front matter
     */
    private function parseFrontMatter(string $content): array
    {
        if (!preg_match('/^---\s*\n(.*?)\n---\s*\n/s', $content, $m)) {
            return [];
        }

        $meta = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (!preg_match('/^\s*(\w+)\s*:\s*(.+)$/', $line, $pair)) {
                continue;
            }
            $key   = $pair[1];
            $value = trim($pair[2], '"\'');
            if ($value === 'true') {
                $value = true;
            } elseif ($value === 'false') {
                $value = false;
            }
            $meta[$key] = $value;
        }

        return $meta;
    }

    /**
     * The notes that start at or after $from and end at or before $to,
     * optionally only those marked breaking.
     *
     * @param  list<array<string, mixed>> $notes
     * @return list<array<string, mixed>>
     */
    private function filterNotes(array $notes, string $from, string $to, bool $breakingOnly): array
    {
        return array_values(array_filter($notes, function ($note) use ($from, $to, $breakingOnly) {
            $inRange = version_compare($note['from'], $from, '>=')
                    && version_compare($note['to'],   $to,   '<=');
            if (!$inRange) {
                return false;
            }
            if ($breakingOnly && !$note['breaking']) {
                return false;
            }
            return true;
        }));
    }

    /** The --from option, else the version in .current-version, else 0.0.0. */
    private function resolveCurrentVersion(InputInterface $input, string $docsDir): string
    {
        if ($input->getOption('from')) {
            return trim($input->getOption('from'));
        }

        $currentFile = $docsDir . '/.current-version';
        if (is_file($currentFile)) {
            return trim(file_get_contents($currentFile));
        }

        return '0.0.0';
    }

    /**
     * The target version of the last note (notes are sorted), or 0.0.0 when there are none.
     *
     * @param list<array<string, mixed>> $notes
     */
    private function latestVersion(array $notes): string
    {
        if (empty($notes)) {
            return '0.0.0';
        }
        $last = end($notes);
        return $last['to'];
    }
}
