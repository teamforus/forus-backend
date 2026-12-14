<?php

namespace Tests\Feature\AppProvider;

use App\Models\FundProvider;
use App\Models\Product;
use App\Models\Voucher;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderVoucherCheckout;
use Throwable;

class ProviderVoucherProductPaymentTest extends TestCase
{
    use MakesProviderVoucherCheckout;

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

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath('data.user_price', '29.00')
            ->assertJsonPath('data.amount_voucher', '29.00')
            ->assertJsonPath('data.amount_extra', '0.00')
            ->assertJsonPath('data.amount_external', null)
            ->assertJsonPath('data.payment_source', 'voucher');

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$providerParams,
            'product_id' => $product->id,
        ]);

        $transaction = $this->assertRecordedPayment($response, $voucher, $employee, $product);

        $this->assertSame('29.00', currency_format($transaction->amount));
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

        $quotedExtraAmount = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '60.00')
            ->assertJsonPath('data.amount_extra', '15.00')
            ->json('data.amount_extra');

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$providerParams,
            'product_id' => $product->id,
            'amount_extra' => $quotedExtraAmount,
            'amount_extra_payment_method' => 'cash',
        ]);

        $transaction = $this->assertRecordedPayment($response, $voucher, $employee, $product);

        $this->assertSame('60.00', $transaction->amount_voucher);
        $this->assertSame('60.00', currency_format($transaction->amount));
        $this->assertSame($quotedExtraAmount, currency_format($transaction->amount_extra_cash));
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

        $quotedExternalAmount = $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $query, $product)
            ->assertOk()
            ->assertJsonPath('data.payment_source', 'external')
            ->assertJsonPath('data.user_price', '32.00')
            ->assertJsonPath('data.amount_external', '32.00')
            ->assertJsonPath('data.amount_extra', '0.00')
            ->assertJsonPath('data.amount_voucher', '0.00')
            ->json('data.amount_external');

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$providerParams,
            'product_id' => $product->id,
            'checkout_price' => 40,
            'amount_external' => $quotedExternalAmount,
            'amount_external_payment_method' => 'card',
        ]);

        $transaction = $this->assertRecordedPayment($response, $voucher, $employee, $product);

        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertSame($quotedExternalAmount, $transaction->amount_external);
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertSame('40.00', $transaction->price_before_discount);
        $this->assertSame('32.00', $transaction->price_after_discount);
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
        $this->assertProductUnavailable($issuedProductVoucher, $otherOffer, $headers, $providerParams);

        $this
            ->apiGetProviderVoucherProductQuote($issuedProductVoucher->address, $headers, $providerParams, $offer)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '25.00');

        $response = $this->payWithVoucher($issuedProductVoucher->address, $headers, [
            ...$providerParams,
            'product_id' => $offer->id,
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
        $this->assertProductUnavailable($budgetVoucher, $offer, $headers, $providerParams);

        $externalAmount = $this
            ->apiGetProviderVoucherProductQuote($issuedVoucher->address, $headers, $providerParams, $offer)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '0.00')
            ->assertJsonPath('data.amount_external', '25.00')
            ->json('data.amount_external');

        $response = $this->payWithVoucher($issuedVoucher->address, $headers, [
            ...$providerParams,
            'product_id' => $offer->id,
            'amount_external' => $externalAmount,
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

        $this
            ->rejectedPayment($voucher, $headers, [...$providerParams, 'product_id' => $product->id])
            ->assertForbidden()
            ->assertJsonPath('error', 'no_available_actions');

        $this->assertSame(0, $product->countSold());
        $this->assertSame($before, $this->paymentState($issuedProductVoucher));

        $this
            ->apiGetProviderVoucherProductQuote($issuedProductVoucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '60.00');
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

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertOk()
            ->assertJsonPath("data.$field", $collection);

        $product->update(['price' => $price + 1]);

        $this
            ->rejectedPayment($voucher, $headers, [
                ...$providerParams,
                'product_id' => $product->id,
                $field => $collection,
                $field . '_payment_method' => 'card',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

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

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertOk()
            ->assertJsonPath('data.amount_external', '25.00');

        $voucher->fund->fund_config->forceFill(['show_payment_source' => false])->save();

        $this->assertListIds($this->apiGetProviderVoucherProducts($voucher->address, $headers, $params), []);
        $this->assertProductUnavailable($voucher, $product, $headers, $params);

        $this
            ->rejectedPayment($voucher, $headers, [
                ...$params,
                'product_id' => $product->id,
                'amount_external' => '25.00',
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
        $this->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)->assertOk();

        $fundProvider->update(['state' => FundProvider::STATE_UNSUBSCRIBED]);

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $params, $product)
            ->assertForbidden()
            ->assertJsonPath('error', 'provider_unsubscribed');

        $this
            ->rejectedPayment($voucher, $headers, [...$params, 'product_id' => $product->id])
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

        $this->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)->assertOk();

        $product->delete();

        $this->assertProductUnavailable($voucher, $product, $headers, $providerParams);
    }

    /**
     * @param string $priceType
     * @param array $input
     * @throws Throwable
     * @return void
     */
    #[DataProvider('invalidCheckoutPrices')]
    public function testCheckoutPriceIsRequiredOnlyForDiscountOffers(string $priceType, array $input): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization, attributes: [
            'price_type' => $priceType,
            'price_discount' => 5,
        ]);

        $this->approveCheckoutOffer($fundProvider, $product);

        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, [...$providerParams, ...$input], $product)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('checkout_price');

        $this
            ->rejectedPayment($voucher, $headers, [...$providerParams, 'product_id' => $product->id, ...$input])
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

        $this
            ->rejectedPayment($voucher, $headers, [...$providerParams, 'product_id' => $product->id, ...$inputs])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertSame(0, $product->countSold());
    }

    /**
     * @return array
     */
    public static function invalidPurchaseInputs(): array
    {
        $externalPaymentFields = ['amount_external' => 30, 'amount_external_payment_method' => 'card'];

        return [
            'forged source' => [[...$externalPaymentFields, 'payment_source' => 'voucher'], 'payment_source'],
            'manual amount' => [[...$externalPaymentFields, 'amount' => 30], 'amount'],
            'missing method' => [['amount_external' => 30], 'amount_external_payment_method'],
        ];
    }

    /**
     * @param Voucher $voucher
     * @param Product $product
     * @param array $headers
     * @param array $providerParams
     * @return void
     */
    private function assertProductUnavailable(
        Voucher $voucher,
        Product $product,
        array $headers,
        array $providerParams,
    ): void {
        $this
            ->apiGetProviderVoucherProductQuote($voucher->address, $headers, $providerParams, $product)
            ->assertNotFound()
            ->assertJsonPath('error', 'product_unavailable');

        $this
            ->rejectedPayment($voucher, $headers, [...$providerParams, 'product_id' => $product->id])
            ->assertNotFound()
            ->assertJsonPath('error', 'product_unavailable');

        $this->assertSame(0, $product->countSold());
    }
}
