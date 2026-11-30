<?php

use PHPUnit\Framework\TestCase;
use Taphra\Billing\Results\ChargeResult;

/**
 * Regression tests for ChargeResult::amountFormatted(): zero-decimal
 * currencies have no cents, so 500 JPY is "500", not "5.00".
 */
#[\PHPUnit\Framework\Attributes\Group('unit')]
#[\PHPUnit\Framework\Attributes\Group('billing')]
class ChargeResultFixTest extends TestCase
{
    public function testZeroDecimalCurrencyIsNotDividedByAHundred(): void
    {
        $this->assertSame('500', $this->charge(500, 'jpy')->amountFormatted());
        $this->assertSame('1,000', $this->charge(1000, 'JPY')->amountFormatted());
        $this->assertSame('15,000', $this->charge(15000, 'krw')->amountFormatted());
        $this->assertSame('2,500', $this->charge(2500, 'vnd')->amountFormatted());
    }

    public function testTwoDecimalCurrencyKeepsCents(): void
    {
        $this->assertSame('9.99', $this->charge(999, 'usd')->amountFormatted());
        $this->assertSame('1,234.50', $this->charge(123450, 'EUR')->amountFormatted());
    }

    private function charge(int $amount, string $currency): ChargeResult
    {
        return new ChargeResult(
            id:          'ch_1',
            customerId:  'cus_1',
            amount:      $amount,
            currency:    $currency,
            status:      'succeeded',
            description: '',
            createdAt:   0,
            provider:    'stripe',
        );
    }
}
