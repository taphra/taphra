<?php

use PHPUnit\Framework\TestCase;
use Taphra\Billing\Billing;
use Taphra\Billing\BillingException;
use Taphra\Billing\BillingManager;
use Taphra\Billing\Providers\NullProvider;

/**
 * Unit tests for the Billing package standalone bootstrap path.
 *
 * Uses the 'null' driver throughout — no Stripe API keys required.
 * All tests supply config as a plain PHP array to avoid BillingManager's
 * loadConfig() path, which reads from billing.yml / the framework's Config
 * facade and is not available in the unit test environment.
 *
 * Covers:
 *   1. Billing::configure() stores a BillingManager
 *   2. Billing::reset() nullifies the manager
 *   3. Billing::setManager() injects a pre-built manager
 *   4. BillingManager::defaultProviderName() returns the configured value,
 *      and falls back to 'stripe' when the key is absent
 *   5. BillingManager::provider() resolves the null driver to NullProvider
 *   6. BillingManager::provider() caches provider singletons
 *   7. BillingManager::extend() registers a custom driver class and
 *      clears the existing cached instance for that driver
 *   8. ${ENV_VAR} placeholders are resolved from getenv()
 *   9. Unknown provider driver throws BillingException
 *  10. BillingException factory methods carry correct codes / messages
 *
 * @group unit
 * @group billing
 */
class BillingBootstrapTest extends TestCase
{
    private static array $envVarsSet = [];

    /** Minimal config that uses only the built-in null driver. */
    private function nullConfig(string $default = 'null'): array
    {
        return [
            'default_provider' => $default,
            'providers' => ['null' => ['driver' => 'null']],
        ];
    }

    protected function setUp(): void
    {
        Billing::reset();
    }

    protected function tearDown(): void
    {
        Billing::reset();

        foreach (self::$envVarsSet as $key) {
            putenv($key);
        }
        self::$envVarsSet = [];
    }

    // ── Billing::configure() ──────────────────────────────────────────────────

    public function testConfigureStoresManager(): void
    {
        Billing::configure($this->nullConfig());

        $this->assertInstanceOf(BillingManager::class, Billing::getManager());
    }

    public function testConfigureDefaultProviderNameReflectsConfig(): void
    {
        Billing::configure($this->nullConfig('null'));

        $this->assertSame('null', Billing::defaultProvider());
    }

    public function testConfigureReplacesPreviousManager(): void
    {
        Billing::configure($this->nullConfig());
        $first = Billing::getManager();

        Billing::configure($this->nullConfig());
        $second = Billing::getManager();

        $this->assertNotSame($first, $second);
    }

    // ── Billing::reset() ─────────────────────────────────────────────────────

    public function testResetNullifiesStaticManager(): void
    {
        Billing::configure($this->nullConfig());

        $ref = new ReflectionClass(Billing::class);
        $p   = $ref->getProperty('manager');
        $p->setAccessible(true);

        $this->assertNotNull($p->getValue(null));

        Billing::reset();

        $this->assertNull($p->getValue(null));
    }

    // ── Billing::setManager() ─────────────────────────────────────────────────

    public function testSetManagerInjectsExternalManager(): void
    {
        $manager = new BillingManager($this->nullConfig());
        Billing::setManager($manager);

        $this->assertSame($manager, Billing::getManager());
    }

    public function testGetManagerReturnsSameInstanceOnSubsequentCalls(): void
    {
        Billing::configure($this->nullConfig());

        $this->assertSame(Billing::getManager(), Billing::getManager());
    }

    // ── BillingManager — direct construction ──────────────────────────────────

    public function testBillingManagerConstructedWithArrayConfig(): void
    {
        $manager = new BillingManager($this->nullConfig('null'));

        $this->assertSame('null', $manager->defaultProviderName());
    }

    public function testBillingManagerDefaultProviderNameFallsBackToStripe(): void
    {
        $manager = new BillingManager(['providers' => []]);  // no default_provider key

        $this->assertSame('stripe', $manager->defaultProviderName());
    }

    // ── Provider resolution ───────────────────────────────────────────────────

    public function testProviderReturnsNullProviderForNullDriver(): void
    {
        Billing::configure($this->nullConfig('null'));

        $this->assertInstanceOf(NullProvider::class, Billing::provider('null'));
    }

    public function testProviderWithNoNameReturnsDefaultProvider(): void
    {
        Billing::configure($this->nullConfig('null'));

        $this->assertSame(Billing::provider('null'), Billing::provider());
    }

    public function testProviderCachesSingletonPerName(): void
    {
        Billing::configure($this->nullConfig('null'));

        $this->assertSame(Billing::provider('null'), Billing::provider('null'));
    }

    // ── BillingManager::extend() ──────────────────────────────────────────────

    public function testExtendRegistersCustomDriverClass(): void
    {
        $customFqn = get_class(new class([]) extends NullProvider {});

        $manager = new BillingManager([
            'default_provider' => 'custom',
            'providers' => ['custom' => ['driver' => 'custom']],
        ]);
        $manager->extend('custom', $customFqn);

        $this->assertInstanceOf($customFqn, $manager->provider('custom'));
    }

    public function testExtendClearsExistingCachedInstanceForDriver(): void
    {
        $manager = new BillingManager($this->nullConfig('null'));
        $before  = $manager->provider('null');

        $subFqn = get_class(new class([]) extends NullProvider {});
        $manager->extend('null', $subFqn);

        $after = $manager->provider('null');

        $this->assertNotSame($before, $after);
        $this->assertInstanceOf($subFqn, $after);
    }

    // ── Unknown provider throws BillingException ──────────────────────────────

    public function testUnknownProviderDriverThrowsBillingException(): void
    {
        Billing::configure([
            'default_provider' => 'bogus',
            'providers' => ['bogus' => ['driver' => 'totally_unknown_driver_xyz']],
        ]);

        $this->expectException(BillingException::class);
        Billing::provider('bogus');
    }

    // ── ${ENV_VAR} substitution ───────────────────────────────────────────────

    public function testEnvVarSubstitutionInProviderConfig(): void
    {
        putenv('TPHR_TEST_BILLING_KEY=sk_test_from_env');
        self::$envVarsSet[] = 'TPHR_TEST_BILLING_KEY';

        // Use a capturing subclass so we can inspect what config the provider received
        $capturingFqn = get_class(new class([]) extends NullProvider {
            public array $receivedConfig;
            public function __construct(array $cfg) { $this->receivedConfig = $cfg; }
        });

        $manager = new BillingManager([
            'default_provider' => 'capture',
            'providers' => [
                'capture' => ['driver' => 'capture', 'secret_key' => '${TPHR_TEST_BILLING_KEY}'],
            ],
        ]);
        $manager->extend('capture', $capturingFqn);

        /** @var object $provider */
        $provider = $manager->provider('capture');
        $this->assertSame('sk_test_from_env', $provider->receivedConfig['secret_key']);
    }

    public function testUnsetEnvVarResolvesToEmptyString(): void
    {
        putenv('TPHR_BILLING_UNSET_VAR');  // ensure it's unset
        self::$envVarsSet[] = 'TPHR_BILLING_UNSET_VAR';

        $capturingFqn = get_class(new class([]) extends NullProvider {
            public array $receivedConfig;
            public function __construct(array $cfg) { $this->receivedConfig = $cfg; }
        });

        $manager = new BillingManager([
            'default_provider' => 'capture',
            'providers' => [
                'capture' => ['driver' => 'capture', 'secret_key' => '${TPHR_BILLING_UNSET_VAR}'],
            ],
        ]);
        $manager->extend('capture', $capturingFqn);

        $provider = $manager->provider('capture');
        $this->assertSame('', $provider->receivedConfig['secret_key']);
    }

    // ── BillingException factory methods ──────────────────────────────────────

    public function testProviderNotConfiguredExceptionHasCorrectCode(): void
    {
        $ex = BillingException::providerNotConfigured('paddle');

        $this->assertSame('provider_not_configured', $ex->getProviderCode());
        $this->assertStringContainsString('paddle', $ex->getMessage());
    }

    public function testCardDeclinedExceptionCarriesDeclineCodeAndContext(): void
    {
        $ex = BillingException::cardDeclined('insufficient_funds', ['raw' => 'data']);

        $this->assertSame('insufficient_funds', $ex->getProviderCode());
        $this->assertStringContainsString('insufficient_funds', $ex->getMessage());
        $this->assertSame(['raw' => 'data'], $ex->getContext());
    }

    public function testWebhookSignatureInvalidExceptionHasCorrectCode(): void
    {
        $ex = BillingException::webhookSignatureInvalid();

        $this->assertSame('webhook_signature_invalid', $ex->getProviderCode());
    }

    public function testCustomerNotFoundExceptionContainsCustomerId(): void
    {
        $ex = BillingException::customerNotFound('cus_abc123');

        $this->assertStringContainsString('cus_abc123', $ex->getMessage());
        $this->assertSame('customer_not_found', $ex->getProviderCode());
    }
}
