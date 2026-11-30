<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Billing\Console\BillingWebhooksCommand;

/**
 * Regression tests for billing:webhooks: --provider picks the mapping that
 * is shown, and a provider without one is refused instead of being shown
 * Stripe's events.
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('billing')]
class BillingWebhooksCommandFixTest extends TestCase
{
    public function testUnknownProviderIsRefused(): void
    {
        $tester = new CommandTester(new BillingWebhooksCommand());
        $status = $tester->execute(['--provider' => 'paddle']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString('No webhook event mapping for provider "paddle"', $tester->getDisplay());
        $this->assertStringNotContainsString('customer.subscription.deleted', $tester->getDisplay());
    }

    public function testStripeMappingIsShown(): void
    {
        $tester = new CommandTester(new BillingWebhooksCommand());
        $status = $tester->execute(['--provider' => 'Stripe']);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString('(provider: stripe)', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/billing\.subscription\.canceled\s+customer\.subscription\.deleted/', $tester->getDisplay());
    }

    public function testDefaultProviderIsStripe(): void
    {
        $tester = new CommandTester(new BillingWebhooksCommand());

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('payment_intent.succeeded', $tester->getDisplay());
    }
}
