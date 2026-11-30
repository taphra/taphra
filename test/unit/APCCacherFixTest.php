<?php

namespace Taphra\Cache {
    // Stand-ins for the APCu functions, for an image without ext-apcu: an
    // unqualified call in this namespace finds them before the global ones.
    if (!\extension_loaded('apcu') && !\function_exists(__NAMESPACE__ . '\\apcu_store')) {
        function apcu_store($key, $var, $ttl = 0)
        {
            \APCCacherFixStore::$data[$key] = $var;
            return true;
        }

        function apcu_fetch($key, &$success = null)
        {
            $success = \array_key_exists($key, \APCCacherFixStore::$data);
            return $success ? \APCCacherFixStore::$data[$key] : false;
        }

        function apcu_add($key, $var, $ttl = 0)
        {
            if (\array_key_exists($key, \APCCacherFixStore::$data)) {
                return false;
            }
            \APCCacherFixStore::$data[$key] = $var;
            return true;
        }

        function apcu_delete($key)
        {
            foreach (\array_keys(\APCCacherFixStore::$data) as $stored) {
                $match = $key instanceof \APCUIterator ? \preg_match($key->pattern, $stored) === 1 : $stored === $key;
                if ($match) {
                    unset(\APCCacherFixStore::$data[$stored]);
                }
            }
            return true;
        }
    }
}

namespace {
    use PHPUnit\Framework\TestCase;
    use Taphra\Cache\APCCacher;

    if (!\extension_loaded('apcu') && !class_exists('APCUIterator', false)) {
        /** Stands in for the extension's APCUIterator: only the key pattern is used. */
        class APCUIterator
        {
            public function __construct(public string $pattern) {}
        }
    }

    /** What the stand-in functions store. */
    class APCCacherFixStore
    {
        public static array $data = [];
    }

    /** The keys an app without APP_HANDLE gets from genKey(): the bare md5. */
    class APCCacherFixNoHandle extends APCCacher
    {
        public function genKey(mixed $name): string
        {
            return md5((string) $name);
        }
    }

    /**
     * Without APP_HANDLE, clear() looked for keys starting with "." while
     * genKey() writes the bare md5: nothing was cleared.
     */
    class APCCacherFixTest extends TestCase
    {
        protected function setUp(): void
        {
            if (\extension_loaded('apcu')) {
                $this->markTestSkipped('ext-apcu is loaded: the stand-in functions are not installed.');
            }
            APCCacherFixStore::$data = [];
        }

        public function testClearWithoutAnAppHandleRemovesTheKeysGenKeyWrote(): void
        {
            $cacher = new APCCacherFixNoHandle();
            $cacher->write('a', 1);
            $cacher->write('b', 2);
            APCCacherFixStore::$data['otherapp.' . md5('x')] = serialize('x');

            $this->assertTrue($cacher->clear());
            $this->assertSame(['otherapp.' . md5('x')], array_keys(APCCacherFixStore::$data));
        }

        public function testClearWithAnAppHandleKeepsOtherAppsEntries(): void
        {
            $cacher = new APCCacher();
            $cacher->write('a', 1);
            $found = false;
            $this->assertSame(1, $cacher->read('a', $found));
            $this->assertTrue($found);
            APCCacherFixStore::$data['otherapp.' . md5('x')] = serialize('x');

            $cacher->clear();
            $this->assertSame(['otherapp.' . md5('x')], array_keys(APCCacherFixStore::$data));
            $cacher->clear('otherapp');
            $this->assertSame([], APCCacherFixStore::$data);
        }

        /** Review F05/F06: claims need an atomic add, apcu_add() here. */
        public function testAddUsesApcuAddAndStoresOnlyOnce(): void
        {
            $cacher = new APCCacher();
            $this->assertTrue($cacher->add('claim', 'first', 60));
            $this->assertFalse($cacher->add('claim', 'second', 60));
            $found = false;
            $this->assertSame('first', $cacher->read('claim', $found));
        }

        /** Review F13: release a claim with a compare-and-delete that add() cannot interleave with. */
        public function testDeleteIfEqualsDeletesOnlyTheValueGivenAndFreesItsLock(): void
        {
            $cacher = new APCCacher();
            $cacher->add('claim', 'token-b', 60);
            $this->assertFalse($cacher->deleteIfEquals('claim', 'token-a'));
            $this->assertTrue($cacher->deleteIfEquals('claim', 'token-b'));
            $this->assertSame([], APCCacherFixStore::$data, 'the claim and every lock key are gone');
        }

        public function testAHeldKeyLockFailsClosed(): void
        {
            $cacher = new APCCacher();
            APCCacherFixStore::$data[$cacher->genKey('__lock__claim')] = 'another-request';
            $this->expectException(\Taphra\TaphraException::class);
            $this->expectExceptionMessage('Could not lock');
            $cacher->deleteIfEquals('claim', 'token');
        }

        /** Review F12: cached DataStore rows came back as __PHP_Incomplete_Class. */
        public function testDataStoreRowsRoundTripAndOtherObjectsDoNot(): void
        {
            $cacher = new APCCacher();
            $cacher->write('row', new \Taphra\DataStoreRow(['id' => 1, 'name' => 'Alice']));
            $cacher->write('other', new ArrayObject([1]));
            $found = false;
            $row = $cacher->read('row', $found);
            $this->assertInstanceOf(\Taphra\DataStoreRow::class, $row);
            $this->assertSame('Alice', $row['name']);
            $this->assertInstanceOf(__PHP_Incomplete_Class::class, $cacher->read('other', $found));
            $this->assertFalse($cacher->read('missing', $found));
            $this->assertFalse($found);
        }
    }
}
