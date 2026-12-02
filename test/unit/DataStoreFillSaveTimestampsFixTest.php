<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\DataStore;
use Taphra\Traits\Timestamps;

/** A DataStore with Timestamps. */
class FillSaveFixNoteDataStore extends DataStore
{
    use Timestamps;

    public $connection = 'fillsavefix';
    public $objectName = 'fillsavefix_notes';
    protected $fillable = ['title'];
}

/** The same table with Unix timestamps. */
class FillSaveFixUnixNoteDataStore extends FillSaveFixNoteDataStore
{
    protected $timestampFormat = 'unix';
}

/**
 * Regression tests for #24: fill() then save() on a new DataStore, without
 * resetRecord() first, inserted the row without created_at. The Timestamps
 * trait set created_at only when $insertWhenSave was true, which only
 * resetRecord() and a read() that finds nothing set. During beforeSave(),
 * $insertWhenSave now says whether this save() inserts.
 */
#[Group('unit')]
#[RequiresPhpExtension('pdo_sqlite')]
class DataStoreFillSaveTimestampsFixTest extends TestCase
{
    private string $file;

    /** @var callable|null */
    private $savedResolver;

    /** A new SQLite file with the fillsavefix_notes table, behind the fillsavefix connection. */
    protected function setUp(): void
    {
        if (class_exists(\Taphra\PackageWiring::class)) {
            \Taphra\PackageWiring::applyTo(DataStore::class);
        }
        $this->savedResolver = DataStore::getConfigResolver();
        $this->file = tempnam(sys_get_temp_dir(), 'taphra_fillsavefix_');
        (new \PDO('sqlite:' . $this->file))->exec(
            'CREATE TABLE fillsavefix_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, created_at TEXT, updated_at TEXT)'
        );
        $file = $this->file;
        DataStore::setConfigResolver(static fn(string $name): array => [
            'type' => 'sqlite', 'name' => $file, 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'persistent' => false, 'charset' => 'utf8', 'extra' => [],
        ]);
        DataStore::flushConnections();
    }

    /** Put the resolver back and remove the file. */
    protected function tearDown(): void
    {
        DataStore::flushConnections();
        if ($this->savedResolver !== null) {
            DataStore::setConfigResolver($this->savedResolver);
        }
        @unlink($this->file);
    }

    public function testFillThenSaveOnANewDataStoreSetsBothTimestamps(): void
    {
        $ds = new FillSaveFixNoteDataStore();
        $ds->fill(['title' => 'a']);
        $id = $ds->save();

        $raw = $this->rawRow((int) $id);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $raw['created_at']);
        $this->assertSame($raw['created_at'], $raw['updated_at']);
    }

    public function testForceFillThenSaveSetsThemToo(): void
    {
        $ds = new FillSaveFixNoteDataStore();
        $ds->forceFill(['title' => 'b']);
        $id = $ds->save();

        $this->assertNotEmpty($this->rawRow((int) $id)['created_at']);
    }

    public function testTheUnixFormatToo(): void
    {
        $ds = new FillSaveFixUnixNoteDataStore();
        $ds->fill(['title' => 'c']);
        $id = $ds->save();

        $this->assertMatchesRegularExpression('/^\d{9,}$/', (string) $this->rawRow((int) $id)['created_at']);
    }

    public function testTheNextSaveIsAnUpdateThatKeepsCreatedAt(): void
    {
        $this->insertRaw('old', '2020-01-01 00:00:00');
        $ds = new FillSaveFixNoteDataStore();
        $ds->fill(['title' => 'd']);
        $id = (int) $ds->save();
        $this->assertNotEmpty($ds->getActiveRecord()['created_at'] ?? null, 'the hook set it on the active record');

        // The active record now has its id: the next save() is an UPDATE, and
        // Timestamps leaves created_at as the record holds it.
        $ds->forceFill(['title' => 'e', 'created_at' => '2021-01-01 00:00:00']);
        $ds->save();

        $raw = $this->rawRow($id);
        $this->assertSame('e', $raw['title']);
        $this->assertSame('2021-01-01 00:00:00', $raw['created_at'], 'an update does not set created_at');
        $this->assertNotEmpty($raw['updated_at']);
        $this->assertSame(2, (int) (new \PDO('sqlite:' . $this->file))->query('SELECT COUNT(*) FROM fillsavefix_notes')->fetchColumn());
    }

    public function testAReadRowSavedAgainKeepsCreatedAt(): void
    {
        $id = $this->insertRaw('old', '2020-01-01 00:00:00');
        $ds = new FillSaveFixNoteDataStore();
        $ds->read($id);
        $ds->fill(['title' => 'new']);
        $ds->save();

        $raw = $this->rawRow($id);
        $this->assertSame('2020-01-01 00:00:00', $raw['created_at']);
        $this->assertNotSame('2020-01-01 00:00:00', $raw['updated_at']);
    }

    /** Insert a row with a connection of its own and return its id. */
    private function insertRaw(string $title, string $stamp): int
    {
        $pdo = new \PDO('sqlite:' . $this->file);
        $pdo->prepare('INSERT INTO fillsavefix_notes (title, created_at, updated_at) VALUES (?, ?, ?)')->execute([$title, $stamp, $stamp]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * The stored row, read with a connection of its own.
     *
     * @return array<string, mixed>
     */
    private function rawRow(int $id): array
    {
        $st = (new \PDO('sqlite:' . $this->file))->prepare('SELECT * FROM fillsavefix_notes WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(\PDO::FETCH_ASSOC);
    }
}
