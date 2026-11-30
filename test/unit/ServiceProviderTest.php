<?php

use PHPUnit\Framework\TestCase;
use Taphra\Container\Container;
use Taphra\ServiceProvider;
use Taphra\ProviderLoader;
use Taphra\Config;

/**
 * Unit tests for the ServiceProvider / ProviderLoader system.
 *
 * All tests use in-memory provider classes defined at the bottom of this file.
 * No filesystem or database access required.
 */
class ServiceProviderTest extends TestCase
{
    protected function setUp(): void
    {
        ProviderLoader::reset();
    }

    // ── ServiceProvider base class ────────────────────────────────────────────

    public function testRegisterReceivesContainer(): void
    {
        $container = new Container();
        $provider  = new RegisterRecordingProvider($container);
        $provider->register();

        $this->assertTrue($container->has('registered_service'));
    }

    public function testBootIsCalledAfterRegister(): void
    {
        $container = new Container();
        $provider  = new OrderTrackingProvider($container);
        $provider->register();
        $provider->boot();

        $this->assertSame(['register', 'boot'], $provider->calls);
    }

    public function testBootIsNoopByDefault(): void
    {
        $container = new Container();

        // MinimalProvider only implements register() — boot() should be callable
        $provider = new MinimalProvider($container);
        $provider->register();
        $provider->boot();   // must not throw

        $this->assertTrue($container->has('minimal'));
    }

    // ── ProviderLoader — manual discovery ─────────────────────────────────────

    public function testBootRunsRegisterOnProvider(): void
    {
        $container = new Container();

        // Inject the provider class directly via Config override
        Config::set('app.providers', [RegisterRecordingProvider::class]);

        ProviderLoader::boot($container);

        $this->assertTrue($container->has('registered_service'));
    }

    public function testBootRunsTwoPhaseOrder(): void
    {
        $log       = [];
        $container = new Container();

        // Bind a shared log array into the container so both providers can append to it
        $container->instance('phase_log', $log);

        Config::set('app.providers', [
            PhaseLogProviderA::class,
            PhaseLogProviderB::class,
        ]);

        ProviderLoader::boot($container);

        // Expected order: A.register, B.register, A.boot, B.boot
        $this->assertSame(
            ['A.register', 'B.register', 'A.boot', 'B.boot'],
            $container->get('phase_log')
        );
    }

    public function testBootIsIdempotent(): void
    {
        $container = new Container();
        Config::set('app.providers', [CountingProvider::class]);

        ProviderLoader::boot($container);
        ProviderLoader::boot($container);   // second call must be a no-op
        ProviderLoader::boot($container);

        $this->assertSame(1, $container->get('register_count'));
    }

    public function testResetAllowsReboot(): void
    {
        $container = new Container();
        Config::set('app.providers', [CountingProvider::class]);

        ProviderLoader::boot($container);
        ProviderLoader::reset();
        ProviderLoader::boot($container);   // should run again

        $this->assertSame(2, $container->get('register_count'));
    }

    public function testMultipleProvidersAllRegister(): void
    {
        $container = new Container();
        Config::set('app.providers', [
            RegisterRecordingProvider::class,
            MinimalProvider::class,
        ]);

        ProviderLoader::boot($container);

        $this->assertTrue($container->has('registered_service'));
        $this->assertTrue($container->has('minimal'));
    }

    public function testNonExistentClassInConfigIsSkipped(): void
    {
        $container = new Container();
        Config::set('app.providers', [
            'App\\Providers\\DoesNotExistProvider',
            MinimalProvider::class,
        ]);

        ProviderLoader::boot($container);   // must not throw

        $this->assertTrue($container->has('minimal'));
    }

    public function testNonProviderClassInConfigIsSkipped(): void
    {
        $container = new Container();
        Config::set('app.providers', [
            \stdClass::class,   // exists but is not a ServiceProvider
            MinimalProvider::class,
        ]);

        ProviderLoader::boot($container);

        $this->assertTrue($container->has('minimal'));
        $this->assertFalse($container->has('stdclass_was_booted'));
    }

    public function testEmptyProvidersListBootsCleanly(): void
    {
        $container = new Container();
        Config::set('app.providers', []);

        ProviderLoader::boot($container);   // must not throw

        $this->assertFalse($container->has('anything'));
    }

    // ── ProviderLoader::discover() ────────────────────────────────────────────

    public function testDiscoverDeduplicatesClasses(): void
    {
        Config::set('app.providers', [
            MinimalProvider::class,
            MinimalProvider::class,   // duplicate
        ]);

        $classes = ProviderLoader::discover();

        $this->assertSame(1, count(array_filter($classes, fn($c) => $c === MinimalProvider::class)));
    }

    // ── Container bindings made in providers are resolvable ───────────────────

    public function testServiceBoundInProviderIsResolvable(): void
    {
        $container = new Container();
        Config::set('app.providers', [ServiceBindingProvider::class]);

        ProviderLoader::boot($container);

        $service = $container->get('greeting');
        $this->assertSame('hello from provider', $service);
    }

    public function testBootCanAccessServiceRegisteredByRegister(): void
    {
        $container = new Container();
        Config::set('app.providers', [BootAccessesRegisterProvider::class]);

        ProviderLoader::boot($container);

        // The provider's boot() should have resolved 'base_value' and
        // stored a derived value under 'derived_value'
        $this->assertSame('base_derived', $container->get('derived_value'));
    }
}

// ── Test fixture providers ────────────────────────────────────────────────────

class RegisterRecordingProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('registered_service', true);
    }
}

class MinimalProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('minimal', true);
    }
}

class OrderTrackingProvider extends ServiceProvider
{
    public array $calls = [];

    public function register(): void { $this->calls[] = 'register'; }
    public function boot(): void     { $this->calls[] = 'boot'; }
}

class CountingProvider extends ServiceProvider
{
    public function register(): void
    {
        $count = $this->app->has('register_count') ? $this->app->get('register_count') : 0;
        // Re-instance to increment (Container caches instances — use a workaround for testing)
        $container = $this->app;
        $container->bind('register_count', fn() => $count + 1);
        // Force re-resolution by re-binding
        unset($container);   // no-op; just document intent
        $this->app->instance('register_count', $count + 1);
    }
}

class PhaseLogProviderA extends ServiceProvider
{
    public function register(): void
    {
        // Append directly — the log is a mutable array reference via ArrayObject
        // but since Container caches the value, we use a direct instance trick
        $log   = $this->app->get('phase_log');
        $log[] = 'A.register';
        $this->app->instance('phase_log', $log);
    }

    public function boot(): void
    {
        $log   = $this->app->get('phase_log');
        $log[] = 'A.boot';
        $this->app->instance('phase_log', $log);
    }
}

class PhaseLogProviderB extends ServiceProvider
{
    public function register(): void
    {
        $log   = $this->app->get('phase_log');
        $log[] = 'B.register';
        $this->app->instance('phase_log', $log);
    }

    public function boot(): void
    {
        $log   = $this->app->get('phase_log');
        $log[] = 'B.boot';
        $this->app->instance('phase_log', $log);
    }
}

class ServiceBindingProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('greeting', fn() => 'hello from provider');
    }
}

class BootAccessesRegisterProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('base_value', 'base');
    }

    public function boot(): void
    {
        $base = $this->app->get('base_value');
        $this->app->instance('derived_value', $base . '_derived');
    }
}
