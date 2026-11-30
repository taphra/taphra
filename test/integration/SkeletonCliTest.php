<?php

require_once __DIR__ . '/ScratchApp.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * CLI commands run in a fresh copy of the skeleton.
 */
#[Group('integration')]
class SkeletonCliTest extends TestCase
{
    private ScratchApp $app;

    protected function setUp(): void
    {
        $this->app = new ScratchApp('cli');
    }

    protected function tearDown(): void
    {
        $this->app->remove();
    }

    public function testTinkerStartsWithTheFrameworkHelpersDefined(): void
    {
        if (!class_exists(\Psy\Shell::class)) {
            $this->markTestSkipped('psy/psysh is not installed');
        }
        // config() and ds() already exist (taphra/src/helpers.php and this
        // app): tinker must not declare them again.
        // A stand-in class (a real DataStore connects to the database).
        $this->app->write('app/DataStores/NoteDataStore.php', "<?php\nnamespace App\\DataStores;\n\nclass NoteDataStore {}\n");

        $env = ['APP_ENV' => 'dev', 'HOME' => $this->app->root, 'XDG_CONFIG_HOME' => $this->app->root . '/.config'];
        [$out, $code] = $this->app->taphra(['tinker'], $env, "echo config('app.caching.method'), '|', get_class(ds('Note'));\n");

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('redeclare', $out);
        $this->assertStringContainsString('file|App\DataStores\NoteDataStore', $out);
    }

    public function testDbSeedFreshResetsTheMigrationsThenSeeds(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available');
        }
        $this->app->write('app/Config/databases.yml', "dev:\n  app_master:\n    type: sqlite\n    host: \"\"\n    port: \"\"\n    name: \"tmp/app.sqlite\"\n    user: \"\"\n    password: \"\"\n");
        $this->app->write('app/Migrations/migration_20260101000000_CreateNotes.php', <<<'PHP'
<?php
class Migrate_migration_20260101000000_CreateNotes
{
    public $up = 'CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT)';
    public $down = 'DROP TABLE notes';
    public $connection = 'app_master';
}
PHP);
        $this->app->write('app/DataStores/NoteDataStore.php', "<?php\nnamespace App\\DataStores;\n\nclass NoteDataStore extends AppDataStore {\n  public \$objectName = 'notes';\n  protected \$guarded = ['id'];\n}\n");
        $this->app->write('app/Seeds/DatabaseSeeder.php', <<<'PHP'
<?php
namespace App\Seeds;

use App\DataStores\NoteDataStore;

class DatabaseSeeder extends \Taphra\Database\Seeder
{
    public function run(): void
    {
        NoteDataStore::create(['body' => 'seeded']);
    }
}
PHP);
        $dev = ['APP_ENV' => 'dev'];
        [$out, $code] = $this->app->taphra(['migrate'], $dev);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Running UP migration 20260101000000: CreateNotes', $out);
        $this->assertDoesNotMatchRegularExpression('/\x{2014}|\x{2013}/u', $out, 'plain punctuation in the output');
        [$out, $code] = $this->app->taphra(['db:seed'], $dev);
        $this->assertSame(0, $code, $out);
        $this->assertSame('1', $this->countNotes());

        [$out, $code] = $this->app->taphra(['db:seed', '--fresh'], $dev);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Database seeding completed.', $out);
        $this->assertSame('1', $this->countNotes(), 'the table was rebuilt before seeding');
    }

    public function testServiceProvidersBootForTheCliAndForWebRequests(): void
    {
        // An app provider (auto-discovered) and the billing package's
        // provider (listed in app.providers).
        $this->app->write('app/Providers/ProbeServiceProvider.php', <<<'PHP'
<?php
namespace App\Providers;

class ProbeServiceProvider extends \Taphra\ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('probe', 'booted');
    }

    public function boot(): void {}
}
PHP);
        $this->app->write('app/Controllers/ProbeController.php', <<<'PHP'
<?php
namespace App\Controllers;

class ProbeController extends \Taphra\RestController
{
    public function index()
    {
        $c = \Taphra\Framework::getInstance()->getContainer();
        return $this->json(['probe' => $c->has('probe') ? $c->get('probe') : null]);
    }
}
PHP);
        $yaml = $this->app->read('app/Config/app.yml');
        $this->app->write('app/Config/app.yml', preg_replace('~^all:\n~m', "all:\n  providers:\n    - Taphra\\Billing\\BillingServiceProvider\n", $yaml, 1));

        [$out, $code] = $this->app->taphra(['list', 'billing']);
        $this->assertSame(0, $code, $out);
        foreach (['billing:migrate', 'billing:sync', 'billing:webhooks'] as $command) {
            $this->assertStringContainsString($command, $out);
        }

        [$status, , $body] = $this->app->request('GET', '/probe');
        $this->assertSame(200, $status, $body);
        $this->assertSame(['probe' => 'booted'], json_decode($body, true), 'make:provider says: auto-discovered on the next request');

        // The billing tables go to the skeleton's connection, not 'main'.
        [$out] = $this->app->php('echo \Taphra\Billing\Billing::connection();');
        $this->assertSame('app_master', $out);
    }

    private function countNotes(): string
    {
        [$out] = $this->app->php('echo \App\DataStores\NoteDataStore::all()->count();', ['APP_ENV' => 'dev']);
        return $out;
    }
}
