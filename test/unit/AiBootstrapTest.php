<?php

use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;
use Taphra\Ai\AiConfig;
use Taphra\Ai\AiException;

/**
 * Unit tests for the AI package standalone bootstrap path.
 *
 * Tests AI::configure() and AiConfig in isolation, with no live API calls.
 *
 * The test environment runs inside the full Taphra bootstrap, which creates
 * test/fixtures/app/tmp/config.cache.php (when optimize ran). AiConfig::load() checks that file FIRST and
 * uses it when present, meaning a plain AiConfig::reset() + configure() would
 * still read the file cache. To test the standalone path authentically, the
 * installConfig() helper uses AiConfig::restore() to install both the resolver
 * and the loaded config, which is what load() produces in a bare environment
 * where no cache file exists. Each test saves the state with snapshot() and
 * puts it back in tearDown().
 *
 * Covers:
 *   1. AI::configure() installs a resolver and clears the instance cache
 *   2. AiConfig::get() resolves dot-notation keys
 *   3. AiConfig::provider() returns the full provider config block
 *   4. AiConfig::defaultProvider() returns the configured default
 *   5. AiConfig::reset() clears the cached config (resolver stays active)
 *   6. ${ENV_VAR} placeholders are resolved from getenv() / $_ENV
 *   7. Unknown provider name throws AiException
 *   8. setConfigResolver() updates the resolver and clears the cache
 *   9. snapshot() / restore() save and put back the config state
 *
 * @group unit
 * @group ai
 */
class AiBootstrapTest extends TestCase
{
    private static array $envVarsSet = [];

    private array $savedConfig = [];

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Simulate AI::configure() as it behaves in a true standalone environment
     * (no config.cache.php). Installs the resolver AND the loaded config so
     * load() returns test data without checking the file cache.
     */
    private function installConfig(array $config): void
    {
        AI::reset();
        AiConfig::restore(['config' => $config, 'resolver' => static fn() => $config]);
    }

    protected function setUp(): void
    {
        $this->savedConfig = AiConfig::snapshot();
    }

    protected function tearDown(): void
    {
        AI::reset();
        AiConfig::restore($this->savedConfig);

        foreach (self::$envVarsSet as $key) {
            putenv($key);
        }
        self::$envVarsSet = [];
    }

    // ── AI::configure() ───────────────────────────────────────────────────────

    public function testConfigureInstallsResolver(): void
    {
        AI::configure([
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-test', 'model' => 'gpt-4o']],
        ]);

        $resolver = AiConfig::snapshot()['resolver'];
        $this->assertIsCallable($resolver);

        $resolved = $resolver();
        $this->assertSame('openai', $resolved['default_provider']);
    }

    public function testConfigureClearsConfigCache(): void
    {
        // Prime the cache with something
        AiConfig::restore(['config' => ['default_provider' => 'old'], 'resolver' => null]);

        AI::configure(['default_provider' => 'openai', 'providers' => []]);

        // configure() calls setConfigResolver() which clears the loaded config
        $this->assertNull(AiConfig::snapshot()['config']);
    }

    public function testConfigureClearsInstanceCache(): void
    {
        // Simulate a cached instance
        $ref = new ReflectionClass(AI::class);
        $p   = $ref->getProperty('instances');
        $p->setAccessible(true);
        $p->setValue(null, ['anthropic' => new stdClass()]);

        AI::configure(['default_provider' => 'anthropic', 'providers' => []]);

        $this->assertSame([], $p->getValue(null));
    }

    // ── AiConfig::get() ───────────────────────────────────────────────────────

    public function testGetReturnsTopLevelKey(): void
    {
        $this->installConfig(['default_provider' => 'ollama', 'providers' => []]);

        $this->assertSame('ollama', AiConfig::get('default_provider'));
    }

    public function testGetDotNotationReachesNestedKey(): void
    {
        $this->installConfig([
            'default_provider' => 'openai',
            'providers' => [
                'openai' => ['api_key' => 'sk-unit-test', 'model' => 'gpt-4o'],
            ],
        ]);

        $this->assertSame('sk-unit-test', AiConfig::get('providers.openai.api_key'));
        $this->assertSame('gpt-4o',       AiConfig::get('providers.openai.model'));
    }

    public function testGetReturnsDefaultForMissingKey(): void
    {
        $this->installConfig(['default_provider' => 'anthropic', 'providers' => []]);

        $this->assertSame('fallback', AiConfig::get('providers.anthropic.api_key', 'fallback'));
        $this->assertNull(AiConfig::get('nonexistent'));
    }

    public function testGetReturnsNullForMissingTopLevelKey(): void
    {
        $this->installConfig([]);

        $this->assertNull(AiConfig::get('no_such_key'));
    }

    // ── AiConfig::provider() ──────────────────────────────────────────────────

    public function testProviderReturnsFullConfigBlock(): void
    {
        $this->installConfig([
            'default_provider' => 'anthropic',
            'providers' => [
                'anthropic' => ['api_key' => 'ant-key', 'model' => 'claude-opus-4-6'],
            ],
        ]);

        $cfg = AiConfig::provider('anthropic');

        $this->assertSame('ant-key',         $cfg['api_key']);
        $this->assertSame('claude-opus-4-6', $cfg['model']);
    }

    public function testProviderReturnsEmptyArrayForUnknownProvider(): void
    {
        $this->installConfig(['default_provider' => 'anthropic', 'providers' => []]);

        $this->assertSame([], AiConfig::provider('nonexistent'));
    }

    // ── AiConfig::defaultProvider() ───────────────────────────────────────────

    public function testDefaultProviderReturnsConfiguredValue(): void
    {
        $this->installConfig(['default_provider' => 'ollama', 'providers' => []]);

        $this->assertSame('ollama', AiConfig::defaultProvider());
    }

    public function testDefaultProviderFallsBackToAnthropicWhenKeyAbsent(): void
    {
        $this->installConfig([]);  // no default_provider key

        $this->assertSame('anthropic', AiConfig::defaultProvider());
    }

    // ── AiConfig::reset() ────────────────────────────────────────────────────

    public function testResetClearsCachedConfigSoResolverIsCalledAgain(): void
    {
        $calls = 0;

        // Install a resolver and a loaded config (simulating a previous load)
        AiConfig::restore([
            'config'   => ['default_provider' => 'openai', 'providers' => []],
            'resolver' => function () use (&$calls) {
                $calls++;
                return ['default_provider' => 'openai', 'providers' => []];
            },
        ]);

        AiConfig::get('default_provider');  // hits the loaded config: $calls stays 0
        $this->assertSame(0, $calls);

        AiConfig::reset();

        // After reset the resolver would be called again on next get(), but only
        // in a bare environment (no cache file). We verify the config is cleared
        // and the resolver kept.
        $this->assertNull(AiConfig::snapshot()['config']);
        $this->assertIsCallable(AiConfig::snapshot()['resolver']);
    }

    // ── ${ENV_VAR} substitution ───────────────────────────────────────────────

    public function testEnvVarSubstitutionInProviderConfigViaProviderMethod(): void
    {
        putenv('TPHR_TEST_AI_KEY=secret-from-env');
        self::$envVarsSet[] = 'TPHR_TEST_AI_KEY';

        // Config with placeholder: install directly so load() returns it
        $this->installConfig([
            'default_provider' => 'openai',
            'providers' => [
                'openai' => ['api_key' => '${TPHR_TEST_AI_KEY}', 'model' => 'gpt-4o'],
            ],
        ]);

        // provider() calls resolveEnv() on each value
        $cfg = AiConfig::provider('openai');
        $this->assertSame('secret-from-env', $cfg['api_key']);
    }

    public function testEnvVarSubstitutionViaDotGet(): void
    {
        putenv('TPHR_TEST_AI_MODEL=claude-opus-4-6');
        self::$envVarsSet[] = 'TPHR_TEST_AI_MODEL';

        $this->installConfig([
            'default_provider' => 'anthropic',
            'providers' => [
                'anthropic' => ['api_key' => 'key', 'model' => '${TPHR_TEST_AI_MODEL}'],
            ],
        ]);

        $this->assertSame('claude-opus-4-6', AiConfig::get('providers.anthropic.model'));
    }

    public function testUnsetEnvVarResolvesToEmptyString(): void
    {
        putenv('TPHR_NONEXISTENT_AI_VAR');  // ensure it's unset
        self::$envVarsSet[] = 'TPHR_NONEXISTENT_AI_VAR';

        $this->installConfig([
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => '${TPHR_NONEXISTENT_AI_VAR}', 'model' => 'gpt-4o']],
        ]);

        $cfg = AiConfig::provider('openai');
        $this->assertSame('', $cfg['api_key']);
    }

    // ── Unknown provider throws AiException ───────────────────────────────────

    public function testUnknownProviderNameThrowsAiException(): void
    {
        $this->installConfig([
            'default_provider' => 'anthropic',
            'providers' => [],
        ]);

        $this->expectException(AiException::class);
        AI::provider('provider_that_does_not_exist_xyz');
    }

    // ── setConfigResolver() lower-level API ───────────────────────────────────

    public function testSetConfigResolverStoresCallable(): void
    {
        $fn = static fn() => ['default_provider' => 'ollama', 'providers' => []];
        AiConfig::setConfigResolver($fn);

        $stored = AiConfig::snapshot()['resolver'];
        $this->assertSame($fn, $stored);
    }

    public function testSetConfigResolverClearsConfigCache(): void
    {
        // Prime the cache
        AiConfig::restore(['config' => ['stale' => true]]);

        AiConfig::setConfigResolver(static fn() => []);

        $this->assertNull(AiConfig::snapshot()['config'], 'setConfigResolver() must clear the config cache');
    }

    // ── Multiple providers ────────────────────────────────────────────────────

    public function testMultipleProvidersAccessibleByName(): void
    {
        $this->installConfig([
            'default_provider' => 'anthropic',
            'providers' => [
                'anthropic' => ['api_key' => 'ant-key', 'model' => 'claude-opus-4-6'],
                'openai'    => ['api_key' => 'oai-key', 'model' => 'gpt-4o'],
                'ollama'    => ['base_url' => 'http://localhost:11434', 'model' => 'llama3'],
            ],
        ]);

        $this->assertSame('ant-key',               AiConfig::provider('anthropic')['api_key']);
        $this->assertSame('oai-key',               AiConfig::provider('openai')['api_key']);
        $this->assertSame('http://localhost:11434', AiConfig::provider('ollama')['base_url']);
    }

    // ── snapshot() / restore() ────────────────────────────────────────────────

    public function testSnapshotAndRestoreRoundTrip(): void
    {
        $resolver = static fn() => ['default_provider' => 'openai'];
        AiConfig::restore(['config' => ['default_provider' => 'ollama'], 'resolver' => $resolver]);
        $saved = AiConfig::snapshot();

        AI::configure(['default_provider' => 'anthropic']);
        $this->assertNotSame($resolver, AiConfig::snapshot()['resolver']);

        AiConfig::restore($saved);
        $this->assertSame(['config' => ['default_provider' => 'ollama'], 'resolver' => $resolver], AiConfig::snapshot());
        $this->assertSame('ollama', AiConfig::defaultProvider());
    }

    public function testRestoreWithEmptySnapshotClearsTheState(): void
    {
        AiConfig::restore(['config' => ['default_provider' => 'ollama'], 'resolver' => static fn() => []]);
        AiConfig::restore([]);
        $this->assertSame(['config' => null, 'resolver' => null], AiConfig::snapshot());
    }

    public function testRestoreRejectsAResolverThatIsNotCallable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AiConfig::restore(['config' => [], 'resolver' => 'no_such_function_xyz']);
    }

    // ── AI::reset() ───────────────────────────────────────────────────────────

    public function testResetClearsInstanceCache(): void
    {
        $ref = new ReflectionClass(AI::class);
        $p   = $ref->getProperty('instances');
        $p->setAccessible(true);

        // Simulate a populated instance cache
        $p->setValue(null, ['anthropic' => new stdClass()]);

        AI::reset();

        $this->assertSame([], $p->getValue(null));
    }
}
