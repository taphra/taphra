<?php

use PHPUnit\Framework\TestCase;
use Taphra\Billing\BillingManager;
use Taphra\Billing\Providers\NullProvider;

/**
 * Regression tests for BillingManager: "${NAME}" placeholders also read
 * $_ENV, as Billing::configure() documents.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('billing')]
class BillingManagerFixTest extends TestCase
{
    private const VAR = 'TPHR_BILLING_FIX_ENV_ONLY';

    protected function setUp(): void
    {
        putenv(self::VAR);
        unset($_ENV[self::VAR]);
    }

    protected function tearDown(): void
    {
        putenv(self::VAR);
        unset($_ENV[self::VAR]);
    }

    public function testPlaceholderResolvesFromEnvSuperglobal(): void
    {
        // Set in $_ENV only, as .env loaders that do not call putenv() leave it.
        $_ENV[self::VAR] = 'sk_test_from_dollar_env';
        $this->assertFalse(getenv(self::VAR));

        $this->assertSame('sk_test_from_dollar_env', $this->resolvedSecret('${' . self::VAR . '}'));
    }

    public function testGetenvWinsOverEnvSuperglobal(): void
    {
        putenv(self::VAR . '=from_getenv');
        $_ENV[self::VAR] = 'from_dollar_env';

        $this->assertSame('from_getenv', $this->resolvedSecret('${' . self::VAR . '}'));
    }

    public function testUnsetVariableStillGivesEmptyString(): void
    {
        $this->assertSame('', $this->resolvedSecret('${' . self::VAR . '}'));
    }

    /** The secret_key a provider receives when its config holds $value. */
    private function resolvedSecret(string $value): string
    {
        $capturing = get_class(new class([]) extends NullProvider {
            public array $receivedConfig = [];
            public function __construct(array $cfg) { $this->receivedConfig = $cfg; }
        });

        $manager = new BillingManager([
            'default_provider' => 'capture',
            'providers'        => ['capture' => ['driver' => 'capture', 'secret_key' => $value]],
        ]);
        $manager->extend('capture', $capturing);

        return $manager->provider('capture')->receivedConfig['secret_key'];
    }
}
