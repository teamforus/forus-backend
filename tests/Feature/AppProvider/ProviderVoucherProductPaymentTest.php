<?php

namespace Tests\Feature\AppProvider;

use App\Models\FundProductLimit;
use App\Models\FundProvider;
use App\Models\Product;
use App\Models\Voucher;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderVoucherCheckout;
use Tests\Traits\MakesTestFundProductLimits;
use Throwable;

class ProviderVoucherProductPaymentTest extends TestCase
{
    use MakesProviderVoucherCheckout;
    use MakesTestFundProductLimits;

    /**
     * @throws Throwable
     * @return void
     */
    public function testDirectPurchaseExhaustsFundBudgetAcrossReservationAndCheckout(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id];
        $webshopHeaders = $this->makeWebshopHeaders($voucher->identity, $voucher->fund);
        $reserved = $this->makeTestProduct($employee->organization, 20);
        $subsidized = $this->makeTestProduct($employee->organization, 40);
        $finalProduct = $this->makeTestProduct($employee->organization, 10);
        $other = $this->makeTestProduct($employee->organization, 0.01);

        $this->approveCheckoutOffer($fundProvider, $reserved);
        $this->approveCheckoutOffer($fundProvider, $subsidized, ['payment_type' => 'subsidy', 'amount' => 20]);
        $this->approveCheckoutOffer($fundProvider, $finalProduct);
        $this->approveCheckoutOffer($fundProvider, $other);
        $this->makeFundProductLimit($voucher->fund, limit: 50, limitBy: FundProductLimit::LIMIT_BY_AMOUNT);

        $reservation = $voucher->reserveProduct($reserved);
        $earlierQuote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $other)
            ->assertOk()
            ->json('data.quote');

        $reservation->acceptProvider();

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $subsidized)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '20.00')
            ->json('data.quote');

        $payment = [...$params, 'product_id' => $subsidized->id, 'quote' => $quote];

        $this
            ->payWithVoucher($voucher->address, $headers, $payment)
            ->assertCreated()
            ->assertJsonPath('data.amount', '40.00');

        $this->assertSame('20.00', $voucher->fresh()->amount_available);
        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $finalProduct)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '10.00')
            ->json('data.quote');

        $payment = [...$params, 'product_id' => $finalProduct->id, 'quote' => $quote];

        $this->payWithVoucher($voucher->address, $headers, $payment)->assertCreated();
        $this->assertSame('10.00', $voucher->fresh()->amount_available);

        $this
            ->apiGetReservationOptionsRequest($other->id, $webshopHeaders)
            ->assertOk()
            ->assertJsonCount(0, 'data.vouchers');

        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();
        $this->assertProductUnavailable($voucher, $other, $headers, $params, $earlierQuote);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExternalPaymentDoesNotConsumeAmountLimit(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id];
        $external = $this->makeTestProduct($employee->organization, 50);
        $regular = $this->makeTestProduct($employee->organization, 40);

        $this->approveCheckoutOffer($fundProvider, $external, [
            'payment_type' => 'subsidy',
            'payment_source' => 'external',
            'amount' => 10,
        ]);

        $this->approveCheckoutOffer($fundProvider, $regular);
        $this->makeFundProductLimit($voucher->fund, limit: 40, limitBy: FundProductLimit::LIMIT_BY_AMOUNT);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $external)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '0.00')
            ->json('data.quote');

        $this
            ->payWithVoucher($voucher->address, $headers, [
                ...$params,
                'product_id' => $external->id,
                'quote' => $quote,
                'amount_external_payment_method' => 'card',
            ])
            ->assertCreated()
            ->assertJsonPath('data.amount', '10.00')
            ->assertJsonPath('data.amount_external', '40.00');

        $this->assertSame('60.00', $voucher->fresh()->amount_available);

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $regular)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '40.00');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExtraPaymentCannotBypassAmountLimit(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id];

        $voucher->update(['amount' => 50]);
        $fullBalanceVoucher = $this->makeTestVoucher($voucher->fund, $voucher->identity, amount: 100);
        $product = $this->makeTestProduct($employee->organization, 80);
        $this->approveCheckoutOffer($fundProvider, $product);

        $fullQuote = $this
            ->apiGetProviderVoucherProductQuote($fullBalanceVoucher->address, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '80.00')
            ->json('data.quote');

        $this->makeFundProductLimit($voucher->fund, limit: 60, limitBy: FundProductLimit::LIMIT_BY_AMOUNT);
        $this->assertProductUnavailable($fullBalanceVoucher, $product, $headers, $params, $fullQuote);

        $splitQuote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '50.00')
            ->assertJsonPath('data.amount_extra', '30.00')
            ->json('data.quote');

        $this
            ->payWithVoucher($voucher->address, $headers, [
                ...$params,
                'product_id' => $product->id,
                'quote' => $splitQuote,
                'amount_extra_payment_method' => 'cash',
            ])
            ->assertCreated()
            ->assertJsonPath('data.amount', '50.00')
            ->assertJsonPath('data.amount_extra', '30.00');

        $this->assertSame(['0.00', 1], $this->paymentState($voucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFixedPriceQuoteMatchesTheRecordedVoucherPurchase(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization, 29);
        $productApproval = $this->approveCheckoutOffer($fundProvider, $product);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath('data.user_price', '29.00')
            ->assertJsonPath('data.amount_voucher', '29.00')
            ->assertJsonPath('data.amount_extra', '0.00')
            ->assertJsonPath('data.amount_external', null)
            ->assertJsonPath('data.payment_source', 'voucher')
            ->json('data.quote');

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$providerParams,
            'product_id' => $product->id,
            'quote' => $quote,
        ]);

        $transaction = $this->assertRecordedPayment($response, $voucher, $employee, $product);

        $this->assertSame('29.00', currency_format($transaction->amount));
        $this->assertSame('29.00', $transaction->product_price);
        $this->assertSame('29.00', $transaction->amount_voucher);
        $this->assertSame($productApproval->id, $transaction->fund_provider_product_id);
        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertSame(['31.00', 1], $this->paymentState($voucher));
        $this->assertSame(1, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testHiddenBalanceStillQuotesTheShortfallForTheScannedVoucher(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $voucher->fund->fund_config->update(['voucher_amount_visible' => false]);

        $product = $this->makeTestProduct($employee->organization, 75);

        $this->approveCheckoutOffer($fundProvider, $product);

        $otherVoucher = $this->makeTestVoucher($voucher->fund, $voucher->identity, amount: 100);

        $this
            ->apiGetProviderVoucherScan($voucher->address, $headers, $providerParams)
            ->assertOk()
            ->assertJsonStructure(['data' => ['balance', 'balance_locale']])
            ->assertJsonPath('data.balance', null)
            ->assertJsonPath('data.balance_locale', null);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '60.00')
            ->assertJsonPath('data.amount_extra', '15.00')
            ->json('data.quote');

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$providerParams,
            'product_id' => $product->id,
            'quote' => $quote,
            'amount_extra_payment_method' => 'cash',
        ]);

        $transaction = $this->assertRecordedPayment($response, $voucher, $employee, $product);

        $this->assertSame('60.00', $transaction->amount_voucher);
        $this->assertSame('60.00', currency_format($transaction->amount));
        $this->assertSame('75.00', $transaction->product_price);
        $this->assertSame($quote['amount_extra'], currency_format($transaction->amount_extra_cash));
        $this->assertSame('cash', $transaction->amount_extra_payment_method->value);
        $this->assertSame(['0.00', 1], $this->paymentState($voucher));
        $this->assertSame(['100.00', 0], $this->paymentState($otherVoucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExternalDiscountQuoteMatchesTheSavedPriceAndCollection(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
        ]);

        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $query = [...$providerParams, 'checkout_price' => 40];

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $query, $product)
            ->assertOk()
            ->assertJsonPath('data.payment_source', 'external')
            ->assertJsonPath('data.user_price', '32.00')
            ->assertJsonPath('data.amount_external', '32.00')
            ->assertJsonPath('data.amount_extra', '0.00')
            ->assertJsonPath('data.amount_voucher', '0.00')
            ->json('data.quote');

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$providerParams,
            'product_id' => $product->id,
            'checkout_price' => 40,
            'quote' => $quote,
            'amount_external_payment_method' => 'card',
        ]);

        $transaction = $this->assertRecordedPayment($response, $voucher, $employee, $product);

        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertSame($quote['amount_external'], $transaction->amount_external);
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertSame('40.00', $transaction->price_before_discount);
        $this->assertSame('32.00', $transaction->price_after_discount);
        $this->assertSame('32.00', $transaction->product_price);
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame(['60.00', 1], $this->paymentState($voucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testStandaloneProductVoucherPurchasesOnlyItsIssuedOfferAtTheIssuedValue(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];
        $offer = $this->makeTestProduct($employee->organization, 25);
        $otherOffer = $this->makeTestProduct($employee->organization);

        $this->approveCheckoutOffer($fundProvider, $offer);
        $this->approveCheckoutOffer($fundProvider, $otherOffer);

        $issuedProductVoucher = $this->makeTestProductVoucher(
            $voucher->fund,
            $voucher->identity,
            productId: $offer->id,
            price: 25,
        );

        $offer->update(['price' => 30]);

        $this
            ->apiGetProviderVoucherScan($issuedProductVoucher->address, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.product.id', $offer->id)
            ->assertJsonPath('data.reservation_id', null);

        $products = $this->apiGetProviderVoucherProducts($issuedProductVoucher->address, $headers, $providerParams);

        $this->assertListIds($products, [$offer->id]);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($issuedProductVoucher->address, $headers, $providerParams, $offer)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '25.00')
            ->json('data.quote');

        $this->assertProductUnavailable($issuedProductVoucher, $otherOffer, $headers, $providerParams, $quote);

        $response = $this->payWithVoucher($issuedProductVoucher->address, $headers, [
            ...$providerParams,
            'product_id' => $offer->id,
            'quote' => $quote,
        ]);

        $transaction = $this->assertRecordedPayment($response, $issuedProductVoucher, $employee, $offer);

        $this->assertSame('25.00', $transaction->amount_voucher);
        $this->assertSame('25.00', currency_format($transaction->amount));
        $this->assertSame(1, $issuedProductVoucher->transactions()->count());
        $this->assertSame(1, $offer->countSold());
        $this->assertSame(['60.00', 0], $this->paymentState($voucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testIssuedProductVoucherRemainsRedeemableAfterTheSponsorLowersThePurchaseLimit(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $budgetVoucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];
        $offer = $this->makeTestProduct($employee->organization, 25);

        $approval = $this->approveCheckoutOffer($fundProvider, $offer, [
            'payment_source' => 'external',
            'limit_total' => 2,
            'limit_total_unlimited' => false,
            'limit_per_identity' => 2,
            'limit_per_identity_unlimited' => false,
        ]);

        $fund = $budgetVoucher->fund;
        $issuedVoucher = $this->makeTestProductVoucher($fund, $budgetVoucher->identity, productId: $offer->id);

        $this->makeTestProductVoucher($fund, $this->makeIdentity(), productId: $offer->id);
        $approval->update(['limit_total' => 1]);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($issuedVoucher->address, $headers, $providerParams, $offer)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '0.00')
            ->assertJsonPath('data.amount_external', '25.00')
            ->json('data.quote');

        $this->assertProductUnavailable($budgetVoucher, $offer, $headers, $providerParams, $quote);

        $response = $this->payWithVoucher($issuedVoucher->address, $headers, [
            ...$providerParams,
            'product_id' => $offer->id,
            'quote' => $quote,
            'amount_external_payment_method' => 'card',
        ]);

        $transaction = $this->assertRecordedPayment($response, $issuedVoucher, $employee, $offer);

        $this->assertSame('25.00', $transaction->amount_external);
        $this->assertSame('0.00', $transaction->amount_voucher);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentCredentialCannotSpendAnIssuedChildVoucherForAPurchase(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization, 60);
        $this->approveCheckoutOffer($fundProvider, $product);

        $issuedProductVoucher = $this->makeTestProductVoucher(
            $voucher->fund,
            $voucher->identity,
            ['parent_id' => $voucher->id],
            productId: $product->id,
            price: 60,
        );

        $before = $this->paymentState($issuedProductVoucher);

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertForbidden()
            ->assertJsonPath('error', 'no_available_actions');

        $quote = $this
            ->apiGetProviderVoucherProductQuote($issuedProductVoucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '60.00')
            ->json('data.quote');

        $this
            ->rejectedPayment($voucher, $headers, [...$providerParams, 'product_id' => $product->id, 'quote' => $quote])
            ->assertForbidden()
            ->assertJsonPath('error', 'no_available_actions');

        $this->assertSame(0, $product->countSold());
        $this->assertSame($before, $this->paymentState($issuedProductVoucher));
    }

    /**
     * @param string $field
     * @param string|null $replacement
     * @throws Throwable
     * @return void
     */
    #[DataProvider('invalidQuoteFields')]
    public function testDirectPurchaseRejectsAnIncompleteOrAlteredQuote(string $field, ?string $replacement): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id];
        $product = $this->makeTestProduct($employee->organization, 29);
        $this->approveCheckoutOffer($fundProvider, $product);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->assertJsonStructure(['data' => ['quote' => [$field]]])
            ->json('data.quote');

        if ($replacement === null) {
            unset($quote[$field]);
        } else {
            $quote[$field] = $replacement;
        }

        $this
            ->rejectedPayment($voucher, $headers, [...$params, 'product_id' => $product->id, 'quote' => $quote])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors('quote');

        $this->assertSame(['60.00', 0], $this->paymentState($voucher));
        $this->assertSame(0, $product->countSold());
    }

    /**
     * @return array
     */
    public static function invalidQuoteFields(): array
    {
        return [
            'wrong source' => ['payment_source', 'external'],
            'changed requester price' => ['user_price', '28.00'],
            'changed voucher debit' => ['amount_voucher', '28.00'],
            'changed shortfall' => ['amount_extra', '1.00'],
            'zero instead of null' => ['amount_external', '0.00'],
            'missing nullable field' => ['amount_external', null],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPurchaseRejectsAChangedVoucherDebitWithoutAShortfall(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id];
        $product = $this->makeTestProduct($employee->organization, 29);
        $approval = $this->approveCheckoutOffer($fundProvider, $product);

        $original = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.quote.amount_voucher', '29.00')
            ->assertJsonPath('data.quote.amount_extra', '0.00')
            ->json('data.quote');

        $product->update(['price' => 30]);
        $note = "Stale quote for product $product->id";

        $this
            ->rejectedPayment($voucher, $headers, [
                ...$params,
                'product_id' => $product->id,
                'quote' => $original,
                'note' => $note,
            ])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors('quote');

        $this->assertSame(0, $product->countSold());
        $this->assertDatabaseMissing('voucher_transaction_notes', ['message' => $note]);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.quote.amount_voucher', '30.00')
            ->assertJsonPath('data.quote.amount_extra', '0.00')
            ->json('data.quote');

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$params,
            'product_id' => $product->id,
            'quote' => [
                ...$quote,
                'user_price_locale' => '€ 30,-',
                'amount_voucher_locale' => '€ 30,-',
                'voucher' => ['id' => $voucher->id],
            ],
        ]);

        $transaction = $this->assertRecordedPayment($response, $voucher, $employee, $product);

        $this->assertSame($approval->id, $transaction->fund_provider_product_id);
        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertSame('30.00', currency_format($transaction->amount));
        $this->assertSame('30.00', $transaction->amount_voucher);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertNull($transaction->amount_external);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertNull($transaction->price_before_discount);
        $this->assertNull($transaction->price_after_discount);
        $this->assertSame(['30.00', 1], $this->paymentState($voucher));
        $this->assertSame(1, $product->countSold());
        $this->assertFalse($voucher->product_reservations()->exists());
        $this->assertFalse($voucher->product_vouchers()->exists());
    }

    /**
     * @param string $source
     * @param int $price
     * @param string $field
     * @param string $collection
     * @throws Throwable
     * @return void
     */
    #[DataProvider('changedCollections')]
    public function testPurchaseRejectsACollectionAmountThatChangedAfterTheQuote(
        string $source,
        int $price,
        string $field,
        string $collection,
    ): void {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization, $price);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => $source]);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath("data.$field", $collection)
            ->json('data.quote');

        $product->update(['price' => $price + 1]);

        $this
            ->rejectedPayment($voucher, $headers, [
                ...$providerParams,
                'product_id' => $product->id,
                'quote' => $quote,
                $field . '_payment_method' => 'card',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quote');

        $this->assertSame(0, $product->countSold());
    }

    /**
     * @return array
     */
    public static function changedCollections(): array
    {
        return [
            'voucher shortfall' => ['voucher', 75, 'amount_extra', '15.00'],
            'external payment' => ['external', 30, 'amount_external', '30.00'],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRegularExternalOfferUsesTheCollectionLimitAfterSubsidy(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        Config::set('forus.transactions.max_checkout_price', 25);

        $sponsor = $fundProvider->fund->organization;
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id];
        $product = $this->makeTestProduct($employee->organization, 30);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[
                'id' => $product->id,
                'payment_type' => 'subsidy',
                'payment_source' => 'external',
                'amount' => 5,
            ]],
        ], $sponsor->identity);

        $products = $this->apiGetProviderVoucherProducts($voucher->address, $headers, $params);

        $this->assertListIds($products, [$product->id]);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.quote.amount_external', '25.00')
            ->json('data.quote');

        Config::set('forus.transactions.max_checkout_price', 24.99);

        $this->assertListIds($this->apiGetProviderVoucherProducts($voucher->address, $headers, $params), []);

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertNotFound()
            ->assertJsonPath('error', 'product_unavailable');

        $this
            ->rejectedPayment($voucher, $headers, [
                ...$params,
                'product_id' => $product->id,
                'quote' => $quote,
                'amount_external_payment_method' => 'card',
            ])
            ->assertNotFound()
            ->assertJsonPath('error', 'product_unavailable');

        $this->assertSame(['60.00', 0], $this->paymentState($voucher));
        $this->assertSame(0, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDisablingExternalPaymentsRejectsAnEarlierQuoteWithoutChargingTheVoucher(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id];
        $product = $this->makeTestProduct($employee->organization, 25);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.amount_external', '25.00')
            ->json('data.quote');

        $voucher->fund->fund_config->forceFill(['show_payment_source' => false])->save();

        $this->assertListIds($this->apiGetProviderVoucherProducts($voucher->address, $headers, $params), []);
        $this->assertProductUnavailable($voucher, $product, $headers, $params, $quote);

        $this
            ->rejectedPayment($voucher, $headers, [
                ...$params,
                'product_id' => $product->id,
                'quote' => $quote,
                'amount_external_payment_method' => 'card',
            ])
            ->assertNotFound()
            ->assertJsonPath('error', 'product_unavailable');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testWithdrawnApprovalBlocksTheQuoteAndPaymentAfterScan(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization);

        $this->approveCheckoutOffer($fundProvider, $product);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->json('data.quote');

        $fundProvider->update(['state' => FundProvider::STATE_UNSUBSCRIBED]);

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertForbidden()
            ->assertJsonPath('error', 'provider_unsubscribed');

        $this
            ->rejectedPayment($voucher, $headers, [...$params, 'product_id' => $product->id, 'quote' => $quote])
            ->assertForbidden()
            ->assertJsonPath('error', 'provider_unsubscribed');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductBecomingUnavailableReturnsTheProductErrorForQuoteAndPayment(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->json('data.quote');

        $product->delete();

        $this->assertProductUnavailable($voucher, $product, $headers, $providerParams, $quote);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testInformationalPurchaseRecordsAnExplicitZeroPrice(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $sponsor = $fundProvider->fund->organization;
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id, 'checkout_price' => 0];

        $product = $this->makeTestProduct($employee->organization, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_INFORMATIONAL,
            'unlimited_stock' => true,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, ['allow_products' => true], $sponsor->identity);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.quote.payment_source', 'external')
            ->assertJsonPath('data.quote.amount_external', '0.00')
            ->json('data.quote');

        $payment = [...$params, 'product_id' => $product->id, 'quote' => $quote];

        $this
            ->rejectedPayment($voucher, $headers, [...$payment, 'amount_external_payment_method' => 'card'])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors('amount_external_payment_method');

        $this->assertSame(0, $product->countSold());

        $response = $this->payWithVoucher($voucher->address, $headers, $payment);

        $transaction = $this->assertRecordedPayment($response, $voucher, $employee, $product);

        $this->assertNull($transaction->fund_provider_product_id);
        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('0.00', $transaction->amount_external);
        $this->assertSame('0.00', $transaction->price_before_discount);
        $this->assertSame('0.00', $transaction->price_after_discount);
        $this->assertSame('0.00', $transaction->product_price);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertSame(['60.00', 1], $this->paymentState($voucher));
        $this->assertSame(1, $product->countSold());
        $this->assertFalse($voucher->product_reservations()->exists());
        $this->assertFalse($voucher->product_vouchers()->exists());
    }

    /**
     * @param string $priceType
     * @param array $input
     * @throws Throwable
     * @return void
     */
    #[DataProvider('invalidCheckoutPrices')]
    public function testQuoteAndPurchaseValidateCheckoutPriceByOfferType(string $priceType, array $input): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];
        $price = $priceType === Product::PRICE_TYPE_REGULAR ? 10 : 0;

        $product = $this->makeTestProduct($employee->organization, $price, attributes: [
            'price_type' => $priceType,
            'price_discount' => $priceType === Product::PRICE_TYPE_DISCOUNT_FIXED ? 5 : 0,
            'unlimited_stock' => $priceType === Product::PRICE_TYPE_INFORMATIONAL,
        ]);

        $this->approveCheckoutOffer($fundProvider, $product);

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, [...$providerParams, ...$input], $product)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('checkout_price');

        $params = $priceType === Product::PRICE_TYPE_REGULAR
            ? $providerParams
            : [...$providerParams, 'checkout_price' => 40];

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->json('data.quote');

        $this
            ->rejectedPayment($voucher, $headers, [
                ...$providerParams,
                'product_id' => $product->id,
                'quote' => $quote,
                ...$input,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('checkout_price');

        $this->assertSame(0, $product->countSold());
    }

    /**
     * @return array
     */
    public static function invalidCheckoutPrices(): array
    {
        return [
            'discount without till price' => [Product::PRICE_TYPE_DISCOUNT_FIXED, []],
            'fixed price with till price' => [Product::PRICE_TYPE_REGULAR, ['checkout_price' => 20]],
            'informational without price' => [Product::PRICE_TYPE_INFORMATIONAL, []],
            'informational with null price' => [Product::PRICE_TYPE_INFORMATIONAL, ['checkout_price' => null]],
            'informational with excess precision' => [Product::PRICE_TYPE_INFORMATIONAL, ['checkout_price' => '1.001']],
        ];
    }

    /**
     * @param array $inputs
     * @param string $field
     * @throws Throwable
     * @return void
     */
    #[DataProvider('invalidPurchaseInputs')]
    public function testProductPurchaseRejectsPaymentOverrides(array $inputs, string $field): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization, 30);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $quote = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->json('data.quote');

        $this
            ->rejectedPayment($voucher, $headers, [
                ...$providerParams,
                'product_id' => $product->id,
                'quote' => $quote,
                ...$inputs,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertSame(0, $product->countSold());
    }

    /**
     * @return array
     */
    public static function invalidPurchaseInputs(): array
    {
        return [
            'forged source' => [
                ['amount_external_payment_method' => 'card', 'payment_source' => 'voucher'],
                'payment_source',
            ],
            'manual amount' => [['amount_external_payment_method' => 'card', 'amount' => 30], 'amount'],
            'missing method' => [[], 'amount_external_payment_method'],
        ];
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param array $headers
     * @param array $providerParams
     * @param array $quote
     * @return void
     */
    private function assertProductUnavailable(
        Voucher $voucher,
        Product $product,
        array $headers,
        array $providerParams,
        array $quote,
    ): void {
        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertNotFound()
            ->assertJsonPath('error', 'product_unavailable');

        $this
            ->rejectedPayment($voucher, $headers, [...$providerParams, 'product_id' => $product->id, 'quote' => $quote])
            ->assertNotFound()
            ->assertJsonPath('error', 'product_unavailable');

        $this->assertSame(0, $product->countSold());
    }
}
