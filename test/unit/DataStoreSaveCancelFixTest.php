<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Taphra\DataStore;
use Taphra\Db\DataStoreException;

/** A DataStore whose beforeSave() can cancel the save. */
class SaveCancelFixNoteDataStore extends DataStore
{
    public $connection = 'savecancelfix';
    public $objectName = 'savecancelfix_notes';
    protected $fillable = ['title'];

    /** @var bool When false, beforeSave() cancels every save. */
    public static bool $allow = true;

    /** @var int How many times afterSave() ran. */
    public static int $afterSaveCalls = 0;

    /** Cancel the save unless $allow is true. */
    public function beforeSave(mixed $data): bool
    {
        if (!self::$allow) {
            return false;
        }
        return parent::beforeSave($data);
    }

    /** Count the call. */
    public function afterSave(mixed $data, mixed $result): void
    {
        self::$afterSaveCalls++;
    }
}

/**
 * Regression tests for #23: when beforeSave() returned false, DataStore::save()
 * reached the end of a function declared to return mixed without a return,
 * and PHP threw "TypeError: Return value must be of type mixed, none
 * returned". The docs say false cancels the save. save() now returns false on
 * a cancel, and create() throws a DataStoreException instead of returning a
 * row that was never written.
 */
#[Group('unit')]
#[RequiresPhpExtension('pdo_sqlite')]
class DataStoreSaveCancelFixTest extends TestCase
{
    private string $file;

    /** @var callable|null */
    private $savedResolver;

    /** A new SQLite file with one row, behind the savecancelfix connection. */
    protected function setUp(): void
    {
        if (class_exists(\Taphra\PackageWiring::class)) {
            \Taphra\PackageWiring::applyTo(DataStore::class);
        }
        $this->savedResolver = DataStore::getConfigResolver();
        $this->file = tempnam(sys_get_temp_dir(), 'taphra_savecancelfix_');
        $pdo = new \PDO('sqlite:' . $this->file);
        $pdo->exec('CREATE TABLE savecancelfix_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');
        $pdo->exec("INSERT INTO savecancelfix_notes (title) VALUES ('kept')");
        $file = $this->file;
        DataStore::setConfigResolver(static fn(string $name): array => [
            'type' => 'sqlite', 'name' => $file, 'host' => '', 'port' => '',
            'user' => '', 'password' => '', 'persistent' => false, 'charset' => 'utf8', 'extra' => [],
        ]);
        DataStore::flushConnections();
        SaveCancelFixNoteDataStore::$allow          = false;
        SaveCancelFixNoteDataStore::$afterSaveCalls = 0;
    }

    /** Put the resolver back and remove the file. */
    protected function tearDown(): void
    {
        SaveCancelFixNoteDataStore::$allow = true;
        DataStore::flushConnections();
        if ($this->savedResolver !== null) {
            DataStore::setConfigResolver($this->savedResolver);
        }
        @unlink($this->file);
    }

    public function testACancelledInsertOfTheActiveRecordReturnsFalse(): void
    {
        $ds = new SaveCancelFixNoteDataStore();
        $ds->resetRecord();
        $ds->fill(['title' => 'new']);

        $this->assertFalse($ds->save());
        $this->assertSame(['kept'], $this->titles());
        $this->assertSame(0, SaveCancelFixNoteDataStore::$afterSaveCalls, 'afterSave() does not run for a cancelled save');
    }

    public function testACancelledSaveOfAnArrayReturnsFalse(): void
    {
        $this->assertFalse((new SaveCancelFixNoteDataStore())->save(['title' => 'new']));
        $this->assertFalse((new SaveCancelFixNoteDataStore())->save(['id' => 1, 'title' => 'changed'], false), 'an update too');
        $this->assertSame([false, false], (new SaveCancelFixNoteDataStore())->save([['title' => 'a'], ['title' => 'b']]));
        $this->assertSame(['kept'], $this->titles());
    }

    public function testACancelledSaveOfARowReturnsFalseAndKeepsTheStoredRow(): void
    {
        SaveCancelFixNoteDataStore::$allow = true;
        $row = SaveCancelFixNoteDataStore::findById(1);
        SaveCancelFixNoteDataStore::$allow = false;

        $row->title = 'changed';
        $this->assertFalse($row->save());
        $this->assertSame(['kept'], $this->titles());
    }

    public function testPushRollsBackAndReturnsFalse(): void
    {
        $this->assertFalse((new SaveCancelFixNoteDataStore())->push(['title' => 'new']));
        $this->assertSame(['kept'], $this->titles());
    }

    public function testCreateThrowsInsteadOfReturningARowThatWasNeverWritten(): void
    {
        try {
            SaveCancelFixNoteDataStore::create(['title' => 'new']);
            $this->fail('create() returned although beforeSave() cancelled the insert');
        } catch (DataStoreException $e) {
            $this->assertStringContainsString('beforeSave() cancelled', $e->getMessage());
        }
        $this->assertSame(['kept'], $this->titles());
    }

    public function testASaveThatIsNotCancelledStillWorks(): void
    {
        SaveCancelFixNoteDataStore::$allow = true;
        $row = SaveCancelFixNoteDataStore::create(['title' => 'new']);

        $this->assertSame('new', $row['title']);
        $this->assertSame(['kept', 'new'], $this->titles());
    }

    /**
     * The stored titles, read with a connection of its own.
     *
     * @return list<string>
     */
    private function titles(): array
    {
        return (new \PDO('sqlite:' . $this->file))->query('SELECT title FROM savecancelfix_notes ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }
}
