<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\Voucher;
use App\Modules\Voucher\Data\ProviderProductQuote;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProviderProductQuoteTest extends TestCase
{
    /**
     * @throws ValidationException
     * @return void
     */
    public function testFixedDiscountCannotReduceCheckoutPriceBelowZero(): void
    {
        $offer = new Product(['price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED, 'price_discount' => 5]);

        $this->assertSame('7.00', ProviderProductQuote::salePriceForProduct($offer, '12.00'));
        $this->assertSame('0.00', ProviderProductQuote::salePriceForProduct($offer, '3.00'));
    }

    /**
     * @throws ValidationException
     * @return void
     */
    public function testPercentageDiscountRoundsThePayablePriceToCents(): void
    {
        $offer = new Product(['price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE, 'price_discount' => 50]);

        $this->assertSame('5.00', ProviderProductQuote::salePriceForProduct($offer, '9.99'));
    }

    /**
     * @return void
     */
    public function testSplitRequiresMinimumVoucherAndExtraAmountsAndRespectsTheMaximum(): void
    {
        Config::set('forus.transactions.max_amount_extra_cash', 5);

        foreach ([
            ['0.02', '0.02', true],
            ['0.02', '5.00', true],
            ['0.01', '0.02', false],
            ['0.02', '0.01', false],
            ['0.02', '5.01', false],
        ] as [$balance, $extra, $validSplit]) {
            $voucher = $this->createPartialMock(Voucher::class, ['getAmountAvailableAttribute', 'isProductType']);
            $voucher->method('getAmountAvailableAttribute')->willReturn($balance);
            $voucher->method('isProductType')->willReturn(false);
            $quote = ProviderProductQuote::forVoucherChoice($voucher, new Product(), null, bcadd($balance, $extra, 2));

            $this->assertSame($balance, $quote->voucherDebit);
            $this->assertSame($extra, $quote->extraCash);
            $this->assertSame($validSplit, $quote->hasValidPaymentSplit(), "Balance $balance, extra $extra");
        }
    }
}
