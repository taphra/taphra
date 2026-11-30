<?php

use PHPUnit\Framework\TestCase;
use Taphra\Billing\BillingException;
use Taphra\Billing\Providers\StripeProvider;
use Taphra\Billing\Results\ChargeResult;
use Taphra\Billing\Results\CustomerResult;
use Taphra\Billing\Results\SubscriptionResult;
use Taphra\Billing\Results\WebhookEvent;

/**
 * Unit tests for StripeProvider that do NOT make real HTTP calls.
 *
 * Strategy: subclass StripeProvider and override the private HTTP methods via
 * a reflection-accessible stub surface exposed through the constructor config.
 * Tests focus on JSON parsing, hydration, event-type normalisation, and
 * webhook signature verification logic.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('billing')]
class BillingStripeProviderTest extends TestCase
{
    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Build a testable StripeProvider subclass that intercepts HTTP calls
     * and replays the given fixture arrays in order.
     *
     * @param  array[]  $fixtures  Responses returned in the order HTTP calls are made.
     */
    private function makeProvider(array $fixtures = []): StripeProvider
    {
        $queue = $fixtures;

        return new class($queue) extends StripeProvider {
            private array $queue;

            public function __construct(array &$queue)
            {
                parent::__construct(['secret_key' => 'sk_test_x', 'webhook_secret' => 'whsec_test']);
                $this->queue = &$queue;
            }

            protected function httpGet(string $url, array $headers = []): array
            {
                return $this->nextFixture();
            }

            protected function httpPost(string $url, array $body, array $headers = []): array
            {
                return $this->nextFixture();
            }

            protected function httpPostForm(string $url, array $body, array $headers = []): array
            {
                return $this->nextFixture();
            }

            protected function httpDelete(string $url, array $headers = []): array
            {
                return $this->nextFixture();
            }

            private function nextFixture(): array
            {
                if (empty($this->queue)) {
                    throw new \UnderflowException('No more HTTP fixtures queued in test');
                }
                return array_shift($this->queue);
            }
        };
    }

    private function stripeCustomerFixture(string $id = 'cus_test123'): array
    {
        return [
            'id'      => $id,
            'object'  => 'customer',
            'email'   => 'alice@example.com',
            'name'    => 'Alice',
            'created' => time(),
        ];
    }

    private function stripeSubscriptionFixture(string $status = 'active'): array
    {
        return [
            'id'                   => 'sub_test123',
            'object'               => 'subscription',
            'customer'             => 'cus_test123',
            'status'               => $status,
            'current_period_start' => time() - 86400,
            'current_period_end'   => time() + 2592000,
            'trial_end'            => null,
            'canceled_at'          => null,
            'items'                => ['data' => [['price' => ['id' => 'price_basic']]]],
        ];
    }

    private function stripePaymentIntentFixture(string $status = 'succeeded'): array
    {
        return [
            'id'          => 'pi_test123',
            'object'      => 'payment_intent',
            'customer'    => 'cus_test123',
            'amount'      => 999,
            'currency'    => 'usd',
            'status'      => $status,
            'description' => 'Test charge',
            'created'     => time(),
        ];
    }

    // -----------------------------------------------------------------------
    // Customer hydration
    // -----------------------------------------------------------------------

    public function testCreateCustomerHydratesId(): void
    {
        $p   = $this->makeProvider([$this->stripeCustomerFixture('cus_abc')]);
        $res = $p->createCustomer(['email' => 'alice@example.com']);

        $this->assertInstanceOf(CustomerResult::class, $res);
        $this->assertSame('cus_abc', $res->id);
        $this->assertSame('alice@example.com', $res->email);
        $this->assertSame('stripe', $res->provider);
    }

    public function testGetCustomerHydratesName(): void
    {
        $p   = $this->makeProvider([$this->stripeCustomerFixture()]);
        $res = $p->getCustomer('cus_test123');

        $this->assertSame('Alice', $res->name);
    }

    public function testDeleteCustomerReturnsTrueOnSuccess(): void
    {
        $p   = $this->makeProvider([['id' => 'cus_test123', 'deleted' => true]]);
        $res = $p->deleteCustomer('cus_test123');

        $this->assertTrue($res);
    }

    // -----------------------------------------------------------------------
    // Subscription hydration
    // -----------------------------------------------------------------------

    public function testCreateSubscriptionExtractsPlanId(): void
    {
        $p   = $this->makeProvider([$this->stripeSubscriptionFixture()]);
        $res = $p->createSubscription('cus_test123', 'price_basic');

        $this->assertInstanceOf(SubscriptionResult::class, $res);
        $this->assertSame('price_basic', $res->planId);
        $this->assertSame('active', $res->status);
        $this->assertTrue($res->isActive());
    }

    public function testSubscriptionStatusNormalisedFromTrialing(): void
    {
        $p   = $this->makeProvider([$this->stripeSubscriptionFixture('trialing')]);
        $res = $p->createSubscription('cus_test123', 'price_basic');

        $this->assertSame('trialing', $res->status);
        $this->assertTrue($res->onTrial());
        $this->assertTrue($res->isActive());
    }

    public function testSubscriptionStatusNormalisedFromDeleted(): void
    {
        $fixture           = $this->stripeSubscriptionFixture('canceled');
        $fixture['canceled_at'] = time();

        $p   = $this->makeProvider([$fixture]);
        $res = $p->getSubscription('sub_test123');

        $this->assertSame('canceled', $res->status);
        $this->assertTrue($res->isCanceled());
    }

    public function testCancelAtPeriodEndSetsCorrectStatus(): void
    {
        $fixture                       = $this->stripeSubscriptionFixture('active');
        $fixture['cancel_at_period_end'] = true;

        $p   = $this->makeProvider([$fixture]);
        $res = $p->cancelSubscription('sub_test123', atPeriodEnd: true);

        // Status is still active when cancel_at_period_end — subscription runs until period end
        $this->assertSame('active', $res->status);
    }

    // -----------------------------------------------------------------------
    // Charge hydration
    // -----------------------------------------------------------------------

    public function testChargeHydratesAmount(): void
    {
        $p   = $this->makeProvider([$this->stripePaymentIntentFixture()]);
        $res = $p->charge('cus_test123', 999, 'usd');

        $this->assertInstanceOf(ChargeResult::class, $res);
        $this->assertSame(999, $res->amount);
        $this->assertSame('usd', $res->currency);
        $this->assertSame('succeeded', $res->status);
        $this->assertTrue($res->succeeded());
    }

    public function testChargePendingStatusNormalised(): void
    {
        $p   = $this->makeProvider([$this->stripePaymentIntentFixture('requires_payment_method')]);
        $res = $p->charge('cus_test123', 999, 'usd');

        $this->assertSame('pending', $res->status);
        $this->assertFalse($res->succeeded());
    }

    // -----------------------------------------------------------------------
    // Webhook signature verification
    // -----------------------------------------------------------------------

    public function testParseWebhookThrowsOnInvalidSignature(): void
    {
        $this->expectException(BillingException::class);

        $p       = $this->makeProvider();
        $payload = json_encode(['id' => 'evt_1', 'type' => 'customer.subscription.created']);
        $p->parseWebhook($payload, 'bad_signature');
    }

    public function testParseWebhookThrowsWhenNoWebhookSecret(): void
    {
        $this->expectException(BillingException::class);

        $p = new class extends StripeProvider {
            public function __construct()
            {
                parent::__construct(['secret_key' => 'sk_test_x', 'webhook_secret' => '']);
            }
        };

        $p->parseWebhook('{}', '');
    }

    public function testParseWebhookSucceedsWithValidSignature(): void
    {
        $secret  = 'whsec_testsecret';
        $payload = json_encode([
            'id'      => 'evt_good',
            'type'    => 'customer.subscription.created',
            'created' => time(),
            'data'    => ['object' => $this->stripeSubscriptionFixture()],
        ]);

        $timestamp = time();
        $sig       = hash_hmac('sha256', "$timestamp.$payload", $secret);
        $header    = "t=$timestamp,v1=$sig";

        $p = new class(['secret_key' => 'sk_test', 'webhook_secret' => $secret]) extends StripeProvider {};
        $event = $p->parseWebhook($payload, $header);

        $this->assertInstanceOf(WebhookEvent::class, $event);
        $this->assertSame('billing.subscription.created', $event->type);
        $this->assertSame('stripe', $event->provider);
    }

    public function testParseWebhookRejectsStaleTimestamp(): void
    {
        $this->expectException(BillingException::class);

        $secret    = 'whsec_testsecret';
        $payload   = json_encode(['id' => 'evt_old', 'type' => 'ping']);
        $timestamp = time() - 600; // 10 minutes ago — beyond 5-minute window
        $sig       = hash_hmac('sha256', "$timestamp.$payload", $secret);
        $header    = "t=$timestamp,v1=$sig";

        $p = new class(['secret_key' => 'sk_test', 'webhook_secret' => $secret]) extends StripeProvider {};
        $p->parseWebhook($payload, $header);
    }

    // -----------------------------------------------------------------------
    // Webhook event type normalisation
    // -----------------------------------------------------------------------

    /** @dataProvider webhookTypeProvider */
    public function testWebhookEventTypeNormalisation(string $stripeType, string $expected): void
    {
        $secret    = 'whsec_secret';
        $payload   = json_encode([
            // One id per data set: the provider accepts each event id once.
            'id'      => 'evt_' . $stripeType . '_' . bin2hex(random_bytes(4)),
            'type'    => $stripeType,
            'created' => time(),
            'data'    => ['object' => []],
        ]);
        $timestamp = time();
        $sig       = hash_hmac('sha256', "$timestamp.$payload", $secret);
        $header    = "t=$timestamp,v1=$sig";

        $p     = new class(['secret_key' => 'sk_test', 'webhook_secret' => $secret]) extends StripeProvider {};
        $event = $p->parseWebhook($payload, $header);

        $this->assertSame($expected, $event->type);
        $this->assertSame($stripeType, $event->providerType);
    }

    public static function webhookTypeProvider(): array
    {
        return [
            ['customer.subscription.created',        'billing.subscription.created'],
            ['customer.subscription.updated',        'billing.subscription.updated'],
            ['customer.subscription.deleted',        'billing.subscription.canceled'],
            ['customer.subscription.trial_will_end', 'billing.subscription.trial_ending'],
            ['payment_intent.succeeded',             'billing.charge.succeeded'],
            ['payment_intent.payment_failed',        'billing.charge.failed'],
            ['charge.refunded',                      'billing.charge.refunded'],
            ['payment_method.attached',              'billing.payment_method.attached'],
            ['payment_method.detached',              'billing.payment_method.detached'],
            ['invoice.payment_succeeded',            'billing.invoice.payment_succeeded'],
            ['invoice.payment_failed',               'billing.invoice.payment_failed'],
            ['some.unknown.event',                   'billing.unknown'],
        ];
    }

    // -----------------------------------------------------------------------
    // Error handling
    // -----------------------------------------------------------------------

    public function testCardErrorThrowsBillingExceptionWithDeclineCode(): void
    {
        $this->expectException(BillingException::class);
        $this->expectExceptionMessageMatches('/Card declined/i');

        $p = new class extends StripeProvider {
            public function __construct()
            {
                parent::__construct(['secret_key' => 'sk_test']);
            }
            protected function httpPostForm(string $url, array $body, array $headers = []): array
            {
                // Simulate Stripe 402 card_error response
                $this->handleErrorResponse(402, [
                    'error' => [
                        'type'         => 'card_error',
                        'code'         => 'card_declined',
                        'decline_code' => 'insufficient_funds',
                        'message'      => 'Your card has insufficient funds.',
                    ],
                ]);
            }
        };

        $p->charge('cus_1', 999, 'usd');
    }

    public function testGenericApiErrorThrowsBillingException(): void
    {
        $this->expectException(BillingException::class);

        $p = new class extends StripeProvider {
            public function __construct()
            {
                parent::__construct(['secret_key' => 'sk_test']);
            }
            protected function httpPostForm(string $url, array $body, array $headers = []): array
            {
                $this->handleErrorResponse(500, ['error' => ['message' => 'Internal server error', 'type' => 'api_error']]);
            }
        };

        $p->createCustomer(['email' => 'x@example.com']);
    }

    public function testStripeProviderGetName(): void
    {
        $this->assertSame('stripe', $this->makeProvider()->getName());
    }
}
