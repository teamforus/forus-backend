<?php

namespace Tests\Feature\AppProvider;

use App\Models\Employee;
use App\Models\FundProductLimit;
use App\Models\Product;
use App\Models\ProductReservation;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderVoucherCheckout;
use Tests\Traits\MakesTestFundProductLimits;
use Throwable;

class ProviderVoucherReservationRedemptionTest extends TestCase
{
    use MakesProviderVoucherCheckout;
    use MakesTestFundProductLimits;

    /**
     * @throws Throwable
     * @return void
     */
    public function testInformationalReservationRespectsAmountLimitAtRedemption(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $provider->id, 'checkout_price' => '40.00'];

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_INFORMATIONAL,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $regular = $this->makeTestProduct($provider, 5);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'voucher']);
        $this->approveCheckoutOffer($fundProvider, $regular, ['limit_per_identity' => 10]);
        $limit = $this->makeFundProductLimit($voucher->fund, limit: 40, limitBy: FundProductLimit::LIMIT_BY_AMOUNT);

        $reservation = $this->apiMakeProductReservation([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ], $voucher->identity);

        $child = $reservation->product_voucher;
        $this->assertTrue($reservation->isPending());
        $this->assertSame('0.00', $reservation->amount_voucher);

        $quote = $this
            ->apiQuoteProviderVoucherReservation($child->address, $reservation->id, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', '40.00')
            ->json('data.quote');

        $limit->update(['limit' => 30]);
        $error = __('validation.product_reservation.no_identity_stock');
        $payment = [...$params, 'reservation_id' => $reservation->id, 'quote' => $quote];

        $this
            ->apiQuoteProviderVoucherReservation($child->address, $reservation->id, $headers, $params)
            ->assertUnprocessable()
            ->assertJsonPath('errors.checkout_price.0', $error);

        $this
            ->rejectedPayment($child, $headers, $payment, $voucher)
            ->assertUnprocessable()
            ->assertJsonPath('errors.checkout_price.0', $error);

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertSame('60.00', $voucher->fresh()->amount_available);

        $params['checkout_price'] = '25.00';

        $quote = $this
            ->apiQuoteProviderVoucherReservation($child->address, $reservation->id, $headers, $params)
            ->assertOk()
            ->json('data.quote');

        $payment = [...$params, 'reservation_id' => $reservation->id, 'quote' => $quote];
        $this->payWithVoucher($child->address, $headers, $payment)->assertCreated();

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame('25.00', $reservation->amount_voucher);
        $this->assertSame('35.00', $voucher->fresh()->amount_available);

        $webshopHeaders = $this->makeWebshopHeaders($voucher->identity, $voucher->fund);

        $this
            ->apiGetReservationOptionsRequest($regular->id, $webshopHeaders)
            ->assertOk()
            ->assertJsonPath('data.vouchers.0.remaining_uses', 1);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testQuotesAndRedeemsFixedDiscountThroughScannedVoucher(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $provider = $employee->organization;
        $fund = $fundProvider->fund;
        $sponsor = $fund->organization;
        $fund->forceFill(['external_payment_min_voucher_balance' => 60])->save();
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED,
            'price_discount' => 5,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, ['allow_products' => true], $sponsor->identity);

        $reservation = $this->apiMakeProductReservation([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ], $voucher->identity);

        $child = $reservation->product_voucher;

        $this->assertTrue($reservation->isPending());
        $this->assertNull($reservation->fund_provider_product_id);
        $this->assertSame($voucher->id, $reservation->voucher_id);
        $this->assertSame('external', $reservation->payment_source->value);
        $this->assertSame(['60.00', 0], $this->paymentState($voucher));
        $this->assertSame(['0.00', 0], $this->paymentState($child));
        $this->assertSame(1, $product->countReserved());

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[
                'id' => $product->id,
                'payment_type' => 'subsidy',
                'amount' => 3,
                'payment_source' => 'voucher',
            ]],
        ], $sponsor->identity);

        $this->assertSame('voucher', $product->getFundProviderProduct($fund)->payment_source->value);

        $this->spendFromFundingVoucher($voucher, $provider, $headers, '1.00');
        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();

        $this->assertSame(['59.00', 1], $this->paymentState($voucher));

        $this
            ->apiGetProviderVoucherReservations($voucher->address, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.0.checkout_price_required', true)
            ->assertJsonPath('data.0.amount_external', null)
            ->assertJsonPath('data.0.amount_external_locale', null);

        $params['checkout_price'] = '12.00';

        $quoteResponse = $this
            ->apiQuoteProviderVoucherReservation($voucher->address, $reservation->id, $headers, $params)
            ->assertOk()
            ->assertExactJson(['data' => [
                'quote' => [
                    'payment_source' => 'external',
                    'user_price' => '7.00',
                    'amount_voucher' => '0.00',
                    'amount_extra' => '0.00',
                    'amount_external' => '7.00',
                ],
                'price_after_discount' => '7.00',
                'user_price' => '7.00',
                'user_price_locale' => currency_format_locale(7),
                'payment_source' => 'external',
                'amount_voucher' => '0.00',
                'amount_voucher_locale' => currency_format_locale(0),
                'amount_extra' => '0.00',
                'amount_extra_locale' => currency_format_locale(0),
                'amount_external' => '7.00',
                'amount_external_locale' => currency_format_locale(7),
            ]]);

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertSame('0.00', $reservation->amount_external);
        $this->assertNull($reservation->extra_payment);

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$params,
            'reservation_id' => $reservation->id,
            'quote' => $quoteResponse->json('data.quote'),
            'amount_external_payment_method' => 'card',
        ]);

        $transaction = $this->assertRecordedPayment($response, $child, $employee, $product);

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame($transaction->id, $reservation->voucher_transaction_id);
        $this->assertNull($reservation->fund_provider_product_id);
        $this->assertSame('0.00', currency_format($reservation->amount));
        $this->assertSame('0.00', $reservation->amount_voucher);
        $this->assertSame('0.00', $reservation->amount_extra);
        $this->assertSame('7.00', $reservation->amount_external);
        $this->assertNull($transaction->fund_provider_product_id);
        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertSame($reservation->amount_external, $transaction->amount_external);
        $this->assertSame('12.00', $transaction->price_before_discount);
        $this->assertSame('7.00', $transaction->price_after_discount);
        $this->assertSame('7.00', $transaction->product_price);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertSame('0.00', currency_format($child->fresh()->amount));
        $this->assertSame(['59.00', 1], $this->paymentState($voucher));
        $this->assertSame(['0.00', 1], $this->paymentState($child));
        $this->assertSame(0, $product->countReserved());
        $this->assertSame(1, $product->countSold());
    }

    /**
     * @param array $pricing
     * @param string $field
     * @throws Throwable
     * @return void
     */
    #[DataProvider('invalidDiscountRedemptions')]
    public function testInvalidDiscountRedemptionPreservesReservation(array $pricing, string $field): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();
        $product = $this->makeTestProduct($employee->organization);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $this->makeUnpricedReservation($voucher, $approval, 'discount_fixed', '5');
        $before = $reservation->refresh()->getAttributes();

        $this->assertInvalidRedemption($employee, $reservation, $voucher, [
            'reservation_id' => $reservation->id,
            ...$pricing,
        ], $field);

        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertNull($reservation->extra_payment);
        $this->assertSame('0.00', $reservation->amount_external);
        $this->assertSame('0.00', currency_format($reservation->amount));
        $this->assertSame(0, $reservation->product_voucher->transactions()->count());
    }

    /**
     * @return array
     */
    public static function invalidDiscountRedemptions(): array
    {
        $quote = [
            'payment_source' => 'external',
            'user_price' => '7.00',
            'amount_voucher' => '0.00',
            'amount_extra' => '0.00',
            'amount_external' => '7.00',
        ];

        $zero = [...$quote, 'user_price' => '0.00', 'amount_external' => '0.00'];

        return [
            'missing till price' => [['quote' => $quote], 'checkout_price'],
            'missing confirmation' => [['checkout_price' => 12], 'quote'],
            'incorrect confirmation' => [
                ['checkout_price' => 12, 'quote' => [...$quote, 'user_price' => '6.00']],
                'quote',
            ],
            'missing payment method' => [
                ['checkout_price' => 12, 'quote' => $quote],
                'amount_external_payment_method',
            ],
            'method for zero collection' => [
                ['checkout_price' => 5, 'quote' => $zero, 'amount_external_payment_method' => 'cash'],
                'amount_external_payment_method',
            ],
            'extra on external reservation' => [
                ['checkout_price' => 12, 'quote' => $quote, 'amount_extra' => 2],
                'amount_extra',
            ],
            'incomplete quote' => [
                ['checkout_price' => 12, 'quote' => ['amount_external' => '7.00']],
                'quote',
            ],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testInformationalReservationDebitsTheParentWhenTheChildIsScanned(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $provider->id];
        $sponsor = $fundProvider->fund->organization;

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_INFORMATIONAL,
            'unlimited_stock' => true,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[
                'id' => $product->id,
                'payment_type' => 'budget',
                'payment_source' => 'voucher',
            ]],
        ], $sponsor->identity);

        $approval = $product->getFundProviderProduct($voucher->fund);

        $this
            ->apiGetProviderVoucherProducts($voucher->address, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.checkout_price_required', true);

        $reservation = $this->apiMakeProductReservation([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ], $voucher->identity);

        $child = $reservation->product_voucher;

        $this->assertSame($approval->id, $reservation->fund_provider_product_id);
        $this->assertSame('voucher', $reservation->payment_source->value);
        $this->assertSame(1, $product->countReserved());

        $this
            ->apiGetProviderVoucherReservations($child->address, $headers, $params)
            ->assertOk()
            ->assertJsonStructure(['data' => [['amount_external']]])
            ->assertJsonPath('data.0.id', $reservation->id)
            ->assertJsonPath('data.0.checkout_price_required', true)
            ->assertJsonPath('data.0.amount_external', null);

        $params['checkout_price'] = '24.50';

        $quote = $this
            ->apiQuoteProviderVoucherReservation($child->address, $reservation->id, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.payment_source', 'voucher')
            ->assertJsonPath('data.price_after_discount', '24.50')
            ->assertJsonPath('data.user_price', '24.50')
            ->assertJsonPath('data.amount_voucher', '24.50')
            ->assertJsonPath('data.amount_extra', '0.00')
            ->assertJsonPath('data.amount_external', null)
            ->json('data.quote');

        $payment = [...$params, 'reservation_id' => $reservation->id, 'quote' => $quote];
        $before = $reservation->refresh()->getAttributes();

        $this->assertInvalidRedemption($employee, $reservation, $voucher, [
            ...$payment,
            'amount_external' => '0.00',
        ], 'amount_external');

        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertSame(['60.00', 0], $this->paymentState($voucher));
        $this->assertSame(['0.00', 0], $this->paymentState($child));
        $this->assertSame('0.00', $reservation->amount_voucher);
        $this->assertNull($reservation->extra_payment);

        $response = $this->payWithVoucher($child->address, $headers, $payment);

        $transaction = $this->assertRecordedPayment($response, $child, $employee, $product);

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame($transaction->id, $reservation->voucher_transaction_id);
        $this->assertSame($voucher->id, $reservation->voucher_id);
        $this->assertSame('24.50', currency_format($reservation->amount));
        $this->assertSame('24.50', $reservation->amount_voucher);
        $this->assertSame('0.00', $reservation->amount_extra);
        $this->assertSame('0.00', $reservation->amount_external);
        $this->assertSame($approval->id, $transaction->fund_provider_product_id);
        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertSame('24.50', $transaction->price_before_discount);
        $this->assertSame('24.50', $transaction->price_after_discount);
        $this->assertSame('24.50', currency_format($transaction->amount));
        $this->assertSame('24.50', $transaction->amount_voucher);
        $this->assertNull($transaction->amount_external);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertSame('24.50', currency_format($child->fresh()->amount));
        $this->assertSame(['0.00', 1], $this->paymentState($child));
        $this->assertSame(['35.50', 0], $this->paymentState($voucher));
        $this->assertSame(0, $product->countReserved());
        $this->assertSame(1, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDiscountCoveringCheckoutPriceNeedsNoPaymentMethod(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();
        $provider = $employee->organization;
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $product = $this->makeTestProduct($provider);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $this->makeUnpricedReservation($voucher, $approval, 'discount_fixed', '10');

        $id = $this
            ->payWithVoucher($voucher->address, $headers, [
                'organization_id' => $provider->id,
                'reservation_id' => $reservation->id,
                'checkout_price' => 6,
                'quote' => [
                    'payment_source' => 'external',
                    'user_price' => '0.00',
                    'amount_voucher' => '0.00',
                    'amount_extra' => '0.00',
                    'amount_external' => '0.00',
                ],
            ])
            ->assertCreated()
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame('0.00', $transaction->price_after_discount);
        $this->assertSame('0.00', $transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentScanRedeemsItsReservationUsingTheSavedExternalAmount(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        Config::set('forus.transactions.max_checkout_price', 25);

        $product = $this->makeTestProduct($employee->organization, 25, attributes: ['total_amount' => 1]);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        Config::set('forus.transactions.max_checkout_price', 20);
        $voucher->fund->fund_config->forceFill(['show_payment_source' => false])->save();
        $product->update(['price' => 30]);

        $before = $this->paymentState($voucher);

        $reservations = $this->apiGetProviderVoucherReservations($voucher->address, $headers, $providerParams);

        $this->assertListIds($reservations, [$reservation->id]);

        $reservations->assertJsonPath('data.0.amount_external', '25.00');

        $response = $this->payWithVoucher($voucher->address, $headers, [
            ...$providerParams,
            'reservation_id' => $reservation->id,
            'amount_external_payment_method' => 'card',
        ]);

        $transaction = $this->assertRecordedPayment($response, $reservation->product_voucher, $employee, $product);

        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertSame('25.00', $transaction->amount_external);
        $this->assertSame('25.00', $transaction->product_price);
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertNull($transaction->price_before_discount);
        $this->assertNull($transaction->price_after_discount);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame($transaction->id, $reservation->refresh()->voucher_transaction_id);
        $this->assertTrue($reservation->isAccepted());
        $this->assertSame(1, $product->countSold());
        $this->assertSame($before, $this->paymentState($voucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationChildScanListsAndRedeemsOnlyItsOwnReservation(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $providerParams = ['organization_id' => $employee->organization_id];

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['limit_per_identity' => 2]);
        $selectedReservation = $voucher->reserveProduct($product);
        $siblingReservation = $voucher->reserveProduct($product);
        $reservationVoucher = $selectedReservation->product_voucher;
        $before = $this->paymentState($voucher);

        $this
            ->apiGetProviderVoucherScan($reservationVoucher->address, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.product.id', $product->id)
            ->assertJsonPath('data.reservation_id', $selectedReservation->id)
            ->assertJsonPath('data.can_charge_amount', false)
            ->assertJsonPath('data.redeemable_reservations_count', 1)
            ->assertJsonPath('data.purchasable_products_count', 0);

        $reservations = $this->apiGetProviderVoucherReservations(
            $reservationVoucher->address,
            $headers,
            $providerParams,
        );
        $this->assertListIds($reservations, [$selectedReservation->id]);

        $products = $this->apiGetProviderVoucherProducts($reservationVoucher->address, $headers, $providerParams);

        $this->assertListIds($products, []);

        $response = $this->payWithVoucher($reservationVoucher->address, $headers, [
            ...$providerParams,
            'reservation_id' => $selectedReservation->id,
        ]);

        $transaction = $this->assertRecordedPayment($response, $reservationVoucher, $employee, $product);

        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertSame('10.00', currency_format($transaction->amount));
        $this->assertSame($selectedReservation->amount_voucher, $transaction->amount_voucher);
        $this->assertSame('10.00', currency_format($transaction->amount_voucher ?? $transaction->amount));
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertSame($transaction->id, $selectedReservation->refresh()->voucher_transaction_id);
        $this->assertTrue($selectedReservation->isAccepted());
        $this->assertSame(1, $product->countSold());

        $this->assertTrue($siblingReservation->refresh()->isPending());
        $this->assertNull($siblingReservation->voucher_transaction_id);
        $this->assertSame(0, $siblingReservation->product_voucher->transactions()->count());
        $this->assertSame($before, $this->paymentState($voucher));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentScanRejectsAReservationFromAnotherVoucherOfTheSameOwner(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['limit_per_identity' => 2]);

        $otherVoucher = $this->makeTestVoucher($voucher->fund, $voucher->identity, amount: 60);
        $ownReservation = $voucher->reserveProduct($product);
        $otherReservation = $otherVoucher->reserveProduct($product);

        $headers = $this->makeProviderAppHeaders($employee->identity);
        $params = ['organization_id' => $employee->organization_id, 'checkout_price' => '10.00'];

        $this
            ->apiQuoteProviderVoucherReservation($voucher->address, $otherReservation->id, $headers, $params)
            ->assertNotFound();

        $this->assertReservationUnavailable($employee, $voucher, $otherReservation, $ownReservation);
        $this->assertSame(2, $product->countReserved());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testReservationChildScanRejectsItsSiblingReservation(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['limit_per_identity' => 2]);

        $selectedReservation = $voucher->reserveProduct($product);
        $siblingReservation = $voucher->reserveProduct($product);

        $this->assertReservationUnavailable(
            $employee,
            $selectedReservation->product_voucher,
            $siblingReservation,
            $selectedReservation,
        );

        $this->assertSame(2, $product->countReserved());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentScanRejectsAReservationWithAnotherProvider(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['limit_per_identity' => 2]);

        $otherProvider = $this->makeTestProviderOrganization($this->makeIdentity());
        $otherProduct = $this->makeTestProduct($otherProvider);
        $this->addProductToFund($voucher->fund, $otherProduct, false);

        $ownReservation = $voucher->reserveProduct($product);
        $otherReservation = $voucher->reserveProduct($otherProduct);

        $this->assertReservationUnavailable($employee, $voucher, $otherReservation, $ownReservation);
        $this->assertSame(1, $product->countReserved());
        $this->assertSame(1, $otherProduct->countReserved());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testParentAndChildCredentialsCannotRedeemTheSameReservationTwice(): void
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
        $reservation = $voucher->reserveProduct($product);
        $reservationVoucher = $reservation->product_voucher;
        $data = ['reservation_id' => $reservation->id];

        $response = $this->payWithVoucher($voucher->address, $headers, [...$providerParams, ...$data]);

        $transaction = $this->assertRecordedPayment($response, $reservationVoucher, $employee, $product);

        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();

        $this
            ->rejectedPayment($reservationVoucher, $headers, [...$providerParams, ...$data], $voucher)
            ->assertForbidden()
            ->assertJsonPath('error', 'no_available_actions');

        $this->assertSame($transaction->id, $reservation->refresh()->voucher_transaction_id);
        $this->assertTrue($reservation->isAccepted());
        $this->assertSame([$transaction->id], $reservationVoucher->transactions()->pluck('id')->all());
        $this->assertSame(1, $product->countSold());
    }

    /**
     * @param string $field
     * @throws Throwable
     * @return void
     */
    #[DataProvider('redemptionOverrides')]
    public function testReservationRedemptionRejectsOverridesOfSavedDetails(string $field): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product);
        $reservation = $voucher->reserveProduct($product);
        $data = ['reservation_id' => $reservation->id, $field => $field === 'product_id' ? $product->id : 2];

        $this->assertInvalidRedemption($employee, $reservation, $voucher, $data, $field);
    }

    /**
     * @return array
     */
    public static function redemptionOverrides(): array
    {
        return [
            'product selection' => ['product_id'],
            'external amount override' => ['amount_external'],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRequiresAReservationId(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product);
        $reservation = $voucher->reserveProduct($product);

        $this->assertInvalidRedemption($employee, $reservation, $voucher, [], 'reservation_id');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRequiresAPaymentMethodForSavedExternalPayment(): void
    {
        [
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($employee->organization);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        $this->assertInvalidRedemption(
            $employee,
            $reservation,
            $voucher,
            ['reservation_id' => $reservation->id],
            'amount_external_payment_method',
        );
    }

    /**
     * @param Employee $employee
     * @param ProductReservation $reservation
     * @param Voucher $parentVoucher
     * @param array $data
     * @param string $field
     * @return void
     */
    private function assertInvalidRedemption(
        Employee $employee,
        ProductReservation $reservation,
        Voucher $parentVoucher,
        array $data,
        string $field,
    ): void {
        $headers = $this->makeProviderAppHeaders($employee->identity);
        $data = ['organization_id' => $employee->organization_id, ...$data];

        $this
            ->rejectedPayment($reservation->product_voucher, $headers, $data, $parentVoucher)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertSame(1, $reservation->product->countReserved());
        $this->assertSame(0, $reservation->product->countSold());
    }

    /**
     * @param Employee $employee
     * @param Voucher $scannedVoucher
     * @param ProductReservation $unavailableReservation
     * @param ProductReservation $eligibleReservation
     * @return void
     */
    private function assertReservationUnavailable(
        Employee $employee,
        Voucher $scannedVoucher,
        ProductReservation $unavailableReservation,
        ProductReservation $eligibleReservation,
    ): void {
        $this
            ->rejectedPayment(
                $scannedVoucher,
                $this->makeProviderAppHeaders($employee->identity),
                ['organization_id' => $employee->organization_id, 'reservation_id' => $unavailableReservation->id],
                $unavailableReservation->product_voucher,
                $eligibleReservation->product_voucher,
            )
            ->assertNotFound()
            ->assertJsonPath('error', 'reservation_unavailable');

        $this->assertTrue($unavailableReservation->refresh()->isPending());
        $this->assertNull($unavailableReservation->voucher_transaction_id);

        $this->assertTrue($eligibleReservation->refresh()->isPending());
        $this->assertNull($eligibleReservation->voucher_transaction_id);
    }
}
