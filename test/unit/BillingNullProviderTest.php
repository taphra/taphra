<?php

use PHPUnit\Framework\TestCase;
use Taphra\Billing\Billing;
use Taphra\Billing\BillingException;
use Taphra\Billing\BillingManager;
use Taphra\Billing\BillingProviderInterface;
use Taphra\Billing\Providers\NullProvider;
use Taphra\Billing\Results\ChargeResult;
use Taphra\Billing\Results\CustomerResult;
use Taphra\Billing\Results\PaymentMethodResult;
use Taphra\Billing\Results\SubscriptionResult;
use Taphra\Billing\Results\WebhookEvent;

/**
 * Unit tests for the billing package core — uses NullProvider so no HTTP calls
 * or external services are needed.
 *
 * Covers:
 *   - Value objects (CustomerResult, SubscriptionResult, ChargeResult,
 *     PaymentMethodResult, WebhookEvent)
 *   - NullProvider implementing BillingProviderInterface
 *   - BillingManager provider resolution and extend()
 *   - Billing static facade
 *   - BillingException factory methods
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('billing')]
class BillingNullProviderTest extends TestCase
{
    protected function setUp(): void
    {
        Billing::reset();
        // Wire the static facade to use NullProvider as default
        $manager = new BillingManager(['default_provider' => 'null', 'providers' => ['null' => ['driver' => 'null']]]);
        Billing::setManager($manager);
    }

    protected function tearDown(): void
    {
        Billing::reset();
    }

    // -----------------------------------------------------------------------
    // BillingException
    // -----------------------------------------------------------------------

    public function testExceptionStoresProviderCode(): void
    {
        $e = new BillingException('something failed', 'card_declined', ['context' => 1]);
        $this->assertSame('card_declined', $e->getProviderCode());
        $this->assertSame(['context' => 1], $e->getContext());
    }

    public function testCardDeclinedFactory(): void
    {
        $e = BillingException::cardDeclined('insufficient_funds');
        $this->assertStringContainsString('insufficient_funds', $e->getMessage());
        $this->assertSame('insufficient_funds', $e->getProviderCode());
    }

    public function testWebhookSignatureInvalidFactory(): void
    {
        $e = BillingException::webhookSignatureInvalid();
        $this->assertSame('webhook_signature_invalid', $e->getProviderCode());
    }

    public function testProviderNotConfiguredFactory(): void
    {
        $e = BillingException::providerNotConfigured('paddle');
        $this->assertStringContainsString('paddle', $e->getMessage());
    }

    // -----------------------------------------------------------------------
    // NullProvider — identity
    // -----------------------------------------------------------------------

    public function testNullProviderImplementsInterface(): void
    {
        $p = new NullProvider();
        $this->assertInstanceOf(BillingProviderInterface::class, $p);
    }

    public function testNullProviderGetName(): void
    {
        $this->assertSame('null', (new NullProvider())->getName());
    }

    // -----------------------------------------------------------------------
    // CustomerResult
    // -----------------------------------------------------------------------

    public function testCreateCustomerReturnsCustomerResult(): void
    {
        $p   = new NullProvider();
        $res = $p->createCustomer(['email' => 'alice@example.com', 'name' => 'Alice']);

        $this->assertInstanceOf(CustomerResult::class, $res);
        $this->assertSame('alice@example.com', $res->email);
        $this->assertSame('Alice', $res->name);
        $this->assertStringStartsWith('null_cus_', $res->id);
        $this->assertSame('null', $res->provider);
    }

    public function testGetCustomerReturnsCustomerResult(): void
    {
        $p   = new NullProvider();
        $res = $p->getCustomer('null_cus_123');

        $this->assertSame('null_cus_123', $res->id);
        $this->assertSame('null', $res->provider);
    }

    public function testUpdateCustomerReturnsCustomerResult(): void
    {
        $p   = new NullProvider();
        $res = $p->updateCustomer('null_cus_123', ['email' => 'bob@example.com']);

        $this->assertSame('null_cus_123', $res->id);
        $this->assertSame('bob@example.com', $res->email);
    }

    public function testDeleteCustomerReturnsTrue(): void
    {
        $this->assertTrue((new NullProvider())->deleteCustomer('null_cus_123'));
    }

    public function testCustomerResultToArray(): void
    {
        $res = new CustomerResult('cus_1', 'x@example.com', 'X', 'null');
        $arr = $res->toArray();
        $this->assertSame('cus_1', $arr['id']);
        $this->assertSame('x@example.com', $arr['email']);
        $this->assertSame('null', $arr['provider']);
    }

    // -----------------------------------------------------------------------
    // SubscriptionResult
    // -----------------------------------------------------------------------

    public function testCreateSubscriptionReturnsResult(): void
    {
        $p   = new NullProvider();
        $res = $p->createSubscription('null_cus_1', 'price_basic');

        $this->assertInstanceOf(SubscriptionResult::class, $res);
        $this->assertSame('null_cus_1', $res->customerId);
        $this->assertSame('price_basic', $res->planId);
        $this->assertSame('active', $res->status);
        $this->assertTrue($res->isActive());
        $this->assertFalse($res->isCanceled());
    }

    public function testCreateSubscriptionWithTrialDays(): void
    {
        $p   = new NullProvider();
        $res = $p->createSubscription('null_cus_1', 'price_pro', ['trial_days' => 14]);

        $this->assertSame('trialing', $res->status);
        $this->assertTrue($res->onTrial());
        $this->assertNotNull($res->trialEnd);
        $this->assertGreaterThan(time(), $res->trialEnd);
    }

    public function testCancelSubscriptionReturnsCanceledStatus(): void
    {
        $p   = new NullProvider();
        $res = $p->cancelSubscription('null_sub_1');

        $this->assertSame('canceled', $res->status);
        $this->assertTrue($res->isCanceled());
        $this->assertFalse($res->isActive());
    }

    public function testResumeSubscriptionReturnsActiveStatus(): void
    {
        $p   = new NullProvider();
        $res = $p->resumeSubscription('null_sub_1');

        $this->assertSame('active', $res->status);
    }

    public function testSubscriptionResultToArray(): void
    {
        $p   = new NullProvider();
        $res = $p->createSubscription('null_cus_1', 'price_test');
        $arr = $res->toArray();

        $this->assertArrayHasKey('id', $arr);
        $this->assertArrayHasKey('status', $arr);
        $this->assertArrayHasKey('plan_id', $arr);
        $this->assertArrayHasKey('customer_id', $arr);
    }

    // -----------------------------------------------------------------------
    // ChargeResult
    // -----------------------------------------------------------------------

    public function testChargeReturnsChargeResult(): void
    {
        $p   = new NullProvider();
        $res = $p->charge('null_cus_1', 999, 'usd', ['description' => 'Test charge']);

        $this->assertInstanceOf(ChargeResult::class, $res);
        $this->assertSame(999, $res->amount);
        $this->assertSame('usd', $res->currency);
        $this->assertSame('succeeded', $res->status);
        $this->assertTrue($res->succeeded());
    }

    public function testChargeAmountFormatted(): void
    {
        $res = new ChargeResult('pi_1', 'cus_1', 1099, 'usd', 'succeeded', '', time(), 'null');
        $this->assertSame('10.99', $res->amountFormatted());
    }

    public function testRefundReturnsRefundedStatus(): void
    {
        $p   = new NullProvider();
        $res = $p->refund('null_pi_1', 500);

        $this->assertSame('refunded', $res->status);
        $this->assertSame(500, $res->amount);
    }

    // -----------------------------------------------------------------------
    // PaymentMethodResult
    // -----------------------------------------------------------------------

    public function testAttachPaymentMethodReturnsResult(): void
    {
        $p   = new NullProvider();
        $res = $p->attachPaymentMethod('null_cus_1', 'null_pm_test');

        $this->assertInstanceOf(PaymentMethodResult::class, $res);
        $this->assertSame('null_pm_test', $res->id);
        $this->assertSame('4242', $res->last4);
        $this->assertSame('visa', $res->brand);
    }

    public function testDetachPaymentMethodReturnsTrue(): void
    {
        $this->assertTrue((new NullProvider())->detachPaymentMethod('null_pm_1'));
    }

    public function testListPaymentMethodsReturnsArray(): void
    {
        $p    = new NullProvider();
        $list = $p->listPaymentMethods('null_cus_1');

        $this->assertIsArray($list);
        $this->assertNotEmpty($list);
        $this->assertContainsOnlyInstancesOf(PaymentMethodResult::class, $list);
    }

    public function testPaymentMethodIsExpiredReturnsFalseForFutureCard(): void
    {
        $res = new PaymentMethodResult('pm_1', 'cus_1', 'card', '4242', 'visa', 12, (int) date('Y') + 3, true, 'null');
        $this->assertFalse($res->isExpired());
    }

    public function testPaymentMethodIsExpiredReturnsTrueForPastCard(): void
    {
        $res = new PaymentMethodResult('pm_1', 'cus_1', 'card', '4242', 'visa', 1, 2020, false, 'null');
        $this->assertTrue($res->isExpired());
    }

    public function testPaymentMethodToArray(): void
    {
        $res = new PaymentMethodResult('pm_1', 'cus_1', 'card', '4242', 'visa', 12, 2030, true, 'null');
        $arr = $res->toArray();
        $this->assertArrayHasKey('last4', $arr);
        $this->assertArrayHasKey('brand', $arr);
        $this->assertSame('4242', $arr['last4']);
    }

    // -----------------------------------------------------------------------
    // WebhookEvent
    // -----------------------------------------------------------------------

    public function testParseWebhookReturnsWebhookEvent(): void
    {
        $p       = new NullProvider();
        $payload = json_encode(['id' => 'null_evt_1', 'type' => 'billing.subscription.created']);
        $res     = $p->parseWebhook($payload, 'any_sig');

        $this->assertInstanceOf(WebhookEvent::class, $res);
        $this->assertSame('null_evt_1', $res->id);
        $this->assertSame('null', $res->provider);
    }

    public function testWebhookEventToArray(): void
    {
        $event = new WebhookEvent('evt_1', 'billing.charge.succeeded', 'payment_intent.succeeded', null, [], 'null', time());
        $arr   = $event->toArray();

        $this->assertArrayHasKey('id', $arr);
        $this->assertArrayHasKey('type', $arr);
        $this->assertArrayHasKey('provider', $arr);
        $this->assertSame('billing.charge.succeeded', $arr['type']);
    }

    // -----------------------------------------------------------------------
    // BillingManager
    // -----------------------------------------------------------------------

    public function testManagerResolvesNullProvider(): void
    {
        $manager = new BillingManager([
            'default_provider' => 'null',
            'providers'        => ['null' => ['driver' => 'null']],
        ]);
        $p = $manager->provider();
        $this->assertInstanceOf(NullProvider::class, $p);
    }

    public function testManagerReturnsSameInstanceOnMultipleCalls(): void
    {
        $manager = new BillingManager([
            'default_provider' => 'null',
            'providers'        => ['null' => ['driver' => 'null']],
        ]);
        $this->assertSame($manager->provider(), $manager->provider());
    }

    public function testManagerExtendRegistersCustomDriver(): void
    {
        $manager = new BillingManager(['default_provider' => 'custom', 'providers' => ['custom' => ['driver' => 'custom']]]);
        $manager->extend('custom', NullProvider::class);

        $p = $manager->provider('custom');
        $this->assertInstanceOf(NullProvider::class, $p);
    }

    public function testManagerThrowsForUnconfiguredProvider(): void
    {
        $this->expectException(BillingException::class);
        $manager = new BillingManager(['default_provider' => 'missing_xyz', 'providers' => []]);
        $manager->provider();
    }

    // -----------------------------------------------------------------------
    // Billing facade
    // -----------------------------------------------------------------------

    public function testFacadeProviderReturnsNullProvider(): void
    {
        $this->assertInstanceOf(NullProvider::class, Billing::provider());
    }

    public function testFacadeDefaultProviderName(): void
    {
        $this->assertSame('null', Billing::defaultProvider());
    }

    public function testFacadeCreateCustomer(): void
    {
        $res = Billing::createCustomer(['email' => 'test@example.com']);
        $this->assertInstanceOf(CustomerResult::class, $res);
        $this->assertSame('test@example.com', $res->email);
    }

    public function testFacadeCharge(): void
    {
        $customer = Billing::createCustomer(['email' => 'test@example.com']);
        $charge   = Billing::charge($customer->id, 2999, 'usd');

        $this->assertInstanceOf(ChargeResult::class, $charge);
        $this->assertSame(2999, $charge->amount);
        $this->assertSame('succeeded', $charge->status);
    }

    public function testFacadeCreateAndCancelSubscription(): void
    {
        $customer = Billing::createCustomer(['email' => 'test@example.com']);
        $sub      = Billing::createSubscription($customer->id, 'price_monthly');
        $canceled = Billing::cancelSubscription($sub->id);

        $this->assertTrue($sub->isActive());
        $this->assertTrue($canceled->isCanceled());
    }

    public function testFacadeRefund(): void
    {
        $charge  = Billing::charge('null_cus_1', 500, 'usd');
        $refund  = Billing::refund($charge->id, 500);

        $this->assertSame('refunded', $refund->status);
    }

    public function testFacadeParseWebhook(): void
    {
        $payload = json_encode(['id' => 'evt_test', 'type' => 'billing.unknown']);
        $event   = Billing::parseWebhook($payload, '');
        $this->assertInstanceOf(WebhookEvent::class, $event);
    }

    public function testFacadeExtend(): void
    {
        Billing::reset();
        $manager = new BillingManager(['default_provider' => 'custom', 'providers' => ['custom' => ['driver' => 'custom']]]);
        Billing::setManager($manager);
        Billing::extend('custom', NullProvider::class);

        $this->assertInstanceOf(NullProvider::class, Billing::provider('custom'));
    }
}
