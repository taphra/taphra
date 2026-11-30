<?php

require_once __DIR__ . '/Support/ArrayPsr16Cache.php';

use PHPUnit\Framework\TestCase;
use Taphra\Billing\Billing;
use Taphra\Billing\BillingController;
use Taphra\Billing\Providers\NullProvider;
use Taphra\Billing\Results\WebhookEvent;
use Taphra\Cache\AddIfAbsentInterface;

/** The real file cache, pausing the calling Fiber after each get(), so two Fibers interleave like two requests. */
class BillingFixInterleavedFileCache extends \Taphra\Cache\FileCacher
{
    public function get(mixed $key, mixed $default = null): mixed
    {
        $value = parent::get($key, $default);
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend();
        }
        return $value;
    }
}

/** A PSR-16 cache with add() whose add() fails the way a broken backend does. */
class BillingFixBrokenCache extends ArrayPsr16Cache implements AddIfAbsentInterface
{
    public function __construct(private bool $throws) {}
    public function add(string $key, mixed $value, int $ttl = 0): bool
    {
        if ($this->throws) {
            throw new RuntimeException('connection refused');
        }
        return false;   // Memcache::add() answers false when the server is down
    }
}

/** An app's own cacher that does not override deleteIfEquals(): the default keeps every key. */
class BillingFixMemoryCacher extends \Taphra\Cache\AbstractCacher
{
    public array $data = [];
    public function __construct(mixed $config = '') {}
    public function write(mixed $key, mixed $value, mixed $ttl = 0): bool { $this->data[$key] = $value; return true; }
    public function read(mixed $key, bool &$found): mixed { $found = array_key_exists($key, $this->data); return $found ? $this->data[$key] : false; }
    public function delete(mixed $key): bool { unset($this->data[$key]); return true; }
    public function clear(mixed $app = ''): bool { $this->data = []; return true; }
}

/**
 * Review F06: a webhook event id was claimed with get() then set(), so two
 * copies of one event arriving together were both accepted and dispatched.
 * The claim is now an atomic add(); a cache that cannot record it refuses
 * the event with a 500 (so the provider sends it again), and a provider
 * releases only a claim it made itself.
 */
class AbstractBillingProviderFixTest extends TestCase
{
    protected function setUp(): void
    {
        Billing::reset();
    }

    protected function tearDown(): void
    {
        Billing::reset();
    }

    private function provider(?\Psr\SimpleCache\CacheInterface $cache): NullProvider
    {
        return (new NullProvider([]))->setWebhookCache($cache);
    }

    public function testTwoInterleavedCopiesOfAnEventAreAcceptedOnce(): void
    {
        $cache = new BillingFixInterleavedFileCache();
        $p1 = $this->provider($cache);
        $p2 = $this->provider($cache);
        $id = 'evt_fix_' . bin2hex(random_bytes(6));

        $a = new Fiber(fn() => $p1->claimWebhookEvent($id, 660));
        $b = new Fiber(fn() => $p2->claimWebhookEvent($id, 660));
        $a->start();
        $b->start();
        while (!$a->isTerminated() || !$b->isTerminated()) {
            foreach ([$a, $b] as $fiber) {
                if (!$fiber->isTerminated()) {
                    $fiber->resume();
                }
            }
        }
        $this->assertSame(1, (int) $a->getReturn() + (int) $b->getReturn(), json_encode([$a->getReturn(), $b->getReturn()]));
        $this->assertFalse($p1->claimWebhookEvent($id, 660));
        $p1->releaseWebhookEvent($id);
        $p2->releaseWebhookEvent($id);
    }

    public function testACacheThatFailsRefusesTheEventInsteadOfAcceptingIt(): void
    {
        foreach ([true, false] as $throws) {
            try {
                $this->provider(new BillingFixBrokenCache($throws))->claimWebhookEvent('evt_down', 660);
                $this->fail('The claim must not succeed or count as a duplicate when the cache fails');
            } catch (RuntimeException $e) {
                $this->assertNotInstanceOf(\Taphra\Billing\BillingException::class, $e, 'a BillingException answers 400 and stops retries');
                $this->assertStringContainsString('evt_down', $e->getMessage());
            }
        }
    }

    public function testAPlainPsr16CacheStillAcceptsAnEventOnce(): void
    {
        $cache = new ArrayPsr16Cache();
        $this->assertTrue($this->provider($cache)->claimWebhookEvent('evt_plain', 660));
        $this->assertFalse($this->provider($cache)->claimWebhookEvent('evt_plain', 660));
    }

    public function testOnlyTheProviderThatClaimedAnEventCanReleaseIt(): void
    {
        $cache = new ArrayPsr16Cache();
        $owner = $this->provider($cache);
        $other = $this->provider($cache);
        $this->assertTrue($owner->claimWebhookEvent('evt_owned', 660));

        $other->releaseWebhookEvent('evt_owned');   // its handler did not run this event
        $this->assertFalse($other->claimWebhookEvent('evt_owned', 660), 'the claim is still held');

        $owner->releaseWebhookEvent('evt_owned');
        $this->assertTrue($other->claimWebhookEvent('evt_owned', 660), 'released by its owner');
    }

    /**
     * Review F13: release compared its token, then deleted in a second step.
     * A handler paused in between, past its claim's expiry, deleted the claim
     * a newer delivery had taken meanwhile, and a third copy was accepted.
     */
    public function testAStaleReleaseNeverDeletesANewerDeliverysClaim(): void
    {
        $cache = new BillingFixInterleavedFileCache();
        [$p1, $p2, $p3] = [$this->provider($cache), $this->provider($cache), $this->provider($cache)];
        $id   = 'evt_edge_' . bin2hex(random_bytes(6));
        $file = APP_FILECACHE_PATH . SEP . hash('sha256', 'cache_billing_webhook_null_' . hash('sha256', $id));

        $this->assertTrue($p1->claimWebhookEvent($id, 1));
        $release = new Fiber(fn() => $p1->releaseWebhookEvent($id));
        $release->start();                 // its handler failed: release, pausing at any cache read
        if (is_file($file)) {
            touch($file, time() - 60);     // ... long enough for the 1 second claim to expire
        }
        $this->assertTrue($p2->claimWebhookEvent($id, 60), 'a newer delivery claims the expired event');
        if (!$release->isTerminated()) {
            $release->resume();
        }
        $this->assertFalse($p3->claimWebhookEvent($id, 60), 'the newer claim still holds');
        $p2->releaseWebhookEvent($id);
    }

    public function testACustomCacherThatCannotCompareAndDeleteKeepsTheClaim(): void
    {
        $cache = new BillingFixMemoryCacher();
        $owner = $this->provider($cache);
        $this->assertTrue($owner->claimWebhookEvent('evt_kept', 660));
        $owner->releaseWebhookEvent('evt_kept');
        $this->assertFalse($this->provider($cache)->claimWebhookEvent('evt_kept', 660), 'kept until it expires');
    }

    public function testAClaimTakenOverAfterExpiryIsNotReleased(): void
    {
        $cache = new ArrayPsr16Cache();
        $first = $this->provider($cache);
        $this->assertTrue($first->claimWebhookEvent('evt_late', 660));

        // The first claim expired and another delivery claimed the event.
        foreach (array_keys($cache->items) as $key) {
            $cache->items[$key][0] = 'another-delivery';
        }
        $first->releaseWebhookEvent('evt_late');
        $this->assertSame(['another-delivery'], array_column($cache->items, 0));
    }

    public function testTheWebhookEndpointFailsWhenTheClaimCannotBeRecorded(): void
    {
        $secret = 'whsec_fix_secret';
        Billing::configure([
            'default_provider' => 'stripe',
            'providers'        => ['stripe' => ['secret_key' => 'sk_test_x', 'webhook_secret' => $secret]],
        ]);
        Billing::provider()->setWebhookCache(new BillingFixBrokenCache(true));
        $body = (string) json_encode([
            'id' => 'evt_ctrl_down', 'type' => 'customer.subscription.created', 'created' => time(),
            'data' => ['object' => ['id' => 'sub_1', 'customer' => 'cus_1', 'status' => 'active']],
        ]);
        $t = time();
        $_SERVER['HTTP_STRIPE_SIGNATURE'] = "t=$t,v1=" . hash_hmac('sha256', "$t.$body", $secret);
        $controller = new class ($body) extends BillingController {
            public function __construct(private string $body) {}
            protected function rawBody(): string { return $this->body; }
            protected function afterDispatch(WebhookEvent $event): void
            {
                throw new LogicException('must not be dispatched');
            }
        };
        try {
            // Not caught as a BillingException: the endpoint answers 500 and Stripe retries.
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('evt_ctrl_down');
            $controller->handle();
        } finally {
            unset($_SERVER['HTTP_STRIPE_SIGNATURE']);
        }
    }
}
