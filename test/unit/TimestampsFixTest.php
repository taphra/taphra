<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\DataStore;
use Taphra\Traits\Timestamps;

/** A DataStore with timestamps and an `object` cast, as in the report. */
class TsFixNoteDataStore extends DataStore
{
    use Timestamps;

    public $connection = 'tsfix';
    public $objectName = 'tsfix_notes';
    protected $fillable = ['title', 'meta'];
    protected $casts    = ['meta' => 'object'];
}

/** An app base class whose beforeSave() does its own work and calls the parent. */
abstract class TsFixAppDataStore extends DataStore
{
    /** @var int How many times beforeSave() ran. */
    public static int $calls = 0;

    /** Count the call, then let DataStore serialise the casts. */
    public function beforeSave(mixed $data): bool
    {
        self::$calls++;
        return parent::beforeSave($data);
    }
}

/** Timestamps on top of an app base class. */
class TsFixTaggedDataStore extends TsFixAppDataStore
{
    use Timestamps;

    public $connection = 'tsfix';
    public $objectName = 'tsfix_notes';
    protected $fillable = ['title', 'meta'];
    protected $casts    = ['meta' => 'array'];
}

/**
 * Regression tests for #8: the Timestamps trait's beforeSave() replaced
 * DataStore::beforeSave() without calling it, so the casts of a DataStore
 * that uses the trait were not serialised on save: an `object` cast failed
 * with "Object of class stdClass could not be converted to string". The
 * trait now calls the parent hook.
 */
#[Group('unit')]
#[RequiresPhpExtension('pdo_sqlite')]
class TimestampsFixTest extends TestCase
{
    private string $file;

    /** @var callable|null */
    private $savedResolver;

    /** A new SQLite file with the tsfix_notes table, behind the tsfix connection. */
    protected function setUp(): void
    {
        if (class_exists(\Taphra\PackageWiring::class)) {
            \Taphra\PackageWiring::applyTo(DataStore::class);
        }
        $this->savedResolver = DataStore::getConfigResolver();
        $this->file = tempnam(sys_get_temp_dir(), 'taphra_tsfix_');
        (new \PDO('sqlite:' . $this->file))->exec(
            'CREATE TABLE tsfix_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, meta TEXT, created_at TEXT, updated_at TEXT)'
        );
        $file = $this->file;
        DataStore::setConfigResolver(static fn(string $name): array => [
            'type' => 'sqlite', 'name' => $file, 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'persistent' => false, 'charset' => 'utf8', 'extra' => [],
        ]);
        DataStore::flushConnections();
        TsFixAppDataStore::$calls = 0;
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

    public function testAnObjectCastIsStoredAsJsonWithTimestamps(): void
    {
        $row = TsFixNoteDataStore::create(['title' => 'a', 'meta' => (object) ['colour' => 'blue']]);

        $raw = $this->rawRow((int) $row['id']);
        $this->assertSame('{"colour":"blue"}', $raw['meta']);
        $this->assertNotEmpty($raw['created_at']);
        $this->assertNotEmpty($raw['updated_at']);
        $this->assertSame('blue', TsFixNoteDataStore::findById($row['id'])['meta']->colour);
    }

    public function testAnUpdateThroughTheRowSerialisesTheCastToo(): void
    {
        $row = TsFixNoteDataStore::create(['title' => 'a', 'meta' => (object) ['colour' => 'blue']]);

        $row->meta = (object) ['colour' => 'red'];
        $row->save();

        $this->assertSame('{"colour":"red"}', $this->rawRow((int) $row['id'])['meta']);
    }

    public function testTheParentHookOfAnAppBaseClassRuns(): void
    {
        $row = TsFixTaggedDataStore::create(['title' => 'b', 'meta' => ['tags' => ['x']]]);

        $this->assertSame(1, TsFixAppDataStore::$calls);
        $raw = $this->rawRow((int) $row['id']);
        $this->assertSame('{"tags":["x"]}', $raw['meta']);
        $this->assertNotEmpty($raw['updated_at']);
    }

    /**
     * The stored row, read with a connection of its own.
     *
     * @return array<string, mixed>
     */
    private function rawRow(int $id): array
    {
        $st = (new \PDO('sqlite:' . $this->file))->prepare('SELECT * FROM tsfix_notes WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(\PDO::FETCH_ASSOC);
    }
}
