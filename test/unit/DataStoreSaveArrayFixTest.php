<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\DataStore;
use Taphra\Traits\Timestamps;

/** A DataStore with Timestamps and object, json, bool and datetime casts. */
class SaveArrayFixNoteDataStore extends DataStore
{
    use Timestamps;

    public $connection = 'savearrayfix';
    public $objectName = 'savearrayfix_notes';
    protected $fillable = ['id', 'title', 'meta', 'tags', 'flag', 'due_at'];
    protected $casts    = ['meta' => 'object', 'tags' => 'json', 'flag' => 'bool', 'due_at' => 'datetime'];
}

/** An app base class with a beforeSave() hook of its own. */
abstract class SaveArrayFixAppDataStore extends DataStore
{
    /** Derive the title from meta, as an app hook would, then run the parent hooks. */
    public function beforeSave(mixed $data): bool
    {
        if (isset($this->activeRecord['meta']->title)) {
            $this->activeRecord['title'] = strtoupper($this->activeRecord['meta']->title);
        }
        return parent::beforeSave($data);
    }
}

/** The same table without mass-assignment rules, on top of the app base class. */
class SaveArrayFixHookDataStore extends SaveArrayFixAppDataStore
{
    use Timestamps;

    public $connection = 'savearrayfix';
    public $objectName = 'savearrayfix_notes';
    protected $casts   = ['meta' => 'object'];
}

/**
 * Regression tests for #15: DataStore::save($data) with an explicit array did
 * not serialise the casts or add the Timestamps columns. Both work through
 * beforeSave(), which changed $this->activeRecord while save() wrote the array
 * it was given. The array now goes through beforeSave() the way the active
 * record does, and the active record is left as it was.
 */
#[Group('unit')]
#[RequiresPhpExtension('pdo_sqlite')]
class DataStoreSaveArrayFixTest extends TestCase
{
    private string $file;

    /** @var callable|null */
    private $savedResolver;

    /** A new SQLite file with the savearrayfix_notes table, behind the savearrayfix connection. */
    protected function setUp(): void
    {
        if (class_exists(\Taphra\PackageWiring::class)) {
            \Taphra\PackageWiring::applyTo(DataStore::class);
        }
        $this->savedResolver = DataStore::getConfigResolver();
        $this->file = tempnam(sys_get_temp_dir(), 'taphra_savearrayfix_');
        (new \PDO('sqlite:' . $this->file))->exec(
            'CREATE TABLE savearrayfix_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, meta TEXT, tags TEXT,
             flag INTEGER, due_at TEXT, views INTEGER, created_at TEXT, updated_at TEXT)'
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

    public function testCreatingFromAnArraySerialisesTheCastsAndSetsBothTimestamps(): void
    {
        $id = (new SaveArrayFixNoteDataStore())->save([
            'title'  => 'a',
            'meta'   => (object) ['colour' => 'blue'],
            'tags'   => ['x', 'y'],
            'flag'   => false,
            'due_at' => new \DateTime('2026-12-24 18:30:00'),
        ]);

        $raw = $this->rawRow((int) $id);
        $this->assertSame('{"colour":"blue"}', $raw['meta']);
        $this->assertSame('["x","y"]', $raw['tags']);
        $this->assertSame(0, (int) $raw['flag']);
        $this->assertNotNull($raw['flag']);
        $this->assertSame('2026-12-24 18:30:00', $raw['due_at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $raw['created_at']);
        $this->assertSame($raw['created_at'], $raw['updated_at']);

        $row = SaveArrayFixNoteDataStore::findById($id);
        $this->assertSame('blue', $row['meta']->colour);
        $this->assertSame(['x', 'y'], $row['tags']);
        $this->assertFalse($row['flag']);
        $this->assertSame('2026-12-24 18:30', $row['due_at']->format('Y-m-d H:i'));
    }

    public function testUpdatingFromAnArraySerialisesTheCastsAndSetsUpdatedAtOnly(): void
    {
        $id = $this->insertRaw(['title' => 'a', 'meta' => '{}', 'flag' => 0, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00']);

        $result = (new SaveArrayFixNoteDataStore())->save([
            'id'     => $id,
            'meta'   => (object) ['colour' => 'red'],
            'tags'   => ['z'],
            'flag'   => true,
            'due_at' => new \DateTime('2027-01-02 03:04:05'),
        ]);

        $this->assertNotFalse($result);
        $raw = $this->rawRow($id);
        $this->assertSame('a', $raw['title'], 'an update, not an insert');
        $this->assertSame('{"colour":"red"}', $raw['meta']);
        $this->assertSame('["z"]', $raw['tags']);
        $this->assertSame(1, (int) $raw['flag']);
        $this->assertSame('2027-01-02 03:04:05', $raw['due_at']);
        $this->assertSame('2020-01-01 00:00:00', $raw['created_at'], 'created_at is set on insert only');
        $this->assertNotSame('2020-01-01 00:00:00', $raw['updated_at']);
        $this->assertSame(1, $this->rowCount());
    }

    public function testFillableStillFiltersThePayloadButNotTheTimestamps(): void
    {
        $id = (new SaveArrayFixNoteDataStore())->save(['title' => 'b', 'views' => 1000000, 'created_at' => '1999-01-01 00:00:00']);

        $raw = $this->rawRow((int) $id);
        $this->assertNull($raw['views'], 'views is not fillable');
        $this->assertNotSame('1999-01-01 00:00:00', $raw['created_at'], 'created_at comes from Timestamps, not from the payload');
        $this->assertNotEmpty($raw['created_at']);
        $this->assertNotEmpty($raw['updated_at']);
    }

    public function testEachRowOfAListIsPrepared(): void
    {
        $ids = (new SaveArrayFixNoteDataStore())->save([
            ['title' => 'one', 'meta' => (object) ['n' => 1]],
            ['title' => 'two', 'meta' => (object) ['n' => 2]],
        ]);

        $this->assertCount(2, $ids);
        $this->assertSame('{"n":1}', $this->rawRow((int) $ids[0])['meta']);
        $this->assertSame('{"n":2}', $this->rawRow((int) $ids[1])['meta']);
        $this->assertNotEmpty($this->rawRow((int) $ids[1])['created_at']);
    }

    public function testTheActiveRecordIsLeftAsItWas(): void
    {
        $id = $this->insertRaw(['title' => 'loaded', 'meta' => '{"colour":"green"}']);
        $ds = new SaveArrayFixNoteDataStore();
        $ds->read($id);
        $before = $ds->getActiveRecord();

        $ds->save(['title' => 'other', 'meta' => (object) ['colour' => 'blue']]);

        $this->assertEquals($before, $ds->getActiveRecord(), 'saving an array does not touch the loaded record');
        $this->assertSame('green', $ds->getActiveRecord()['meta']->colour);
        $this->assertSame(2, $this->rowCount());
    }

    public function testAnAppHookSeesThePayloadAndItsChangesAreSaved(): void
    {
        $ds = new SaveArrayFixHookDataStore();
        $id = $ds->save(['meta' => (object) ['title' => 'from meta']]);

        $raw = $this->rawRow((int) $id);
        $this->assertSame('FROM META', $raw['title']);
        $this->assertSame('{"title":"from meta"}', $raw['meta']);
        $this->assertNotEmpty($raw['created_at']);
        $this->assertSame(1, $this->rowCount());
    }

    public function testSkipHooksWritesTheArrayAsGiven(): void
    {
        $id = (new SaveArrayFixNoteDataStore())->save(['title' => 'raw', 'meta' => '{"kept":true}'], true);

        $raw = $this->rawRow((int) $id);
        $this->assertSame('{"kept":true}', $raw['meta']);
        $this->assertNull($raw['created_at'], 'no hooks, so no timestamps, as with the active record');
    }

    /**
     * Insert a row with a connection of its own and return its id.
     *
     * @param array<string, mixed> $row
     */
    private function insertRaw(array $row): int
    {
        $pdo = new \PDO('sqlite:' . $this->file);
        $cols = array_keys($row);
        $st = $pdo->prepare('INSERT INTO savearrayfix_notes (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $st->execute(array_values($row));
        return (int) $pdo->lastInsertId();
    }

    /**
     * The stored row, read with a connection of its own.
     *
     * @return array<string, mixed>
     */
    private function rawRow(int $id): array
    {
        $st = (new \PDO('sqlite:' . $this->file))->prepare('SELECT * FROM savearrayfix_notes WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(\PDO::FETCH_ASSOC);
    }

    /** The number of rows in the table. */
    private function rowCount(): int
    {
        return (int) (new \PDO('sqlite:' . $this->file))->query('SELECT COUNT(*) FROM savearrayfix_notes')->fetchColumn();
    }
}
