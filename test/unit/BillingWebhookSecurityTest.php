<?php

require_once __DIR__ . '/Support/ArrayPsr16Cache.php';

use PHPUnit\Framework\TestCase;
use Taphra\Billing\Billing;
use Taphra\Billing\BillingController;
use Taphra\Billing\BillingException;
use Taphra\Billing\BillingManager;
use Taphra\Billing\Providers\NullProvider;
use Taphra\Billing\Providers\StripeProvider;
use Taphra\Billing\Results\WebhookEvent;
use Taphra\FrontController;

/**
 * Webhook hardening: only configured providers resolve, the null provider
 * refuses unsigned webhooks outside tests, Stripe checks every v1 signature
 * and accepts each event id once, and the webhook controller works under
 * the router.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('billing')]
class BillingWebhookSecurityTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        Billing::reset();
        unset($_SERVER['HTTP_STRIPE_SIGNATURE'], $_SERVER['HTTP_X_BILLING_SIGNATURE']);
    }

    protected function tearDown(): void
    {
        Billing::reset();
        unset($_SERVER['HTTP_STRIPE_SIGNATURE'], $_SERVER['HTTP_X_BILLING_SIGNATURE']);
    }

    private function stripe(?ArrayPsr16Cache $cache = null, array $extra = []): StripeProvider
    {
        $p = new StripeProvider(array_merge(['secret_key' => 'sk_test_x', 'webhook_secret' => self::SECRET], $extra));
        $p->setWebhookCache($cache ?? new ArrayPsr16Cache());
        return $p;
    }

    private function payload(string $id = 'evt_1'): string
    {
        return (string) json_encode([
            'id'      => $id,
            'type'    => 'customer.subscription.created',
            'created' => time(),
            'data'    => ['object' => ['id' => 'sub_1', 'customer' => 'cus_1', 'status' => 'active']],
        ]);
    }

    private function sig(string $body, string $secret = self::SECRET, ?int $t = null): string
    {
        $t = $t ?? time();
        return hash_hmac('sha256', "$t.$body", $secret);
    }

    // ── Provider resolution ───────────────────────────────────────────────────

    public function testNullProviderIsNotResolvedWhenNotConfigured(): void
    {
        $manager = new BillingManager([
            'default_provider' => 'stripe',
            'providers'        => ['stripe' => ['secret_key' => 'sk', 'webhook_secret' => self::SECRET]],
        ]);

        try {
            $manager->provider('null');
            $this->fail('An unconfigured provider name must not resolve');
        } catch (BillingException $e) {
            $this->assertSame('provider_not_configured', $e->getProviderCode());
        }
    }

    public function testBuiltInDriverNameIsNotResolvedWithoutConfig(): void
    {
        $this->expectException(BillingException::class);
        (new BillingManager(['providers' => []]))->provider('stripe');
    }

    public function testConfiguredNullProviderStillResolves(): void
    {
        $manager = new BillingManager(['default_provider' => 'null', 'providers' => ['null' => ['driver' => 'null']]]);
        $this->assertInstanceOf(NullProvider::class, $manager->provider());
    }

    // ── NullProvider webhooks ─────────────────────────────────────────────────

    public function testNullProviderRefusesWebhooksOutsideTests(): void
    {
        $prod = new class([]) extends NullProvider {
            protected function testRunnerActive(): bool { return false; }
        };

        $saved = getenv('APP_ENV');
        putenv('APP_ENV=prod');
        try {
            $this->expectException(BillingException::class);
            $prod->parseWebhook('{"type":"billing.subscription.created"}', '');
        } finally {
            $saved === false ? putenv('APP_ENV') : putenv("APP_ENV=$saved");
        }
    }

    public function testNullProviderAcceptsWebhooksWhenAppEnvIsTesting(): void
    {
        $prod = new class([]) extends NullProvider {
            protected function testRunnerActive(): bool { return false; }
        };

        $saved = getenv('APP_ENV');
        putenv('APP_ENV=testing');
        try {
            $event = $prod->parseWebhook('{"id":"evt_x","type":"billing.unknown"}', '');
            $this->assertSame('evt_x', $event->id);
        } finally {
            $saved === false ? putenv('APP_ENV') : putenv("APP_ENV=$saved");
        }
    }

    public function testNullProviderExplicitFlagWins(): void
    {
        $prod = new class(['allow_unsigned_webhooks' => true]) extends NullProvider {
            protected function testRunnerActive(): bool { return false; }
        };
        $this->assertInstanceOf(WebhookEvent::class, $prod->parseWebhook('{}', ''));

        $off = new NullProvider(['allow_unsigned_webhooks' => false]);
        $this->expectException(BillingException::class);
        $off->parseWebhook('{}', '');
    }

    public function testNullProviderStillAcceptsWebhooksInTests(): void
    {
        $event = (new NullProvider())->parseWebhook('{"id":"evt_t","type":"billing.unknown"}', '');
        $this->assertSame('evt_t', $event->id);
    }

    // ── Stripe signatures ─────────────────────────────────────────────────────

    public function testStripeAcceptsAMatchingV1InAnyPosition(): void
    {
        $t    = time();
        $body = $this->payload('evt_rot_1');
        $hdr  = "t=$t,v1=" . $this->sig($body, 'rolled_old_secret', $t) . ',v1=' . $this->sig($body, self::SECRET, $t);
        $this->assertSame('evt_rot_1', $this->stripe()->parseWebhook($body, $hdr)->id);

        $body = $this->payload('evt_rot_2');
        $hdr  = "t=$t,v1=" . $this->sig($body, self::SECRET, $t) . ',v1=' . $this->sig($body, 'rolled_old_secret', $t);
        $this->assertSame('evt_rot_2', $this->stripe()->parseWebhook($body, $hdr)->id);
    }

    public function testStripeRejectsWhenNoV1Matches(): void
    {
        $t    = time();
        $body = $this->payload();
        $hdr  = "t=$t,v1=" . $this->sig($body, 'a', $t) . ',v1=' . $this->sig($body, 'b', $t) . ',v0=' . $this->sig($body, self::SECRET, $t);

        $this->expectException(BillingException::class);
        $this->stripe()->parseWebhook($body, $hdr);
    }

    public function testStripeRejectsNonNumericTimestamp(): void
    {
        $body = $this->payload();
        $this->expectException(BillingException::class);
        $this->stripe()->parseWebhook($body, 't=abc,v1=' . hash_hmac('sha256', "abc.$body", self::SECRET));
    }

    // ── Stripe replay protection ──────────────────────────────────────────────

    public function testStripeRejectsAReplayedEventWithinTheWindow(): void
    {
        $t     = time();
        $body  = $this->payload('evt_replay');
        $hdr   = "t=$t,v1=" . $this->sig($body, self::SECRET, $t);
        $cache = new ArrayPsr16Cache();

        $this->stripe($cache)->parseWebhook($body, $hdr);

        try {
            // A second provider instance (a later request) sharing the cache.
            $this->stripe($cache)->parseWebhook($body, $hdr);
            $this->fail('A replayed webhook must be rejected');
        } catch (BillingException $e) {
            $this->assertSame('webhook_replayed', $e->getProviderCode());
        }
    }

    public function testReplayEntryOutlivesTheTimestampWindow(): void
    {
        $cache = new ArrayPsr16Cache();
        $t     = time();
        $body  = $this->payload('evt_ttl');
        $this->stripe($cache)->parseWebhook($body, "t=$t,v1=" . $this->sig($body, self::SECRET, $t));

        $this->assertCount(1, $cache->items);
        $expires = array_values($cache->items)[0][1];
        $this->assertGreaterThanOrEqual($t + 600, $expires);
    }

    public function testStripeRejectsAReplayWithoutAnInjectedCacheInTheSameProcess(): void
    {
        $p    = new StripeProvider(['secret_key' => 'sk', 'webhook_secret' => self::SECRET]);
        $p->setWebhookCache(null);
        $t    = time();
        $body = $this->payload('evt_mem_' . bin2hex(random_bytes(4)));
        $hdr  = "t=$t,v1=" . $this->sig($body, self::SECRET, $t);

        $p->parseWebhook($body, $hdr);
        $this->expectException(BillingException::class);
        $p->parseWebhook($body, $hdr);
    }

    public function testDistinctEventsAreAllAccepted(): void
    {
        $cache = new ArrayPsr16Cache();
        $t     = time();
        foreach (['evt_a', 'evt_b', 'evt_c'] as $id) {
            $body = $this->payload($id);
            $this->assertSame($id, $this->stripe($cache)->parseWebhook($body, "t=$t,v1=" . $this->sig($body, self::SECRET, $t))->id);
        }
    }

    public function testReleasedEventIsAcceptedAgain(): void
    {
        $cache = new ArrayPsr16Cache();
        $p     = $this->stripe($cache);
        $t     = time();
        $body  = $this->payload('evt_retry');
        $hdr   = "t=$t,v1=" . $this->sig($body, self::SECRET, $t);

        $p->parseWebhook($body, $hdr);
        $p->releaseWebhookEvent('evt_retry');
        $this->assertSame('evt_retry', $this->stripe($cache)->parseWebhook($body, $hdr)->id);
    }

    public function testStripeRejectsAnEventWithoutId(): void
    {
        $t    = time();
        $body = (string) json_encode(['type' => 'customer.created', 'data' => ['object' => []]]);
        $this->expectException(BillingException::class);
        $this->stripe()->parseWebhook($body, "t=$t,v1=" . $this->sig($body, self::SECRET, $t));
    }

    // ── Webhook controller ────────────────────────────────────────────────────

    private function controller(string $body): BillingController
    {
        return new class($body) extends BillingController {
            public array $seen = [];
            public bool $failDispatch = false;
            public function __construct(private string $body) {}
            protected function rawBody(): string { return $this->body; }
            protected function afterDispatch(WebhookEvent $event): void
            {
                if ($this->failDispatch) {
                    throw new \RuntimeException('handler failed');
                }
                $this->seen[] = $event->id;
            }
        };
    }

    private function configureStripe(ArrayPsr16Cache $cache): void
    {
        Billing::configure([
            'default_provider' => 'stripe',
            'providers'        => ['stripe' => ['secret_key' => 'sk_test_x', 'webhook_secret' => self::SECRET]],
        ]);
        Billing::provider()->setWebhookCache($cache);
    }

    public function testControllerRejectsUnconfiguredProviderFromTheUrl(): void
    {
        $this->configureStripe(new ArrayPsr16Cache());
        $res = $this->controller('{"type":"billing.subscription.created"}')->handle('null');

        $this->assertSame(400, $res['status']);
    }

    public function testControllerAcceptsOnceThenAcknowledgesDuplicates(): void
    {
        $this->configureStripe(new ArrayPsr16Cache());
        $body = $this->payload('evt_ctrl');
        $_SERVER['HTTP_STRIPE_SIGNATURE'] = 't=' . time() . ',v1=' . $this->sig($body);

        $first = $this->controller($body);
        $this->assertSame(200, $first->handle()['status']);
        $this->assertSame(['evt_ctrl'], $first->seen);

        $second = $this->controller($body);
        $res    = $second->handle();
        $this->assertSame(200, $res['status']);
        $this->assertTrue(json_decode($res['body'], true)['duplicate']);
        $this->assertSame([], $second->seen, 'A duplicate must not be dispatched again');
    }

    public function testControllerReleasesTheEventWhenHandlingFails(): void
    {
        $this->configureStripe(new ArrayPsr16Cache());
        $body = $this->payload('evt_fail');
        $_SERVER['HTTP_STRIPE_SIGNATURE'] = 't=' . time() . ',v1=' . $this->sig($body);

        $failing = $this->controller($body);
        $failing->failDispatch = true;
        try {
            $failing->handle();
            $this->fail('The handler exception must propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('handler failed', $e->getMessage());
        }

        // The provider's retry of the same event is accepted.
        $retry = $this->controller($body);
        $this->assertSame(200, $retry->handle()['status']);
        $this->assertSame(['evt_fail'], $retry->seen);
    }

    public function testControllerRejectsBadSignature(): void
    {
        $this->configureStripe(new ArrayPsr16Cache());
        $_SERVER['HTTP_STRIPE_SIGNATURE'] = 't=' . time() . ',v1=deadbeef';
        $this->assertSame(400, $this->controller($this->payload())->handle()['status']);
    }

    public function testWebhookActionReturnsTheJsonBody(): void
    {
        $this->configureStripe(new ArrayPsr16Cache());
        $body = $this->payload('evt_action');
        $_SERVER['HTTP_STRIPE_SIGNATURE'] = 't=' . time() . ',v1=' . $this->sig($body);

        $this->assertSame(['received' => true], json_decode($this->controller($body)->webhook(), true));
    }

    public function testControllerIsAFrameworkControllerInsideTaphra(): void
    {
        $this->assertTrue(is_subclass_of(BillingController::class, \Taphra\Controller::class));
    }

    public function testRouterDispatchesTheWebhookController(): void
    {
        $this->configureStripe(new ArrayPsr16Cache());
        $body = $this->payload('evt_router');
        $_SERVER['HTTP_STRIPE_SIGNATURE'] = 't=' . time() . ',v1=' . $this->sig($body);
        BillingWebhookController::$body = $body;

        $this->assertTrue(FrontController::isDispatchableAction(new BillingWebhookController(), 'webhook'));

        $savedSkip = FrontController::$skipAutoDispatch;
        FrontController::$skipAutoDispatch = true;
        try {
            $front = new FrontController();
            ob_start();
            try {
                $front->execute('BillingWebhook', 'webhook', []);
            } finally {
                $out = (string) ob_get_clean();
            }
        } finally {
            FrontController::$skipAutoDispatch = $savedSkip;
        }

        $this->assertSame(['received' => true], json_decode($out, true));
    }
}

/**
 * App-side webhook controller, as the README shows it (global namespace so
 * FrontController finds it without APP_NAMESPACE).
 */
class BillingWebhookController extends BillingController
{
    public static string $body = '';

    public function webhook(?string $provider = null): string
    {
        return parent::webhook($provider);
    }

    protected function rawBody(): string
    {
        return self::$body;
    }
}
