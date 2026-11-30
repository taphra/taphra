<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Billing\BillingServiceProvider;
use Taphra\Billing\Console\BillingMigrateCommand;
use Taphra\Billing\DataStore\BillingCustomerDataStore;
use Taphra\Billing\DataStore\BillingSubscriptionDataStore;
use Taphra\Container\Container;

/**
 * Billing console commands and DataStore classes load and run.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('billing')]
class BillingConsoleTest extends TestCase
{
    public function testBillingDataStoreClassesLoad(): void
    {
        // They used to redeclare DataStore's untyped properties with a type: a fatal error on load.
        $this->assertTrue(class_exists(BillingCustomerDataStore::class));
        $this->assertTrue(class_exists(BillingSubscriptionDataStore::class));
    }

    public function testServiceProviderRegistersCommandsWithTheConsole(): void
    {
        $console   = new Application();
        $container = new Container();
        $container->instance('console', $console);

        $provider = new BillingServiceProvider($container);
        $provider->register();
        $provider->boot();

        $this->assertTrue($console->has('billing:migrate'));
        $this->assertTrue($console->has('billing:sync'));
        $this->assertTrue($console->has('billing:webhooks'));
    }

    public function testMigrateCreatesTheBillingTables(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available');
        }

        $file = tempnam(sys_get_temp_dir(), 'taphra_billing_');
        try {
            foreach ([
                'type' => 'sqlite', 'name' => $file, 'host' => '', 'port' => '',
                'user' => '', 'password' => '', 'extra' => [], 'persistent' => false, 'charset' => 'utf8',
            ] as $k => $v) {
                \Taphra\Config::set('databases.billing_mig.' . $k, $v);
            }

            $tester = new CommandTester(new BillingMigrateCommand());
            $code   = $tester->execute(['--connection' => 'billing_mig']);

            $this->assertSame(0, $code, $tester->getDisplay());
            $pdo    = new \PDO('sqlite:' . $file);
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN);
            $this->assertContains('billing_customers', $tables);
            $this->assertContains('billing_subscriptions', $tables);
        } finally {
            @unlink($file);
        }
    }
}
