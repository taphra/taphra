<?php
namespace Taphra;

use Taphra\Migration\StateBackend\MigrationStateBackendInterface;
use Taphra\Migration\StateBackend\FileStateBackend;
use Taphra\Migration\StateBackend\DatabaseStateBackend;

/*

Taphra (https://github.com/taphra/taphra)

*/

// ── Migration engine ──────────────────────────────────────────────────────────

/**
 * Database migration engine.
 *
 * Manages a collection of migration files stored in `app/Migrations/`.
 * Each file defines an up (apply) and down (revert) operation which may
 * be expressed as either a raw SQL string or a PHP method.
 *
 * Usage (Symfony Console — preferred):
 *   php taphra migrate              # run all pending up-migrations
 *   php taphra migrate:up [id]      # run up to a specific migration ID
 *   php taphra migrate:down [id]    # roll back to a specific ID
 *   php taphra migrate:rollback     # roll back the last migration (highest ID, then folder order)
 *   php taphra migrate:reset        # roll back all, then run all
 *   php taphra migrate:status       # show ran / pending migrations
 *   php taphra make:migration <desc># scaffold a new migration file
 *
 * Usage (legacy CLI):
 *   php taphra migration up         # same as `migrate`
 *   php taphra migration down       # roll back one step
 *   php taphra migration down reset # roll back all
 *   php taphra migration create ... # scaffold a new migration file
 *   php taphra migration state      # show current state
 *
 * State backend
 * ─────────────
 * Which backend is used depends on `app/Config/migrations.yml`:
 *
 *   state.backend: file       (default — JSON file, backward-compatible)
 *   state.backend: database   (SQL table — recommended for teams)
 *   state.backend: redis      (Redis hash — ephemeral / doc-only stacks)
 *
 * Migration file naming
 * ─────────────────────
 * New files are named with a timestamp ID by default:
 *   migration_20240301120000_CreateUsersTable.php
 *
 * Legacy sequential IDs (migration_1_..., migration_2_...) continue to
 * work; the `id_format` config key controls what `make:migration` emits.
 *
 * More migration folders
 * ──────────────────────
 * A Composer package (or the app) adds folders next to app/Migrations/, each
 * under a name: `paths:` in migrations.yml, or Migration::addPath() from a
 * service provider. Every command covers all of them. Migrations run in ID
 * order across the folders; for the same ID the app's runs first, then the
 * other folders in the order they were added. Each folder keeps its own
 * state (migration_state.<name>.json, or the table <table>_<name>), so files
 * with the same name in two folders never clash; their classes may live in
 * a namespace (`namespace Acme\Blog\Migrations;`) so they can both load.
 *
 * @see app/Config/migrations.yml
 */
class Migration
{
    /** @var array Command-line arguments (first element is the sub-command). */
    private $args = [];

    /** @var MigrationStateBackendInterface Resolved state backend. */
    private $stateBackend;

    /** @var array Loaded configuration from migrations.yml. */
    private $config = [];

    /** @var \Taphra\Logger\AbstractLogger */
    private $logger;

    /** @var bool When true, describe what would run without executing anything. */
    private $dryRun = false;

    /** @var int[] IDs of migrations performed in the current run (for summary). */
    private $migrationsPerformed = [];

    /** @var array<string, string> The folders addPath() added: name => folder, in the order added. */
    private static $addedPaths = [];

    /** @var array<string, string>|null The extra folders of this run, name => folder with a trailing separator (see sources()). */
    private $sources = null;

    /** @var array<string, MigrationStateBackendInterface> The state of each extra folder, by name (see backendFor()). */
    private $sourceBackends = [];

    // ── More migration folders ────────────────────────────────────────────────

    /**
     * Add a folder of migrations, such as a Composer package's, to the ones
     * that `php taphra migrate`, `migrate:down`, `migrate:rollback`,
     * `migrate:reset` and `migrate:status` cover. Call it from the package's
     * service provider (the console boots the providers before a command
     * runs), or from app/bootstrap.php:
     *
     *   Migration::addPath('acme_blog', dirname(__DIR__) . '/migrations');
     *
     * The folder holds files named like the app's (migration_<id>_<Description>.php).
     * The name keeps the folder's state apart from the app's: the file
     * backend writes migration_state.<name>.json next to the app's state
     * file, the database backend uses the table <table>_<name>. A file with
     * the same name as one in another folder is a different migration; give
     * the folder's classes a namespace so both can be loaded in one run.
     * Folders listed under `paths:` in migrations.yml come before the ones
     * added here, and a relative folder starts at the project root.
     *
     * Adding the same name and folder again does nothing. No native return
     * type, so that a subclass's own static addPath() stays compatible.
     *
     * @param  string $name  Lower-case letters, digits and underscores, starting with a letter, at
     *                       most 40 characters; not "app".
     * @param  string $path  The folder of the migration files.
     * @return void
     * @throws \InvalidArgumentException  For a bad name, an empty folder path, or a name already added
     *                                    for another folder.
     */
    public static function addPath(string $name, string $path)
    {
        self::assertFolderName($name, 'Migration::addPath()');
        $folder = rtrim($path, '/\\');
        if ($folder === '') {
            throw new \InvalidArgumentException("Migration::addPath(): the folder of '{$name}' is empty.");
        }
        if (isset(self::$addedPaths[$name])) {
            if (!self::sameFolder(self::$addedPaths[$name], $folder)) {
                throw new \InvalidArgumentException(
                    "Migration::addPath(): the name '{$name}' is already used for " . self::$addedPaths[$name] . '.'
                );
            }
            return;
        }
        self::$addedPaths[$name] = $folder;
    }

    /**
     * Check the name of a migration folder (see addPath()).
     *
     * @param  string $name   The name to check.
     * @param  string $where  Where it comes from, for the error message.
     * @throws \InvalidArgumentException  When the name is not allowed.
     */
    private static function assertFolderName(string $name, string $where): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name) !== 1 || $name === 'app') {
            throw new \InvalidArgumentException(
                "{$where}: '{$name}' cannot name a migration folder. Use lower-case letters, digits and underscores, "
                . 'starting with a letter, at most 40 characters (not "app"), such as "acme_blog".'
            );
        }
    }

    /** Whether two folder paths are the same folder (compared by real path when both exist). */
    private static function sameFolder(string $a, string $b): bool
    {
        return (realpath($a) ?: rtrim($a, '/\\')) === (realpath($b) ?: rtrim($b, '/\\'));
    }

    /**
     * A folder path from migrations.yml or addPath(): an absolute path as it
     * is, a relative one from the project root (ROOT_PATH) when there is one.
     */
    private static function resolveFolder(string $folder): string
    {
        $isAbsolute = str_starts_with($folder, '/') || str_starts_with($folder, '\\')
            || preg_match('~^[A-Za-z]:[\\\\/]~', $folder) === 1;
        if (!$isAbsolute && defined('ROOT_PATH')) {
            return rtrim((string) ROOT_PATH, '/\\') . DIRECTORY_SEPARATOR . $folder;
        }
        return $folder;
    }

    /**
     * The extra migration folders of this run, in order: `paths:` from
     * migrations.yml, then the folders addPath() added. Empty for an app
     * with app/Migrations/ only, which then works exactly as before.
     *
     * @return array<string, string>  name => folder, with a trailing separator
     * @throws \InvalidArgumentException  For a bad name, a missing folder, the app's own folder, one name
     *                                    for two folders, or one folder under two names.
     */
    private function sources(): array
    {
        if ($this->sources !== null) {
            return $this->sources;
        }
        $configured = $this->config['paths'] ?? [];
        if (!is_array($configured)) {
            throw new \InvalidArgumentException('migrations.yml: "paths" maps names to folders, such as "acme_blog: vendor/acme/blog/migrations".');
        }
        $folders = [];
        foreach ($configured as $name => $folder) {
            self::assertFolderName((string) $name, 'migrations.yml paths');
            if (!is_string($folder) || trim($folder) === '') {
                throw new \InvalidArgumentException("migrations.yml paths: '{$name}' needs a folder.");
            }
            $folders[] = [(string) $name, self::resolveFolder($folder)];
        }
        foreach (self::$addedPaths as $name => $folder) {
            $folders[] = [$name, self::resolveFolder($folder)];
        }

        $appFolder = realpath($this->getMigrationsPath());
        $sources   = [];
        $names     = [];
        foreach ($folders as [$name, $folder]) {
            $real = realpath($folder);
            if ($real === false || !is_dir($real)) {
                throw new \InvalidArgumentException("The migration folder '{$name}' does not exist: {$folder}");
            }
            if ($appFolder !== false && $real === $appFolder) {
                throw new \InvalidArgumentException("The migration folder '{$name}' is the app's own migration folder: {$folder}");
            }
            if (isset($sources[$name])) {
                if ($sources[$name] !== $real . DIRECTORY_SEPARATOR) {
                    throw new \InvalidArgumentException("The migration folder name '{$name}' is used for two folders: " . rtrim($sources[$name], DIRECTORY_SEPARATOR) . " and {$real}");
                }
                continue;
            }
            if (isset($names[$real])) {
                throw new \InvalidArgumentException("The migration folder {$real} is added twice, as '{$names[$real]}' and '{$name}'.");
            }
            $names[$real]   = $name;
            $sources[$name] = $real . DIRECTORY_SEPARATOR;
        }
        return $this->sources = $sources;
    }

    /**
     * The state backend of a folder: the app's for '' (app/Migrations/),
     * else one of the folder's own, of the same kind as the app's (the file
     * migration_state.<name>.json next to the app's state file, or the table
     * <table>_<name> on the same connection).
     *
     * @param  string $source  '' for the app's folder, else the folder's name.
     * @return MigrationStateBackendInterface
     */
    private function backendFor(string $source): MigrationStateBackendInterface
    {
        if ($source === '') {
            return $this->stateBackend;
        }
        if (!isset($this->sourceBackends[$source])) {
            if (($this->config['state']['backend'] ?? 'file') === 'database') {
                $cfg = $this->config['state']['database'] ?? [];
                $this->sourceBackends[$source] = DatabaseStateBackend::fromConnectionKey(
                    $cfg['connection'] ?? 'app_master',
                    ($cfg['table'] ?? 'schema_migrations') . '_' . $source
                );
            } else {
                $appState = $this->appStatePath($this->config['state']['file'] ?? []);
                $this->sourceBackends[$source] = new FileStateBackend(
                    (string) preg_replace('/(\.json)?$/', '.' . $source . '$1', $appState, 1)
                );
            }
        }
        return $this->sourceBackends[$source];
    }

    // ── Public entry point ────────────────────────────────────────────────────

    /**
     * Static entry point called by all Symfony Console commands.
     *
     * Strips the optional `--dry-run` flag before routing to the matching
     * private method, then returns any string output for the caller to
     * display.
     *
     * @param  array       $args  e.g. ['up'], ['down', '20240301120000'], ['create', 'add', 'users']
     * @return string|null
     */
    public static function console(array $args): ?string
    {
        $object = new self($args);
        return $object->run();
    }

    // ── Constructor ───────────────────────────────────────────────────────────

    /**
     * Set up the engine: parse flags, load config, resolve state backend,
     * and validate that the requested sub-command exists.
     *
     * @param array $args Raw argument list from the CLI dispatcher.
     * @throws MigrationMethodNotFoundException When an unknown sub-command is given.
     */
    private function __construct(array $args)
    {
        // Extract --dry-run so it never confuses the sub-command dispatcher.
        $pos = array_search('--dry-run', $args);
        if ($pos !== false) {
            $this->dryRun = true;
            array_splice($args, $pos, 1);
        }

        $this->args   = array_values($args);
        $this->config = $this->loadConfig();
        $this->stateBackend = $this->resolveStateBackend($this->config);
        $this->logger = Logger::getInstance('migration');

        $this->throwIfInvalidRequestMethod();
    }

    // ── Routing ───────────────────────────────────────────────────────────────

    /**
     * Validate that the requested sub-command maps to a known method.
     *
     * @throws MigrationMethodNotFoundException
     */
    private function throwIfInvalidRequestMethod(): void
    {
        $method = $this->resolveMethodName();
        if (!method_exists($this, $method)) {
            throw new MigrationMethodNotFoundException(
                "Unknown migration command: " . ($this->args[0] ?? '(none)')
            );
        }
    }

    /**
     * Map the first CLI argument to the corresponding private method name.
     *
     * @return string
     */
    private function resolveMethodName(): string
    {
        if (empty($this->args)) {
            return 'migrateHelp';
        }
        $map = [
            'up'       => 'migrateUp',
            'down'     => 'migrateDown',
            'rollback' => 'migrateRollback',
            'reset'    => 'migrateReset',
            'create'   => 'migrateCreate',
            'state'    => 'migrateState',
            'status'   => 'migrateState',
            'help'     => 'migrateHelp',
        ];
        return $map[$this->args[0]] ?? 'migrateHelp';
    }

    /**
     * Dispatch to the resolved sub-command method.
     *
     * @return string|null
     */
    private function run(): ?string
    {
        $method = $this->resolveMethodName();
        return $this->{$method}();
    }

    // ── Sub-commands ──────────────────────────────────────────────────────────

    /**
     * Display the help text listing all available sub-commands.
     *
     * @return string
     */
    private function migrateHelp(): string
    {
        return implode("\n", [
            '',
            'Taphra Migration, available commands:',
            '',
            '  php taphra migrate                   Run all pending up-migrations',
            '  php taphra migrate:up [id]            Migrate up to a specific ID',
            '  php taphra migrate:down [id]          Roll back to a specific ID',
            '  php taphra migrate:rollback           Roll back the last migration',
            '  php taphra migrate:reset              Roll back all, then run all',
            '  php taphra migrate:status             Show migration state',
            '  php taphra make:migration <desc>      Scaffold a new migration file',
            '',
            '  Add --dry-run to any command to preview without executing.',
            '',
        ]);
    }

    /**
     * Run all pending up-migrations (or up to a specific ID).
     *
     * Respects `--dry-run`: prints what would run without modifying state
     * or executing any SQL.
     *
     * @return string Summary message.
     */
    private function migrateUp(): string
    {
        $migrations = $this->getAllMigrationsOrThrow();
        $targetId   = isset($this->args[1]) && is_numeric($this->args[1])
                        ? (int) $this->args[1]
                        : null;
        $ran        = [];
        foreach ($this->ranMigrations() as $done) {
            $ran[$done['source'] . '|' . $done['id']] = true;
        }
        $batch      = $this->currentBatch() + 1;

        $this->migrationsPerformed = [];
        $this->beforeMigrate();

        // Every folder's migrations, in ID order (see getAllMigrations()).
        foreach ($migrations as $migration) {
            $id = $migration['id'];
            // Skip already-ran migrations.
            if (isset($ran[$migration['source'] . '|' . $id])) {
                continue;
            }
            // Respect an explicit target ceiling.
            if ($targetId !== null && $id > $targetId) {
                break;
            }

            $obj   = $this->loadMigrationObject($migration);
            $label = self::migrationLabel($migration['source'], $id);
            echo ($this->dryRun
                ? "[DRY RUN] Would run UP migration {$label}: {$migration['description']}\n"
                : "Running UP migration {$label}: {$migration['description']}\n"
            );

            if ($this->performUpMigration($obj, $id, $migration['description'], $batch, $this->backendFor($migration['source']))) {
                $this->migrationsPerformed[] = $id;
            } else {
                $this->afterMigrate();
                return "Migration {$label} failed, stopping.";
            }
        }

        $this->afterMigrate();

        $count = count($this->migrationsPerformed);
        $dryTag = $this->dryRun ? ' (dry run, nothing changed)' : '';

        return $count > 0
            ? "{$count} up migration(s) performed{$dryTag}.\n" . $this->buildStateDisplay()
            : "No pending up-migrations.\n" . $this->buildStateDisplay();
    }

    /**
     * Roll back migrations down to (but not including) a target ID.
     *
     * With no target: rolls back one step (the most recently run migration).
     * With `reset` as the target: rolls back all migrations.
     *
     * @return string Summary message.
     */
    private function migrateDown(): string
    {
        $files = [];
        foreach ($this->getAllMigrationsOrThrow() as $migration) {
            $files[$migration['source'] . '|' . $migration['id']] = $migration;
        }
        $ran = $this->ranMigrations();

        if (empty($ran)) {
            return "No migrations have been run, nothing to roll back.\n" . $this->buildStateDisplay();
        }

        $rawTarget = $this->args[1] ?? '';

        if ($rawTarget === 'reset') {
            $targetId = 0;
        } elseif ($rawTarget === '' ) {
            // Default: roll back only the single most recent migration
            // (the last in ID order across the folders).
            $targetId = null;
        } elseif (is_numeric($rawTarget)) {
            $targetId = (int) $rawTarget;
        } else {
            throw new MigrationBadMigrationIdentifierException(
                "Invalid migration identifier: {$rawTarget}"
            );
        }

        // Roll back all IDs strictly greater than $targetId, highest first.
        if ($targetId === null) {
            $last       = $ran[count($ran) - 1];
            $toRollback = (count($ran) >= 2 || $last['id'] > 0) ? [$last] : [];
        } else {
            $toRollback = array_reverse(array_values(array_filter($ran, function ($done) use ($targetId) {
                return $done['id'] > $targetId;
            })));
        }

        $this->migrationsPerformed = [];
        $this->beforeMigrate();

        foreach ($toRollback as $done) {
            $id    = $done['id'];
            $label = self::migrationLabel($done['source'], $id);
            if (!isset($files[$done['source'] . '|' . $id])) {
                echo "Warning: migration file for ID {$label} not found, skipping.\n";
                continue;
            }
            $migration = $files[$done['source'] . '|' . $id];
            $obj = $this->loadMigrationObject($migration);
            echo ($this->dryRun
                ? "[DRY RUN] Would run DOWN migration {$label}: {$migration['description']}\n"
                : "Running DOWN migration {$label}: {$migration['description']}\n"
            );

            if ($this->performDownMigration($obj, $id, $this->backendFor($done['source']))) {
                $this->migrationsPerformed[] = $id;
            } else {
                $this->afterMigrate();
                return "Rollback of migration {$label} failed, stopping.";
            }
        }

        $this->afterMigrate();

        $count  = count($this->migrationsPerformed);
        $dryTag = $this->dryRun ? ' (dry run, nothing changed)' : '';

        return $count > 0
            ? "{$count} down migration(s) performed{$dryTag}.\n" . $this->buildStateDisplay()
            : "No migrations to roll back.\n" . $this->buildStateDisplay();
    }

    /**
     * Roll back one migration: the last one that ran in run order (the
     * highest ID; for the same ID, the folder added last), not a whole
     * batch. It is migrateDown() without a target.
     *
     * @return string Summary message.
     */
    private function migrateRollback(): string
    {
        if ($this->ranMigrations() === []) {
            return "No migrations have been run, nothing to roll back.\n";
        }

        // migrateDown() with no target rolls back the last migration only.
        $this->args = ['rollback'];
        return $this->migrateDown();
    }

    /**
     * Roll back all migrations and then run all of them again.
     *
     * Useful for refreshing a development database from scratch.
     *
     * @return string Summary message.
     */
    private function migrateReset(): string
    {
        // Down all.
        $this->args = ['down', 'reset'];
        $downResult = $this->migrateDown();

        echo $downResult . "\n";

        // Up all.
        $this->args = ['up'];
        return $this->migrateUp();
    }

    /**
     * Display a table of all migrations showing their ran / pending status.
     *
     * @return string Formatted state summary.
     */
    private function migrateState(): string
    {
        return $this->buildStateDisplay(true);
    }

    /**
     * Scaffold a new migration file in the migrations directory.
     *
     * The generated filename embeds either a Unix timestamp (default) or the
     * next sequential integer, depending on the `id_format` config key.
     *
     * @return string Path of the created file.
     */
    private function migrateCreate(): string
    {
        $migrationsPath = $this->getMigrationsPath();

        if (!is_dir($migrationsPath)) {
            mkdir($migrationsPath, 0755, true);
        }

        $id          = $this->generateNextId();
        $description = $this->buildFilenameDescription();
        $filename    = sprintf('migration_%s_%s.php', $id, $description);
        $fullPath    = $migrationsPath . $filename;

        $template = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'Migration.tpl');
        $class    = $this->classNameFromFilename($filename);
        $content  = str_replace('{{CLASSNAME}}', $class, $template);

        file_put_contents($fullPath, $content);

        return "Created migration file: {$filename}";
    }

    // ── Migration file discovery ───────────────────────────────────────────────

    /**
     * Return the absolute path to the migrations directory (trailing slash included).
     *
     * Falls back to `APP_PATH/Migrations/` when not set in config.
     *
     * @return string
     */
    private function getMigrationsPath(): string
    {
        if (!empty($this->config['path'])) {
            return rtrim($this->config['path'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }
        return defined('APP_PATH')
            ? APP_PATH . DIRECTORY_SEPARATOR . 'Migrations' . DIRECTORY_SEPARATOR
            : '';
    }

    /**
     * Scan the migrations directory and return a map of ID → file metadata.
     *
     * @return array<int, array{filename: string, description: string}>
     *               Keys are integer migration IDs.
     */
    private function getMigrationFileList(): array
    {
        return $this->scanFolder($this->getMigrationsPath());
    }

    /**
     * The migration files of one folder, as getMigrationFileList() returns them.
     *
     * @param  string $path  The folder, with a trailing separator.
     * @return array<int, array{filename: string, description: string}>
     */
    private function scanFolder(string $path): array
    {
        $files = [];

        foreach (glob($path . 'migration_[0-9]*_*.php') ?: [] as $fullPath) {
            $filename = basename($fullPath);
            $parsed   = $this->parseMigrationFilename($filename);
            if ($parsed !== null) {
                $files[$parsed['id']] = [
                    'filename'    => $filename,
                    'description' => $parsed['description'],
                ];
            }
        }

        return $files;
    }

    /**
     * Every migration of the app's folder and of the extra folders
     * (sources()), in the order they run: by ID, and for the same ID the
     * app's first, then the extra folders in their order.
     *
     * @return list<array{source: string, id: int, filename: string, description: string, dir: string}>
     *         source is '' for app/Migrations/, else the folder's name; dir ends with a separator.
     */
    private function getAllMigrations(): array
    {
        $folders = ['' => $this->getMigrationsPath()] + $this->sources();
        $order   = array_flip(array_keys($folders));
        $list    = [];
        foreach ($folders as $source => $dir) {
            foreach ($this->scanFolder($dir) as $id => $file) {
                $list[] = ['source' => (string) $source, 'id' => $id] + $file + ['dir' => $dir];
            }
        }
        usort($list, static fn (array $a, array $b): int => [$a['id'], $order[$a['source']]] <=> [$b['id'], $order[$b['source']]]);
        return $list;
    }

    /**
     * getAllMigrations(), or an exception when no folder has a migration.
     *
     * @return list<array{source: string, id: int, filename: string, description: string, dir: string}>
     * @throws MigrationNoFilesFoundForConnectionException
     */
    private function getAllMigrationsOrThrow(): array
    {
        $migrations = $this->getAllMigrations();
        if (empty($migrations)) {
            throw new MigrationNoFilesFoundForConnectionException(
                'No migration files found in: ' . implode(', ', array_merge([$this->getMigrationsPath()], array_values($this->sources())))
            );
        }
        return $migrations;
    }

    /**
     * The migrations that ran, from the state of every folder, in the
     * order getAllMigrations() runs them.
     *
     * @return list<array{source: string, id: int}>
     */
    private function ranMigrations(): array
    {
        $order = array_flip(array_merge([''], array_keys($this->sources())));
        $ran   = [];
        foreach (array_keys($order) as $source) {
            foreach ($this->backendFor((string) $source)->getRanIds() as $id) {
                $ran[] = ['source' => (string) $source, 'id' => (int) $id];
            }
        }
        usort($ran, static fn (array $a, array $b): int => [$a['id'], $order[$a['source']]] <=> [$b['id'], $order[$b['source']]]);
        return $ran;
    }

    /** The highest batch number in the state of every folder (0 when nothing ran). */
    private function currentBatch(): int
    {
        $batch = $this->stateBackend->getCurrentBatch();
        foreach (array_keys($this->sources()) as $source) {
            $batch = max($batch, $this->backendFor($source)->getCurrentBatch());
        }
        return $batch;
    }

    /** How the output names a migration: its ID, followed by the folder's name for an extra folder. */
    private static function migrationLabel(string $source, int $id): string
    {
        return $source === '' ? (string) $id : "{$id} ({$source})";
    }

    /**
     * Parse a migration filename into its numeric ID and description parts.
     *
     * Accepts both legacy sequential IDs (e.g. `migration_1_CreateUsers.php`)
     * and timestamp IDs (e.g. `migration_20240301120000_CreateUsers.php`).
     *
     * @param  string     $filename  Bare filename (no path).
     * @return array{id: int, description: string}|null  Null on parse failure.
     */
    private function parseMigrationFilename(string $filename): ?array
    {
        if (!preg_match('/^migration_(\d+)_(.+)\.php$/', $filename, $m)) {
            return null;
        }
        return ['id' => (int) $m[1], 'description' => $m[2]];
    }

    // ── Migration execution ───────────────────────────────────────────────────

    /**
     * Load a migration file and return an instance of its class.
     *
     * The class is Migrate_<file name without .php>, in the namespace the
     * file declares, if any. A class of that name already loaded from
     * another file (a file of the same name in another folder, without a
     * namespace) is refused with a clear message instead of a fatal error.
     *
     * @param  array{source: string, id: int, filename: string, description: string, dir: string} $migration
     *         An entry of getAllMigrations().
     * @return object                        Instance of the migration class.
     * @throws MigrationMissingMigrationFileException
     * @throws MigrationClassMustBeNamedAsFollowsException
     */
    private function loadMigrationObject(array $migration): object
    {
        $filename = $migration['filename'];
        $fullPath = $migration['dir'] . $filename;
        if (!is_file($fullPath)) {
            throw new MigrationMissingMigrationFileException('Migration ID: ' . self::migrationLabel($migration['source'], $migration['id']));
        }

        $class     = $this->classNameFromFilename($filename);
        $namespace = self::fileNamespace((string) file_get_contents($fullPath));
        if ($namespace !== '') {
            $class = $namespace . '\\' . $class;
        }
        if (class_exists($class, false)) {
            $declaredIn = (new \ReflectionClass($class))->getFileName();
            if ($declaredIn !== false && realpath($declaredIn) !== realpath($fullPath)) {
                throw new MigrationClassMustBeNamedAsFollowsException(
                    "Migration class {$class} in {$fullPath} is already declared in {$declaredIn}. "
                    . 'Give the migrations of one of the folders a namespace (namespace Acme\\Blog\\Migrations;).'
                );
            }
        }
        require_once $fullPath;

        if (!class_exists($class)) {
            throw new MigrationClassMustBeNamedAsFollowsException(
                "Expected class: {$class} in file: {$filename}"
            );
        }

        return new $class();
    }

    /**
     * The namespace a PHP file declares first, or '' for none. Read with
     * PHP's tokenizer when it is there (`<?php namespace X;` on one line, a
     * declare() before it, comments), else with a pattern for the usual
     * layout of one statement per line.
     *
     * @param  string $code  The file's content.
     * @return string        The namespace, without leading backslash.
     */
    private static function fileNamespace(string $code): string
    {
        if (function_exists('token_get_all')) {
            $tokens = token_get_all($code);
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || $token[0] !== T_NAMESPACE) {
                    continue;
                }
                $name = '';
                for ($j = $i + 1, $n = count($tokens); $j < $n; $j++) {
                    $t = $tokens[$j];
                    if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }
                    if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                        $name .= $t[1];
                        continue;
                    }
                    break;
                }
                return ltrim($name, '\\');
            }
            return '';
        }
        return preg_match('/^\s*(?:<\?php\s+)?(?:declare\s*\([^)]*\)\s*;\s*)?namespace\s+([A-Za-z_][A-Za-z0-9_\\\\]*)\s*[;{]/m', $code, $m) === 1
            ? $m[1]
            : '';
    }

    /**
     * Execute the up direction of a single migration.
     *
     * Supports both the property-based style (`$up` SQL string + `$connection`)
     * and the method-based style (`up($args)`).  Calls `beforeUp` / `afterUp`
     * hooks when they exist.  In dry-run mode only prints the SQL / note.
     *
     * @param  object $obj         Migration class instance.
     * @param  int    $id          Migration ID (used to update state).
     * @param  string $description Human-readable label.
     * @param  int    $batch       Batch number to record in state.
     * @param  MigrationStateBackendInterface|null $backend  The state of the migration's folder; null for the app's.
     * @return bool                True on success, false on failure.
     */
    private function performUpMigration(object $obj, int $id, string $description, int $batch, ?MigrationStateBackendInterface $backend = null): bool
    {
        if ($this->dryRun) {
            $hasSql = property_exists($obj, 'up') && $obj->up !== '';
            echo '  ' . ($hasSql ? 'SQL: ' . trim($obj->up) : '(calls up() method)') . "\n";
            return true;
        }

        if (method_exists($obj, 'beforeUp')) {
            $obj->beforeUp($this->args);
        }

        try {
            if (property_exists($obj, 'up') && $obj->up !== ''
                && property_exists($obj, 'connection') && $obj->connection !== '') {
                $conn = SqlDatabaseConnection::load($obj->connection);
                $conn->execute($obj->up);
            } elseif (method_exists($obj, 'up')) {
                $obj->up($this->args);
            }
        } catch (TaphraException $e) {
            echo 'Error: ' . $e->getMessage() . "\n";
            return false;
        }

        ($backend ?? $this->stateBackend)->markRan($id, $description, $batch);

        if (method_exists($obj, 'afterUp')) {
            $obj->afterUp($this->args);
        }

        return true;
    }

    /**
     * Execute the down direction of a single migration.
     *
     * Mirrors `performUpMigration`: supports property (`$down` SQL string)
     * and method (`down($args)`) styles, with `beforeDown` / `afterDown` hooks.
     *
     * @param  object $obj  Migration class instance.
     * @param  int    $id   Migration ID (removed from state on success).
     * @param  MigrationStateBackendInterface|null $backend  The state of the migration's folder; null for the app's.
     * @return bool         True on success, false on failure.
     */
    private function performDownMigration(object $obj, int $id, ?MigrationStateBackendInterface $backend = null): bool
    {
        if ($this->dryRun) {
            $hasSql = property_exists($obj, 'down') && $obj->down !== '';
            echo '  ' . ($hasSql ? 'SQL: ' . trim($obj->down) : '(calls down() method)') . "\n";
            return true;
        }

        if (method_exists($obj, 'beforeDown')) {
            $obj->beforeDown($this->args);
        }

        try {
            if (property_exists($obj, 'down') && $obj->down !== ''
                && property_exists($obj, 'connection') && $obj->connection !== '') {
                $conn = SqlDatabaseConnection::load($obj->connection);
                $conn->execute($obj->down);
            } elseif (method_exists($obj, 'down')) {
                $obj->down($this->args);
            }
        } catch (TaphraException $e) {
            echo 'Error: ' . $e->getMessage() . "\n";
            return false;
        }

        ($backend ?? $this->stateBackend)->markRolledBack($id);

        if (method_exists($obj, 'afterDown')) {
            $obj->afterDown($this->args);
        }

        return true;
    }

    // ── Hooks ─────────────────────────────────────────────────────────────────

    /**
     * Called once before any migrations are run in a batch.
     * Override in a subclass to add custom pre-migration logic.
     */
    protected function beforeMigrate(): void
    {
        $this->log('Starting migrations', 'MIGRATION_START');
    }

    /**
     * Called once after all migrations in a batch have been processed.
     * Override in a subclass to add custom post-migration logic.
     */
    protected function afterMigrate(): void
    {
        $this->log('Finished migrations', 'MIGRATION_END');
    }

    // ── ID generation ─────────────────────────────────────────────────────────

    /**
     * Generate the next migration ID according to the configured id_format.
     *
     * `timestamp`  — current date/time as YYYYMMDDHHmmss (default)
     * `sequential` — max existing ID + 1 (legacy behavior)
     *
     * @return int
     */
    private function generateNextId(): int
    {
        $format = $this->config['id_format'] ?? 'timestamp';

        if ($format === 'sequential') {
            return $this->nextSequentialId();
        }

        // Timestamp format: ensures uniqueness across developers without
        // coordination, as long as two files are not created in the same second.
        return (int) date('YmdHis');
    }

    /**
     * Compute the next sequential integer ID by scanning existing files.
     *
     * @return int
     */
    private function nextSequentialId(): int
    {
        $max = 0;
        $path = $this->getMigrationsPath();
        if (!is_dir($path)) {
            return 1;
        }
        foreach (new \DirectoryIterator($path) as $file) {
            $parsed = $this->parseMigrationFilename($file->getFilename());
            if ($parsed !== null) {
                $max = max($max, $parsed['id']);
            }
        }
        return $max + 1;
    }

    /**
     * Build the StudlyCaps description fragment used in the migration filename.
     *
     * Words from CLI args (index 1+) are joined and converted to StudlyCaps.
     * Falls back to `"NoDescription"` when no words are supplied.
     *
     * @return string
     */
    private function buildFilenameDescription(): string
    {
        $words = array_slice($this->args, 1);
        if (empty($words)) {
            return 'NoDescription';
        }
        // Letters and digits only: the description becomes part of a file
        // name and a class name, so separators, dots and slashes are dropped.
        $studly = \Taphra\Console\GeneratorInput::studlyFromText(implode(' ', array_map('strval', $words)));
        return $studly !== '' ? $studly : 'NoDescription';
    }

    /**
     * Derive the expected PHP class name from a migration filename.
     *
     * Example: `migration_20240301120000_CreateUsers.php`
     *       →  `Migrate_migration_20240301120000_CreateUsers`
     *
     * @param  string $filename  Bare filename (no directory path).
     * @return string
     */
    private function classNameFromFilename(string $filename): string
    {
        $base = str_replace('.php', '', $filename);
        return 'Migrate_' . preg_replace('/[^A-Za-z0-9_]/', '', $base);
    }

    // ── State display ─────────────────────────────────────────────────────────

    /**
     * Build a human-readable state summary.
     *
     * When `$verbose` is true (used by `migration state`) a full table of all
     * known migration files with Ran / Pending status is printed.  Otherwise
     * only the compact summary line is returned.
     *
     * @param  bool   $verbose  Print the full per-migration table.
     * @return string
     */
    private function buildStateDisplay(bool $verbose = false): string
    {
        if ($this->sources() !== []) {
            return $this->buildFoldersStateDisplay($verbose);
        }

        $ranIds  = $this->stateBackend->getRanIds();
        $latest  = $this->stateBackend->getLatestId();
        $batch   = $this->stateBackend->getCurrentBatch();
        $backend = $this->config['state']['backend'] ?? 'file';

        $summary = sprintf(
            '-- state: %d migration(s) ran | latest: %s | batch: %d | backend: %s',
            count($ranIds),
            $latest ?: 'none',
            $batch,
            $backend
        );

        if (!$verbose) {
            return $summary;
        }

        $files = [];
        try {
            $files = $this->getMigrationFileList();
        } catch (\Throwable $e) {
            // No migration files found — still show summary.
        }

        if (empty($files)) {
            return $summary . "\n(No migration files found.)";
        }

        $allIds = array_keys($files);
        sort($allIds, SORT_NUMERIC);

        $lines   = [$summary, ''];
        $lines[] = sprintf('  %-22s  %-8s  %s', 'ID', 'Status', 'Description');
        $lines[] = '  ' . str_repeat('-', 60);

        foreach ($allIds as $id) {
            $status = in_array($id, $ranIds, true) ? 'Ran     ' : 'Pending ';
            $lines[] = sprintf('  %-22s  %s  %s', $id, $status, $files[$id]['description']);
        }

        // IDs in state but not on disk (e.g. file deleted after running).
        $orphans = array_diff($ranIds, $allIds);
        foreach ($orphans as $id) {
            $lines[] = sprintf('  %-22s  %-8s  %s', $id, 'Ran     ', '(file missing)');
        }

        return implode("\n", $lines);
    }

    /**
     * buildStateDisplay() for an app with more migration folders: the
     * summary counts the migrations of every folder, and the table has a
     * Folder column ("app" for app/Migrations/).
     *
     * @param  bool   $verbose  Print the full per-migration table.
     * @return string
     */
    private function buildFoldersStateDisplay(bool $verbose): string
    {
        $ran     = $this->ranMigrations();
        $ranIds  = array_column($ran, 'id');
        $backend = $this->config['state']['backend'] ?? 'file';

        $summary = sprintf(
            '-- state: %d migration(s) ran | latest: %s | batch: %d | backend: %s | folders: %s',
            count($ran),
            $ranIds !== [] ? max($ranIds) : 'none',
            $this->currentBatch(),
            $backend,
            implode(', ', array_merge(['app'], array_keys($this->sources())))
        );

        if (!$verbose) {
            return $summary;
        }

        // The table lists the files of every folder and the migrations of
        // every folder's state whose file is gone; the note is for when
        // there is neither.
        $migrations = $this->getAllMigrations();
        if (empty($migrations) && $ran === []) {
            return $summary . "\n(No migration files found.)";
        }

        $width = max(6, ...array_map('strlen', array_keys($this->sources())));
        $row   = '  %-22s  %-8s  %-' . $width . 's  %s';
        $lines = [$summary, ''];
        $lines[] = sprintf($row, 'ID', 'Status', 'Folder', 'Description');
        $lines[] = '  ' . str_repeat('-', 60 + $width);

        $ranKeys = [];
        foreach ($ran as $done) {
            $ranKeys[$done['source'] . '|' . $done['id']] = $done;
        }
        foreach ($migrations as $migration) {
            $key    = $migration['source'] . '|' . $migration['id'];
            $status = isset($ranKeys[$key]) ? 'Ran     ' : 'Pending ';
            unset($ranKeys[$key]);
            $lines[] = sprintf($row, $migration['id'], $status, $migration['source'] === '' ? 'app' : $migration['source'], $migration['description']);
        }

        // Migrations in a folder's state whose file is gone.
        foreach ($ranKeys as $done) {
            $lines[] = sprintf($row, $done['id'], 'Ran     ', $done['source'] === '' ? 'app' : $done['source'], '(file missing)');
        }

        return implode("\n", $lines);
    }

    // ── Config loading ────────────────────────────────────────────────────────

    /**
     * Load `app/Config/migrations.yml` and return a normalised config array.
     *
     * Falls back to sensible defaults when the file does not exist so the
     * engine works out of the box without any configuration.
     *
     * Default configuration:
     *   state.backend    = file
     *   id_format        = timestamp
     *   path             = APP_PATH/Migrations/
     *   paths            = {} (more folders, name => folder; see addPath())
     *
     * @return array
     */
    private function loadConfig(): array
    {
        $defaults = [
            'path'      => null,
            'paths'     => [],
            'id_format' => 'timestamp',
            'state'     => [
                'backend'  => 'file',
                'file'     => ['path' => null],
                'database' => ['connection' => 'app_master', 'table' => 'schema_migrations'],
            ],
        ];

        if (!defined('APP_CONFIG_PATH')) {
            return $defaults;
        }

        $file = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'migrations.yml';
        if (!file_exists($file)) {
            return $defaults;
        }

        try {
            $parsed = \Symfony\Component\Yaml\Yaml::parseFile($file);
        } catch (\Throwable $e) {
            return $defaults;
        }

        if (!is_array($parsed)) {
            return $defaults;
        }

        // Deep-merge parsed values over defaults.
        return $this->mergeConfig($defaults, $parsed);
    }

    /**
     * Deep-merge two configuration arrays, with `$override` taking precedence.
     *
     * @param  array $base
     * @param  array $override
     * @return array
     */
    private function mergeConfig(array $base, array $override): array
    {
        foreach ($override as $k => $v) {
            if (is_array($v) && isset($base[$k]) && is_array($base[$k])) {
                $base[$k] = $this->mergeConfig($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    // ── State backend factory ─────────────────────────────────────────────────

    /**
     * Instantiate and return the correct state backend based on configuration.
     *
     * @param  array $config  Merged config array from loadConfig().
     * @return MigrationStateBackendInterface
     * @throws TaphraException On misconfigured or unavailable backends.
     */
    private function resolveStateBackend(array $config): MigrationStateBackendInterface
    {
        $backend = $config['state']['backend'] ?? 'file';

        switch ($backend) {
            case 'database':
                return $this->buildDatabaseBackend($config['state']['database']);

            case 'file':
            default:
                return $this->buildFileBackend($config['state']['file'] ?? []);
        }
    }

    /**
     * Build a FileStateBackend, resolving the state file path and detecting
     * the legacy `last.migration` file for automatic import.
     *
     * @param  array $cfg  `state.file` config sub-array.
     * @return FileStateBackend
     */
    private function buildFileBackend(array $cfg): FileStateBackend
    {
        $migrationsDir = $this->getMigrationsPath();

        // Point at legacy file so it can be auto-imported on first run.
        $legacyPath = $migrationsDir . 'last.migration';

        return new FileStateBackend($this->appStatePath($cfg), $legacyPath);
    }

    /**
     * The app's JSON state file: `state.file.path`, else
     * app/Migrations/migration_state.json.
     *
     * @param  array $cfg  `state.file` config sub-array.
     * @return string
     */
    private function appStatePath(array $cfg): string
    {
        return !empty($cfg['path'])
            ? $cfg['path']
            : $this->getMigrationsPath() . 'migration_state.json';
    }

    /**
     * Build a DatabaseStateBackend using the named connection from databases.yml.
     *
     * The connection is loaded via `SqlDatabaseConnection::load()` so it goes
     * through the same connection management as the rest of the application.
     *
     * @param  array $cfg  `state.database` config sub-array.
     * @return DatabaseStateBackend
     * @throws TaphraException When the connection cannot be loaded.
     */
    private function buildDatabaseBackend(array $cfg): DatabaseStateBackend
    {
        $connKey = $cfg['connection'] ?? 'app_master';
        $table   = $cfg['table']      ?? 'schema_migrations';

        return DatabaseStateBackend::fromConnectionKey($connKey, $table);
    }

    // ── Logging ───────────────────────────────────────────────────────────────

    /**
     * Write a migration event to the application logger.
     *
     * @param string $message   Log message.
     * @param string $category  Log category tag.
     * @param string $type      Log level (default MESSAGE).
     */
    protected function log(string $message, string $category, string $type = 'MESSAGE'): void
    {
        $prepared = $this->logger->prepare($message, $type, $category);
        $this->logger->write($prepared);
    }
}
