<?php

require_once __DIR__ . '/ScratchApp.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Migrations from more than one folder (#19), in a copy of the skeleton:
 * app/Migrations/, a folder listed under `paths:` in migrations.yml, and the
 * fixture package acme/blog, whose service provider calls Migration::addPath().
 * The migrate commands cover all three, in ID order, each folder with a state
 * of its own, and a file with the same name in two folders is two migrations.
 */
#[Group('integration')]
class PackageMigrationsTest extends TestCase
{
    private ScratchApp $app;

    private const DEV = ['APP_ENV' => 'dev'];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available');
        }
        $this->app = new ScratchApp('package-migrations');
        $this->app->write('app/Config/databases.yml', "dev:\n  app_master:\n    type: sqlite\n    host: \"\"\n    port: \"\"\n    name: \"tmp/app.sqlite\"\n    user: \"\"\n    password: \"\"\n");
        $this->app->installPackage('acme-blog', 'Acme\\Blog', 'Acme\\Blog\\BlogServiceProvider');

        // The app has a migration with the same file name as the package's first one.
        $this->app->write('app/Migrations/migration_20260101000000_CreateBlogPosts.php', self::sqlMigration('20260101000000_CreateBlogPosts', 'app_posts'));
        $this->app->write('app/Migrations/migration_20260201000000_CreateNotes.php', self::sqlMigration('20260201000000_CreateNotes', 'notes'));
        // A folder of the app's own, listed in migrations.yml.
        $this->app->write('modules/reports/migrations/migration_20260115000000_CreateReports.php', self::sqlMigration('20260115000000_CreateReports', 'reports'));
        $yaml = $this->app->read('app/Config/migrations.yml');
        $this->app->write('app/Config/migrations.yml', $yaml . "\npaths:\n  reports: modules/reports/migrations\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->app)) {
            $this->app->remove();
        }
    }

    /** A migration class whose $up creates $table (and $down drops it). */
    private static function sqlMigration(string $base, string $table, string $namespace = ''): string
    {
        $ns = $namespace !== '' ? "namespace {$namespace};\n\n" : '';
        return "<?php\n{$ns}class Migrate_migration_{$base}\n{\n"
            . "    public \$up = 'CREATE TABLE {$table} (id INTEGER PRIMARY KEY)';\n"
            . "    public \$down = 'DROP TABLE {$table}';\n"
            . "    public \$connection = 'app_master';\n}\n";
    }

    /** The tables of the app's database, sorted. */
    private function tables(): string
    {
        [$out] = $this->app->php(
            '$rows = \Taphra\DatabaseConnection::load("app_master")->query("SELECT name FROM sqlite_master WHERE type = \'table\' AND name NOT LIKE \'sqlite_%\' ORDER BY name", true, false);'
            . 'echo implode(",", array_column($rows, "name"));',
            self::DEV
        );
        return $out;
    }

    /** The positions of $lines in $out, which must all be there. */
    private function assertInOrder(string $out, array $lines): void
    {
        $at = -1;
        foreach ($lines as $line) {
            $pos = strpos($out, $line);
            $this->assertNotFalse($pos, "missing: {$line}\n{$out}");
            $this->assertGreaterThan($at, $pos, "out of order: {$line}\n{$out}");
            $at = $pos;
        }
    }

    public function testEveryCommandCoversEveryFolder(): void
    {
        [$out, $code] = $this->app->taphra(['migrate'], self::DEV);
        $this->assertSame(0, $code, $out);
        $this->assertInOrder($out, [
            'Running UP migration 20260101000000: CreateBlogPosts',
            'Running UP migration 20260101000000 (acme_blog): CreateBlogPosts',
            'Running UP migration 20260115000000 (reports): CreateReports',
            'Running UP migration 20260201000000: CreateNotes',
            'Running UP migration 20260301000000 (acme_blog): CreateBlogTags',
        ]);
        $this->assertStringContainsString('5 up migration(s) performed', $out);
        $this->assertSame('app_posts,blog_posts,blog_tags,notes,reports', $this->tables());

        // Each folder keeps its own state; the app's file is as before.
        $app = json_decode($this->app->read('app/Migrations/migration_state.json'), true);
        $this->assertSame(['20260101000000', '20260201000000'], array_map('strval', array_keys($app['ran'])));
        $blog = json_decode($this->app->read('app/Migrations/migration_state.acme_blog.json'), true);
        $this->assertSame(['20260101000000', '20260301000000'], array_map('strval', array_keys($blog['ran'])));
        $this->assertFileExists($this->app->root . '/app/Migrations/migration_state.reports.json');

        [$out, $code] = $this->app->taphra(['migrate:status'], self::DEV);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('-- state: 5 migration(s) ran | latest: 20260301000000 | batch: 1 | backend: file | folders: app, reports, acme_blog', $out);
        $this->assertMatchesRegularExpression('/20260101000000\s+Ran\s+app\s+CreateBlogPosts/', $out);
        $this->assertMatchesRegularExpression('/20260101000000\s+Ran\s+acme_blog\s+CreateBlogPosts/', $out);
        $this->assertMatchesRegularExpression('/20260115000000\s+Ran\s+reports\s+CreateReports/', $out);

        [$out, $code] = $this->app->taphra(['migrate'], self::DEV);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('No pending up-migrations.', $out);

        // rollback: the last migration in ID order, whatever its folder.
        [$out, $code] = $this->app->taphra(['migrate:rollback'], self::DEV);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Running DOWN migration 20260301000000 (acme_blog): CreateBlogTags', $out);
        $this->assertStringContainsString('1 down migration(s) performed', $out);
        $this->assertSame('app_posts,blog_posts,notes,reports', $this->tables());

        // down <id>: every migration after the ID, in every folder, newest first.
        [$out, $code] = $this->app->taphra(['migrate:down', '20260101000000'], self::DEV);
        $this->assertSame(0, $code, $out);
        $this->assertInOrder($out, [
            'Running DOWN migration 20260201000000: CreateNotes',
            'Running DOWN migration 20260115000000 (reports): CreateReports',
        ]);
        $this->assertSame('app_posts,blog_posts', $this->tables());

        // reset: down every migration, then up every migration again.
        [$out, $code] = $this->app->taphra(['migrate:reset'], self::DEV);
        $this->assertSame(0, $code, $out);
        $this->assertInOrder($out, [
            'Running DOWN migration 20260101000000 (acme_blog): CreateBlogPosts',
            'Running DOWN migration 20260101000000: CreateBlogPosts',
            'Running UP migration 20260101000000: CreateBlogPosts',
            'Running UP migration 20260301000000 (acme_blog): CreateBlogTags',
        ]);
        $this->assertSame('app_posts,blog_posts,blog_tags,notes,reports', $this->tables());
    }

    public function testTheDatabaseBackendKeepsATablePerFolder(): void
    {
        $yaml = (string) preg_replace('/^  backend: file$/m', '  backend: database', $this->app->read('app/Config/migrations.yml'));
        $this->app->write('app/Config/migrations.yml', $yaml);

        [$out, $code] = $this->app->taphra(['migrate'], self::DEV);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('5 up migration(s) performed', $out);
        $this->assertSame(
            'app_posts,blog_posts,blog_tags,notes,reports,schema_migrations,schema_migrations_acme_blog,schema_migrations_reports',
            $this->tables()
        );

        [$out, $code] = $this->app->taphra(['migrate:rollback'], self::DEV);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Running DOWN migration 20260301000000 (acme_blog): CreateBlogTags', $out);
    }

    public function testSameNamedClassesWithoutANamespaceAreAClearError(): void
    {
        // A second listed folder with a file named like the app's, without a namespace.
        $this->app->write('modules/clash/migration_20260201000000_CreateNotes.php', self::sqlMigration('20260201000000_CreateNotes', 'more_notes'));
        $this->app->write('app/Config/migrations.yml', $this->app->read('app/Config/migrations.yml') . "  clash: modules/clash\n");

        [$out, $code] = $this->app->taphra(['migrate'], self::DEV);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Migrate_migration_20260201000000_CreateNotes', $out);
        $this->assertStringContainsString('Give the migrations of one of the folders a namespace', $out);
        $this->assertStringNotContainsString('Fatal error', $out);
    }

    public function testStatusListsMigrationsWhoseFilesAreAllGone(): void
    {
        [$out, $code] = $this->app->taphra(['migrate'], self::DEV);
        $this->assertSame(0, $code, $out);
        foreach ([
            'app/Migrations/migration_20260101000000_CreateBlogPosts.php',
            'app/Migrations/migration_20260201000000_CreateNotes.php',
            'modules/reports/migrations/migration_20260115000000_CreateReports.php',
            'lib/acme-blog/migrations/migration_20260101000000_CreateBlogPosts.php',
            'lib/acme-blog/migrations/migration_20260301000000_CreateBlogTags.php',
        ] as $file) {
            unlink($this->app->root . '/' . $file);
        }

        [$out, $code] = $this->app->taphra(['migrate:status'], self::DEV);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('-- state: 5 migration(s) ran', $out);
        $this->assertStringNotContainsString('No migration files found', $out);
        foreach ([
            ['20260101000000', 'app'], ['20260201000000', 'app'], ['20260115000000', 'reports'],
            ['20260101000000', 'acme_blog'], ['20260301000000', 'acme_blog'],
        ] as [$id, $folder]) {
            $this->assertMatchesRegularExpression('/^  ' . $id . '\s+Ran\s+' . $folder . '\s+\(file missing\)$/m', $out);
        }
    }

    public function testAnAppWithOneFolderWorksAsBefore(): void
    {
        $app = new ScratchApp('one-folder');
        try {
            $app->write('app/Config/databases.yml', $this->app->read('app/Config/databases.yml'));
            $app->write('app/Migrations/migration_20260201000000_CreateNotes.php', self::sqlMigration('20260201000000_CreateNotes', 'notes'));

            [$out, $code] = $app->taphra(['migrate'], self::DEV);
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('Running UP migration 20260201000000: CreateNotes', $out);

            [$out, $code] = $app->taphra(['migrate:status'], self::DEV);
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString("-- state: 1 migration(s) ran | latest: 20260201000000 | batch: 1 | backend: file\n", $out);
            $this->assertMatchesRegularExpression('/^  ID {22}Status    Description$/m', $out);
            $this->assertSame(['migration_20260201000000_CreateNotes.php', 'migration_state.json'], array_values(array_diff(scandir($app->root . '/app/Migrations'), ['.', '..', '.gitkeep'])));
        } finally {
            $app->remove();
        }
    }

    public function testAMissingFolderIsAClearError(): void
    {
        $this->app->write('app/Config/migrations.yml', $this->app->read('app/Config/migrations.yml') . "  gone: modules/gone\n");

        [$out, $code] = $this->app->taphra(['migrate:status'], self::DEV);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString("The migration folder 'gone' does not exist", $out);
    }
}
