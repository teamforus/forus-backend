<?php

namespace Tests\Feature\AppProvider;

use App\Models\Product;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Scopes\Builders\ProductSubQuery;
use App\Scopes\Builders\VoucherQuery;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderPassCheckout;
use Throwable;

class ProviderPassReservationRedemptionTest extends TestCase
{
    use MakesProviderPassCheckout;

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedeemsPercentageDiscountUsingOriginalApprovalAndReservedTerms(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];
        $sponsor = $fundProvider->fund->organization;

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $offer = ['id' => $product->id, 'payment_type' => 'subsidy'];

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[...$offer, 'payment_source' => 'external', 'amount' => 10]],
        ], $sponsor->identity);

        $approval = $product->getFundProviderProduct($voucher->fund);

        $reservation = $this->apiMakeProductReservation([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ], $voucher->identity);

        $child = $reservation->product_voucher;

        $this->assertSame($approval->id, $reservation->fund_provider_product_id);
        $this->assertSame('external', $reservation->payment_source->value);
        $this->assertSame($voucher->id, $reservation->voucher_id);
        $this->assertSame(1, $product->countReserved());
        $this->assertSame('60.00', $voucher->fresh()->amount_available);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[...$offer, 'payment_source' => 'voucher', 'amount' => 30]],
        ], $sponsor->identity);

        $product->update(['price_discount' => 50]);

        $currentApproval = $fundProvider->fund_provider_products()->where('product_id', $product->id)->sole();

        $this->assertSoftDeleted($approval);
        $this->assertSame('subsidy', $currentApproval->payment_type);
        $this->assertSame('30.00', $currentApproval->amount);
        $this->assertSame('voucher', $currentApproval->payment_source->value);

        $this
            ->apiGetProviderPassReservations($pass, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.0.checkout_price_required', true)
            ->assertJsonPath('data.0.price_type', 'discount_percentage')
            ->assertJsonPath('data.0.price_discount', '20.00')
            ->assertJsonPath('data.0.amount_external', null)
            ->assertJsonPath('data.0.amount_external_locale', null);

        $params['checkout_price'] = '100.00';

        $quoteResponse = $this
            ->apiQuoteProviderPassReservation($pass, $reservation->id, $headers, $params)
            ->assertOk()
            ->assertExactJson(['data' => [
                'quote' => [
                    'payment_source' => 'external',
                    'user_price' => '70.00',
                    'amount_voucher' => '0.00',
                    'amount_extra' => '0.00',
                    'amount_external' => '70.00',
                ],
                'price_after_discount' => '80.00',
                'user_price' => '70.00',
                'user_price_locale' => currency_format_locale(70),
                'payment_source' => 'external',
                'amount_voucher' => '0.00',
                'amount_voucher_locale' => currency_format_locale(0),
                'amount_extra' => '0.00',
                'amount_extra_locale' => currency_format_locale(0),
                'amount_external' => '70.00',
                'amount_external_locale' => currency_format_locale(70),
            ]]);

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertSame('0.00', $reservation->amount_external);
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertNull($reservation->extra_payment);
        $this->assertFalse($child->transactions()->exists());
        $this->assertSame('0.00', currency_format($child->fresh()->amount));

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$params,
                'reservation_id' => $reservation->id,
                'quote' => $quoteResponse->json('data.quote'),
                'amount_external_payment_method' => 'card',
            ])
            ->assertCreated()
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.organization_id', $provider->id)
            ->json('data.id');

        $transaction = $child->transactions()->sole();

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame($id, $transaction->id);
        $this->assertSame($id, $reservation->voucher_transaction_id);
        $this->assertSame($child->id, $transaction->voucher_id);
        $this->assertSame($approval->id, $reservation->fund_provider_product_id);
        $this->assertSame('10.00', currency_format($reservation->amount));
        $this->assertSame('0.00', $reservation->amount_voucher);
        $this->assertSame('0.00', $reservation->amount_extra);
        $this->assertSame('70.00', $reservation->amount_external);
        $this->assertSame($approval->id, $transaction->fund_provider_product_id);
        $this->assertSame($product->id, $transaction->product_id);
        $this->assertSame($provider->id, $transaction->organization_id);
        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertSame($reservation->amount_external, $transaction->amount_external);
        $this->assertSame('100.00', $transaction->price_before_discount);
        $this->assertSame('80.00', $transaction->price_after_discount);
        $this->assertSame('80.00', $transaction->product_price);
        $this->assertSame('10.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame($provider->findEmployee($provider->identity_address)->id, $transaction->employee_id);
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame('0.00', currency_format($child->refresh()->amount));
        $this->assertSame('0.00', $child->amount_available);
        $this->assertSame(0, $product->countReserved());
        $this->assertSame(1, $product->countSold());
    }

    /**
     * @param string $price
     * @param string $sale
     * @param string $spend
     * @param string $balance
     * @throws Throwable
     * @return void
     */
    #[DataProvider('unavailableReservationSplits')]
    public function testDiscountReservationRejectsAnUnavailablePaymentSplit(
        string $price,
        string $sale,
        string $spend,
        string $balance,
    ): void {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];
        $sponsor = $fundProvider->fund->organization;

        Config::set('forus.transactions.max_amount_extra_cash', 5);

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED,
            'price_discount' => 5,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[
                'id' => $product->id,
                'payment_type' => 'budget',
                'payment_source' => 'voucher',
            ]],
        ], $sponsor->identity);

        $reservation = $this->apiMakeProductReservation([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ], $voucher->identity);

        $child = $reservation->product_voucher;
        $pricing = [...$params, 'checkout_price' => $price];

        $quote = $this
            ->apiQuoteProviderPassReservation($pass, $reservation->id, $headers, $pricing)
            ->assertOk()
            ->assertJsonPath('data.amount_voucher', $sale)
            ->assertJsonPath('data.amount_extra', '0.00')
            ->json('data.quote');

        $this->spendFromFundingVoucher($voucher, $provider, $headers, $spend);
        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();

        $before = $reservation->refresh()->getAttributes();
        $spendId = $voucher->transactions()->sole()->id;
        $error = __('voucher_pass::validation.invalid_payment_split');

        $this->assertSame($balance, $voucher->fresh()->amount_available);

        $this
            ->apiGetProviderPassReservations($pass, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.0.id', $reservation->id);

        $this
            ->apiQuoteProviderPassReservation($pass, $reservation->id, $headers, $pricing)
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['checkout_price' => $error]);

        $this
            ->payWithPass($pass, $headers, [
                ...$pricing,
                'reservation_id' => $reservation->id,
                'quote' => $quote,
            ])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['checkout_price' => $error]);

        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertTrue($reservation->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertNull($reservation->extra_payment);
        $this->assertSame('0.00', currency_format($child->fresh()->amount));
        $this->assertFalse($child->transactions()->exists());
        $this->assertSame(1, $product->countReserved());
        $this->assertSame(0, $product->countSold());
        $this->assertSame($spendId, $voucher->transactions()->sole()->id);
        $this->assertSame($balance, $voucher->fresh()->amount_available);
    }

    /**
     * @return array
     */
    public static function unavailableReservationSplits(): array
    {
        return [
            'one cent below minimum' => ['64.99', '59.99', '0.02', '59.98'],
            'one cent above maximum' => ['65.00', '60.00', '5.01', '54.99'],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testWithdrawnApprovalBlocksPricedReservationRedemption(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];
        $sponsor = $fundProvider->fund->organization;

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED,
            'price_discount' => 5,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[
                'id' => $product->id,
                'payment_type' => 'budget',
                'payment_source' => 'external',
            ]],
        ], $sponsor->identity);

        $reservation = $this->apiMakeProductReservation([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ], $voucher->identity);

        $child = $reservation->product_voucher;
        $pricing = [...$params, 'checkout_price' => '12.00'];

        $this
            ->apiGetProviderPassReservations($pass, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.0.id', $reservation->id);

        $quote = $this
            ->apiQuoteProviderPassReservation($pass, $reservation->id, $headers, $pricing)
            ->assertOk()
            ->assertJsonPath('data.amount_external', '7.00')
            ->json('data.quote');

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'disable_products' => [$product->id],
        ], $sponsor->identity);

        $before = $reservation->refresh()->getAttributes();

        $this->assertSoftDeleted('fund_provider_products', ['id' => $reservation->fund_provider_product_id]);
        $this->assertListIds($this->apiGetProviderPassReservations($pass, $headers, $params), []);

        $this
            ->apiQuoteProviderPassReservation($pass, $reservation->id, $headers, $pricing)
            ->assertNotFound()
            ->assertJsonPath('error', 'reservation_unavailable');

        $this
            ->payWithPass($pass, $headers, [
                ...$pricing,
                'reservation_id' => $reservation->id,
                'quote' => $quote,
                'amount_external_payment_method' => 'card',
            ])
            ->assertNotFound()
            ->assertJsonPath('error', 'reservation_unavailable');

        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertTrue($reservation->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertNull($reservation->extra_payment);
        $this->assertSame('0.00', currency_format($child->fresh()->amount));
        $this->assertFalse($child->transactions()->exists());
        $this->assertSame(1, $product->countReserved());
        $this->assertSame(0, $product->countSold());
        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
    }

    /**
     * @param int $configured
     * @param string $limit
     * @param string $excess
     * @throws Throwable
     * @return void
     */
    #[DataProvider('checkoutPriceLimits')]
    public function testInformationalReservationHonoursCheckoutAndCollectionLimits(
        int $configured,
        string $limit,
        string $excess,
    ): void {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];
        $sponsor = $fundProvider->fund->organization;

        Config::set('forus.transactions.max_checkout_price', $configured);

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_INFORMATIONAL,
            'unlimited_stock' => true,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, ['allow_products' => true], $sponsor->identity);

        $this
            ->apiGetProviderPassProducts($pass, $headers, $params)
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

        $this
            ->apiGetProviderPassReservations($pass, $headers, $params)
            ->assertOk()
            ->assertJsonStructure(['data' => [['amount_external', 'amount_external_locale']]])
            ->assertJsonPath('data.0.id', $reservation->id)
            ->assertJsonPath('data.0.checkout_price_required', true)
            ->assertJsonPath('data.0.payment_source', 'external')
            ->assertJsonPath('data.0.amount_external', null)
            ->assertJsonPath('data.0.amount_external_locale', null);

        $before = $reservation->refresh()->getAttributes();
        $pricing = [...$params, 'checkout_price' => $limit];

        $quote = $this
            ->apiQuoteProviderPassReservation($pass, $reservation->id, $headers, $pricing)
            ->assertOk()
            ->assertJsonPath('data.price_after_discount', $limit)
            ->assertJsonPath('data.amount_external', $limit)
            ->assertJsonPath('data.amount_voucher', '0.00')
            ->json('data.quote');

        $payment = [
            ...$pricing,
            'reservation_id' => $reservation->id,
            'quote' => $quote,
            'amount_external_payment_method' => 'cash',
        ];

        $this
            ->apiQuoteProviderPassReservation($pass, $reservation->id, $headers, [
                ...$params,
                'checkout_price' => $excess,
            ])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors('checkout_price');

        $this
            ->payWithPass($pass, $headers, [...$payment, 'checkout_price' => $excess])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors('checkout_price');

        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertFalse($child->transactions()->exists());

        $this
            ->payWithPass($pass, $headers, [
                ...$payment,
                'quote' => [...$quote, 'amount_external' => $excess],
            ])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors('quote');

        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertTrue($reservation->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertNull($reservation->extra_payment);
        $this->assertSame('0.00', currency_format($child->fresh()->amount));
        $this->assertFalse($child->transactions()->exists());
        $this->assertSame(1, $product->countReserved());
        $this->assertSame(0, $product->countSold());
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
        $this->assertFalse($voucher->transactions()->exists());

        $id = $this
            ->payWithPass($pass, $headers, $payment)
            ->assertCreated()
            ->assertJsonPath('data.organization_id', $provider->id)
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.amount_external', $limit)
            ->json('data.id');

        $transaction = $child->transactions()->sole();

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertNull($reservation->fund_provider_product_id);
        $this->assertSame($voucher->id, $reservation->voucher_id);
        $this->assertSame('0.00', currency_format($reservation->amount));
        $this->assertSame('0.00', $reservation->amount_voucher);
        $this->assertSame('0.00', $reservation->amount_extra);
        $this->assertSame($limit, $reservation->amount_external);
        $this->assertSame($id, $transaction->id);
        $this->assertSame($transaction->id, $reservation->voucher_transaction_id);
        $this->assertSame($child->id, $transaction->voucher_id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame($provider->findEmployee($provider->identity_address)->id, $transaction->employee_id);
        $this->assertSame($product->id, $transaction->product_id);
        $this->assertSame($provider->id, $transaction->organization_id);
        $this->assertNull($transaction->fund_provider_product_id);
        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertSame($limit, $transaction->price_before_discount);
        $this->assertSame($limit, $transaction->price_after_discount);
        $this->assertSame($limit, $transaction->amount_external);
        $this->assertSame('cash', $transaction->amount_external_payment_method->value);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertNull($transaction->amount_extra_cash);
        $this->assertNull($transaction->amount_extra_payment_method);
        $this->assertSame('0.00', currency_format($child->refresh()->amount));
        $this->assertSame('0.00', $child->amount_available);
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
        $this->assertFalse($voucher->transactions()->exists());
        $this->assertSame(0, $product->countReserved());
        $this->assertSame(1, $product->countSold());
    }

    /**
     * @return array
     */
    public static function checkoutPriceLimits(): array
    {
        return [
            'configured maximum' => [25, '25.00', '25.01'],
            'database maximum' => [1000000, '999999.99', '1000000.00'],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDiscountRedemptionUsesTheCurrentParentBalanceAndDebitsItOnce(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $params = ['organization_id' => $provider->id];
        $sponsor = $fundProvider->fund->organization;

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
            'total_amount' => 2,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[
                'id' => $product->id,
                'payment_type' => 'subsidy',
                'amount' => 30,
                'payment_source' => 'voucher',
                'limit_total' => 2,
                'limit_per_identity' => 2,
            ]],
        ], $sponsor->identity);

        $approval = $product->getFundProviderProduct($voucher->fund);

        $assertAvailability = function (int $reserved, int $sold, int $remaining) use ($product, $voucher): void {
            $stats = ProductSubQuery::appendReservationStats(
                ['voucher_id' => $voucher->id],
                Product::query()->whereKey($product->id),
            )->sole();

            $this->assertSame($reserved, $product->countReserved());
            $this->assertSame($sold, $product->countSold());
            $this->assertSame($remaining, $stats->stock_amount);
            $this->assertSame($remaining, $stats->limit_total_available);
            $this->assertSame($remaining, $stats->limit_identity_available);
        };

        $this->assertSame(1, $voucher->fresh()->limit_multiplier);
        $assertAvailability(reserved: 0, sold: 0, remaining: 2);

        $reservation = $this->apiMakeProductReservation([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ], $voucher->identity);

        $child = $reservation->product_voucher;

        $this->assertTrue($reservation->isPending());
        $this->assertSame($approval->id, $reservation->fund_provider_product_id);
        $this->assertSame('voucher', $reservation->payment_source->value);
        $this->assertSame('0.00', $reservation->amount_voucher);
        $this->assertSame('0.00', $reservation->amount_extra);
        $this->assertSame('0.00', currency_format($child->amount));
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
        $assertAvailability(reserved: 1, sold: 0, remaining: 1);

        $this->spendFromFundingVoucher($voucher, $provider, $headers, '20.00');

        $this->assertSame('40.00', $voucher->fresh()->amount_available);

        $params['checkout_price'] = '100.00';

        $quote = $this
            ->apiQuoteProviderVoucherReservation($voucher->address, $reservation->id, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.user_price', '50.00')
            ->assertJsonPath('data.amount_voucher', '40.00')
            ->assertJsonPath('data.amount_extra', '10.00')
            ->json('data.quote');

        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();
        $this->spendFromFundingVoucher($voucher, $provider, $headers, '5.00');
        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();

        $before = $reservation->refresh()->getAttributes();
        $charges = $voucher->transactions()->orderBy('id')->pluck('id')->all();
        $note = "Stale shortfall for reservation $reservation->id";
        $payment = [
            ...$params,
            'reservation_id' => $reservation->id,
            'quote' => $quote,
            'amount_extra_payment_method' => 'card',
        ];

        $this->assertCount(2, $charges);
        $this->assertSame('35.00', $voucher->fresh()->amount_available);

        $this
            ->payWithPass($pass, $headers, [...$payment, 'note' => $note])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['quote' => __('voucher_pass::validation.product_quote_changed')]);

        $this->assertSame($before, $reservation->refresh()->getAttributes());
        $this->assertTrue($reservation->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertNull($reservation->extra_payment);
        $this->assertSame('0.00', currency_format($child->fresh()->amount));
        $this->assertFalse($child->transactions()->exists());
        $this->assertSame('35.00', $voucher->fresh()->amount_available);
        $this->assertSame($charges, $voucher->transactions()->orderBy('id')->pluck('id')->all());
        $this->assertDatabaseMissing('voucher_transaction_notes', ['message' => $note]);
        $assertAvailability(reserved: 1, sold: 0, remaining: 1);

        $payment['quote'] = $this
            ->apiQuoteProviderPassReservation($pass, $reservation->id, $headers, $params)
            ->assertOk()
            ->assertJsonPath('data.price_after_discount', '80.00')
            ->assertJsonPath('data.user_price', '50.00')
            ->assertJsonPath('data.amount_voucher', '35.00')
            ->assertJsonPath('data.amount_extra', '15.00')
            ->json('data.quote');

        $id = $this
            ->payWithPass($pass, $headers, $payment)
            ->assertCreated()
            ->assertJsonPath('data.organization_id', $provider->id)
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.amount', '65.00')
            ->assertJsonPath('data.amount_extra', '15.00')
            ->json('data.id');

        $transaction = $child->transactions()->sole();

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame($voucher->id, $reservation->voucher_id);
        $this->assertSame('65.00', currency_format($reservation->amount));
        $this->assertSame('35.00', $reservation->amount_voucher);
        $this->assertSame('0.00', $reservation->amount_extra);
        $this->assertSame('0.00', $reservation->amount_external);
        $this->assertSame($id, $transaction->id);
        $this->assertSame($transaction->id, $reservation->voucher_transaction_id);
        $this->assertSame($child->id, $transaction->voucher_id);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);
        $this->assertSame($provider->findEmployee($provider->identity_address)->id, $transaction->employee_id);
        $this->assertSame($product->id, $transaction->product_id);
        $this->assertSame($provider->id, $transaction->organization_id);
        $this->assertSame($approval->id, $transaction->fund_provider_product_id);
        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertSame('100.00', $transaction->price_before_discount);
        $this->assertSame('80.00', $transaction->price_after_discount);
        $this->assertSame('65.00', currency_format($transaction->amount));
        $this->assertSame('35.00', $transaction->amount_voucher);
        $this->assertSame('15.00', $transaction->amount_extra_cash);
        $this->assertSame('card', $transaction->amount_extra_payment_method->value);
        $this->assertNull($transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertSame('35.00', currency_format($child->refresh()->amount));
        $this->assertSame('0.00', $child->amount_available);
        $this->assertSame('0.00', $voucher->fresh()->amount_available);
        $assertAvailability(reserved: 0, sold: 1, remaining: 1);

        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();

        $this->assertPaymentRejected($pass, $headers, $child, $payment);

        $balance = VoucherQuery::addBalanceFields(Voucher::query())->findOrFail($voucher->id)->balance;

        $this->assertSame($reservation->getAttributes(), $reservation->fresh()->getAttributes());
        $this->assertSame($transaction->getAttributes(), $child->transactions()->sole()->getAttributes());
        $this->assertSame($charges, $voucher->transactions()->orderBy('id')->pluck('id')->all());
        $this->assertSame('0.00', $voucher->fresh()->amount_available);
        $this->assertSame('0.00', currency_format($balance));
        $assertAvailability(reserved: 0, sold: 1, remaining: 1);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionUsesTheHeldUnitAndSavedExternalPayment(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'fund' => $fund,
            'owner' => $owner,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider, 25, attributes: ['total_amount' => 1]);

        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);
        $issued = $this->makeTestProductVoucher($fund, $owner, productId: $product->id);

        $product->update(['price' => 30]);

        $this
            ->apiGetProviderPassReservations($pass, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.0.id', $reservation->id);

        $availableChoices = $this
            ->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product)
            ->assertOk()
            ->json('data');

        $this->assertNotContains($issued->id, array_column($availableChoices, 'id'));

        $balance = $voucher->fresh()->amount_available;

        $id = $this
            ->payWithPass($pass, $headers, [
                ...$providerParams,
                'reservation_id' => $reservation->id,
                'amount_external_payment_method' => 'card',
            ])
            ->assertCreated()
            ->json('data.id');

        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame($reservation->product_voucher->id, $transaction->voucher_id);
        $this->assertSame($id, $reservation->refresh()->voucher_transaction_id);
        $this->assertTrue($reservation->isAccepted());
        $this->assertSame('25.00', $transaction->amount_external);
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertSame('0.00', currency_format($transaction->amount));
        $this->assertSame('card', $transaction->amount_external_payment_method->value);
        $this->assertSame($pass->id, $transaction->voucher_pass_id);

        $employee = $provider->findEmployee($provider->identity_address);

        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertSame(1, $product->countSold());
        $this->assertSame($balance, $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testAcceptedReservationCannotBeRedeemedAgain(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product);

        $reservation = $voucher->reserveProduct($product);

        $payload = ['reservation_id' => $reservation->id];

        $id = $this->payWithPass($pass, $headers, [...$providerParams, ...$payload])->assertCreated()->json('data.id');

        $this->travel(Config::get('forus.transactions.hard_limit') + 1)->seconds();
        $this->assertPaymentRejected($pass, $headers, $reservation->product_voucher, [...$providerParams, ...$payload]);
        $this->assertSame($id, $reservation->refresh()->voucher_transaction_id);
        $this->assertTrue($reservation->isAccepted());
        $this->assertSame([$id], $reservation->product_voucher->transactions()->pluck('id')->all());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRejectsAnotherProvidersReservation(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
            'fund' => $fund,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product);

        $own = $voucher->reserveProduct($product);
        $otherProduct = $this->makeTestProduct($this->makeTestProviderOrganization($this->makeIdentity()));

        $this->addProductToFund($fund, $otherProduct, false);

        $other = $voucher->reserveProduct($otherProduct);

        $this->assertPaymentRejected($pass, $headers, $other->product_voucher, [
            ...$providerParams,
            'reservation_id' => $other->id,
        ]);

        $this->assertTrue($own->refresh()->isPending());
        $this->assertNull($own->voucher_transaction_id);
        $this->assertSame(0, $own->product_voucher->transactions()->count());
        $this->assertSame(1, $own->product->countReserved());

        $this->assertTrue($other->refresh()->isPending());
        $this->assertNull($other->voucher_transaction_id);
        $this->assertSame(0, $other->product_voucher->transactions()->count());
        $this->assertSame(1, $other->product->countReserved());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRejectsOverridesOfStoredPaymentDetails(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product);

        $reservation = $voucher->reserveProduct($product);

        foreach ([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'amount' => 10,
            'product_category_id' => $product->product_category_id,
            'checkout_price' => 10,
            'quote' => [
                'payment_source' => 'voucher',
                'user_price' => '10.00',
                'amount_voucher' => '10.00',
                'amount_extra' => '0.00',
                'amount_external' => null,
            ],
            'amount_extra' => 1,
            'amount_extra_payment_method' => 'cash',
            'amount_external' => 10,
        ] as $field => $value) {
            $this->assertPaymentRejected(
                $pass,
                $headers,
                $reservation->product_voucher,
                [...$providerParams, 'reservation_id' => $reservation->id, $field => $value],
                $field,
            );

            $this->assertTrue($reservation->refresh()->isPending());
            $this->assertNull($reservation->voucher_transaction_id);
            $this->assertSame(1, $product->countReserved());
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRedemptionRequiresAPaymentMethodForAPositiveExternalAmount(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        $this->assertPaymentRejected(
            $pass,
            $headers,
            $reservation->product_voucher,
            [...$providerParams, 'reservation_id' => $reservation->id],
            'amount_external_payment_method',
        );

        $this->assertTrue($reservation->fresh()->isPending());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFullySubsidizedReservationIsRedeemedWithoutAnExternalPaymentMethod(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'voucher' => $voucher,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product, [
            'payment_source' => 'external',
            'payment_type' => 'subsidy',
            'amount' => $product->price,
        ]);

        $reservation = $voucher->reserveProduct($product, allowExternalPayment: true);

        $this->assertSame('0.00', currency_format($reservation->amount_external));

        $this->assertPaymentRejected($pass, $headers, $reservation->product_voucher, [
            ...$providerParams,
            'reservation_id' => $reservation->id,
            'amount_external_payment_method' => 'cash',
        ], 'amount_external_payment_method');

        $this->assertTrue($reservation->fresh()->isPending());

        $id = $this
            ->payWithPass($pass, $headers, [...$providerParams, 'reservation_id' => $reservation->id])
            ->assertCreated()
            ->json('data.id');
        $transaction = VoucherTransaction::findOrFail($id);

        $this->assertSame('0.00', $transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
    }
}
