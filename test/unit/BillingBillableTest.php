<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Billing\Billable;
use Taphra\Billing\Billing;
use Taphra\Billing\BillingManager;

/**
 * Billable reads the model's row from the model itself (DataStores have no
 * getRow()), and the billing tables use the configured connection.
 */
#[Group('unit')]
class BillingBillableTest extends TestCase
{
    protected function tearDown(): void
    {
        Billing::reset();
    }

    public function testADataStoreGivesItsActiveRecord(): void
    {
        $ds = (new ReflectionClass(BillableTestDataStore::class))->newInstanceWithoutConstructor();
        $record = new ReflectionProperty(\Taphra\DataStore::class, 'activeRecord');
        $record->setValue($ds, ['id' => '12', 'email' => 'a@example.com', 'name' => 'Ada']);

        $this->assertSame(12, $this->call($ds, 'billableId'));
        $this->assertSame('a@example.com', $this->call($ds, 'billableEmail'));
        $this->assertSame('Ada', $this->call($ds, 'billableName'));
    }

    public function testAPlainModelWithToArrayWorksToo(): void
    {
        $model = new class {
            use Billable;
            public function toArray(): array { return ['id' => 3, 'email' => 'b@example.com']; }
        };

        $this->assertSame(3, $this->call($model, 'billableId'));
        $this->assertSame('b@example.com', $this->call($model, 'billableName'), 'the name falls back to the email');
    }

    public function testTheConnectionComesFromTheBillingConfig(): void
    {
        Billing::setManager(new BillingManager(['default_provider' => 'null', 'connection' => 'billing_db', 'providers' => ['null' => ['driver' => 'null']]]));

        $this->assertSame('billing_db', Billing::connection());
    }

    public function testWithoutConfigTheAppsBaseDataStoreConnectionIsUsed(): void
    {
        Billing::setManager(new BillingManager(['default_provider' => 'null', 'providers' => ['null' => ['driver' => 'null']]]));

        // The test app has no App\DataStores\AppDataStore: the package default.
        $this->assertFalse(class_exists('App\\DataStores\\AppDataStore'));
        $this->assertSame('main', Billing::connection());
    }

    private function call(object $model, string $method): mixed
    {
        return (new ReflectionMethod($model, $method))->invoke($model);
    }
}

/** A DataStore with the trait (built without its constructor: no database). */
class BillableTestDataStore extends \Taphra\DataStore
{
    use Billable;
}
