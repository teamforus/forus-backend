<?php

namespace Tests\Feature;

use App\Models\Identity;
use App\Models\Implementation;
use App\Models\Product;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\MakesProviderVoucherCheckout;
use Throwable;

class VouchersProviderMeAppTest extends TestCase
{
    use MakesProviderVoucherCheckout;

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherAmountVisibility(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
        $fund = $this->makeTestFund($organization);

        $fund->fund_config->update([
            'voucher_amount_visible' => false,
            'allow_physical_cards' => true,
        ]);

        $voucher = $this->makeTestVoucher($fund, $this->makeIdentity(), [
            'state' => Voucher::STATE_ACTIVE,
        ], amount: 100);

        $this->assertNotNull($voucher);

        $providerIdentity = $this->makeIdentity($this->makeUniqueEmail());
        $provider = $this->makeTestProviderOrganization($providerIdentity);
        $fundProvider = $this->makeTestFundProvider($provider, $fund);

        $this->assertNotNull($fundProvider);

        $card = $voucher->physical_cards()->create(['code' => $this->faker->unique()->numerify('############')]);
        $voucher->tokens()->update(['created_at' => $voucher->created_at->copy()->subDay()]);

        foreach ([$voucher->address, $voucher->address_with_confirmation, $card->code] as $scanCode) {
            $this
                ->apiMeAppVoucherAsProviderRequest($voucher, $providerIdentity, $scanCode)
                ->assertOk()
                ->assertJsonPath('data.address', $voucher->address)
                ->assertJsonPath('data.created_at', $voucher->created_at->toDateTimeString())
                ->assertJsonPath('data.amount_visible', false);
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testStandaloneProductVoucherCannotConsumeReservedStock(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $budgetVoucher,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($provider, attributes: ['total_amount' => 1]);
        $this->approveCheckoutOffer($fundProvider, $product);

        $issuedVoucher = $this->makeTestProductVoucher(
            $budgetVoucher->fund,
            $this->makeIdentity(),
            productId: $product->id,
        );

        $reservation = $budgetVoucher->reserveProduct($product);
        $payment = ['amount' => $product->price];

        $this
            ->makeProviderVoucherTransactionRequest($issuedVoucher, $provider, $payment, $employee->identity)
            ->assertForbidden();

        $this->assertFalse($issuedVoucher->transactions()->exists());
        $this->assertTrue($reservation->refresh()->isPending());

        $this->useNextPaymentIp();
        $this->makeProviderVoucherTransaction(
            $reservation->product_voucher,
            $provider,
            ['product_id' => $product->id],
            $employee->identity,
        );

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame(1, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOldProviderCannotRedeemAnExternalIssuedVoucherWithoutProductId(): void
    {
        $this->assertExternalIssuedVoucherRejected(fallback: false);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFallbackCannotRedeemAnExternalIssuedVoucherWithoutProductId(): void
    {
        if (Env::get('DISABLE_FALLBACK_TRANSACTIONS', false)) {
            $this->markTestSkipped('The old fallback transaction route is disabled.');
        }

        $this->assertExternalIssuedVoucherRejected(fallback: true);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testPaymentRechecksTheIssuedProductSourceAfterRequestAuthorization(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $budgetVoucher,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($provider, 25);
        $approval = $this->approveCheckoutOffer($fundProvider, $product);
        $issuedVoucher = $budgetVoucher->buyProductVoucher($product);

        Gate::after(function (Identity $identity, string $ability) use ($approval) {
            if ($ability === 'makeTransactionThrottle') {
                $approval->update(['payment_source' => 'external']);
            }
        });

        $payment = ['amount' => '25.00'];

        $this
            ->makeProviderVoucherTransactionRequest($issuedVoucher, $provider, $payment, $employee->identity)
            ->assertUnprocessable()
            ->assertJsonPath('message', __('validation.product_reservation.external_payment_not_supported'));

        $this->assertSame('external', $approval->refresh()->payment_source->value);
        $this->assertSame(['25.00', 0], $this->paymentState($issuedVoucher));
        $this->assertSame(0, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExternalProductVoucherIsExcludedFromScansAndParentChoices(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $budgetVoucher,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($provider, 25);
        $approval = $this->approveCheckoutOffer($fundProvider, $product);
        $issuedVoucher = $budgetVoucher->buyProductVoucher($product);

        $this->apiMeAppVoucherAsProviderRequest($issuedVoucher, $employee->identity)->assertOk();

        $approval
            ->replicate()
            ->forceFill(['payment_source' => 'external', 'created_at' => $approval->created_at])
            ->save();

        $this->apiMeAppVoucherAsProviderRequest($issuedVoucher, $employee->identity)->assertForbidden();

        $this
            ->apiMeAppVoucherProductVouchersAsProviderRequest($budgetVoucher, $provider, $employee->identity)
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        $this
            ->apiMeAppVoucherAsProviderRequest($budgetVoucher, $employee->identity)
            ->assertOk()
            ->assertJsonPath('data.allowed_organizations.0.id', $provider->id)
            ->assertJsonCount(0, 'data.allowed_product_organizations');

        $fundProvider->update(['allow_budget' => false]);

        $this->withHeaders(['Client-Type' => Implementation::ME_APP_IOS, 'Client-Version' => '1']);

        $this->apiMeAppVoucherAsProviderRequest($budgetVoucher, $employee->identity)->assertForbidden();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherFundedProductIsRedeemedAtItsIssuedAmount(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $budgetVoucher,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($provider, 25);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $issuedVoucher = $budgetVoucher->buyProductVoucher($product);

        $approval
            ->replicate()
            ->forceFill(['payment_source' => 'voucher', 'created_at' => $approval->created_at])
            ->save();

        $product->update(['price' => 30]);

        $this
            ->apiMeAppVoucherProductVouchersAsProviderRequest($budgetVoucher, $provider, $employee->identity)
            ->assertOk()
            ->assertJsonPath('data.0.address', $issuedVoucher->address);

        $transaction = $this->makeProviderVoucherTransaction(
            $issuedVoucher,
            $provider,
            ['amount' => '30.00'],
            $employee->identity,
        );

        $this->assertSame($issuedVoucher->id, $transaction->voucher_id);
        $this->assertSame('25.00', $transaction->product_price);
        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertSame('25.00', currency_format($transaction->amount));
        $this->assertSame(1, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOldProviderRejectsExternalProductSelectedForBudgetVoucher(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $budgetVoucher,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($provider, 25);
        $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);

        $payment = ['product_id' => $product->id];

        $this
            ->makeProviderVoucherTransactionRequest($budgetVoucher, $provider, $payment, $employee->identity)
            ->assertUnprocessable()
            ->assertJsonPath('message', __('validation.product_reservation.external_payment_not_supported'));

        $this->assertSame(['60.00', 0], $this->paymentState($budgetVoucher));
        $this->assertSame(0, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSavedExternalReservationStaysBlockedAfterApprovalChangesToVoucher(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $budgetVoucher,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($provider, 25);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['payment_source' => 'external']);
        $reservation = $budgetVoucher->reserveProduct($product, allowExternalPayment: true);
        $childVoucher = $reservation->product_voucher;

        $budgetBefore = $this->paymentState($budgetVoucher);
        $stockBefore = $product->fresh()->stock_amount;

        $approval->update(['payment_source' => 'voucher']);

        $payment = ['amount' => '25.00'];

        $this->apiMeAppVoucherAsProviderRequest($childVoucher, $employee->identity)->assertForbidden();

        $this
            ->apiMeAppVoucherProductVouchersAsProviderRequest($budgetVoucher, $provider, $employee->identity)
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this
            ->makeProviderVoucherTransactionRequest($childVoucher, $provider, $payment, $employee->identity)
            ->assertUnprocessable()
            ->assertJsonPath('message', __('validation.product_reservation.external_payment_not_supported'));

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertFalse($childVoucher->transactions()->exists());

        $this->assertSame($budgetBefore, $this->paymentState($budgetVoucher));
        $this->assertSame($stockBefore, $product->fresh()->stock_amount);
        $this->assertSame(0, $product->countSold());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSavedVoucherReservationStaysRedeemableAfterApprovalChangesToExternal(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $budgetVoucher,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($provider, 25);
        $approval = $this->approveCheckoutOffer($fundProvider, $product, ['limit_per_identity' => 2]);
        $reservation = $budgetVoucher->reserveProduct($product);
        $childVoucher = $reservation->product_voucher;
        $issuedVoucher = $budgetVoucher->buyProductVoucher($product);

        $approval->update(['payment_source' => 'external']);

        $this->apiMeAppVoucherAsProviderRequest($childVoucher, $employee->identity)->assertOk();
        $this->apiMeAppVoucherAsProviderRequest($issuedVoucher, $employee->identity)->assertForbidden();

        $this
            ->apiMeAppVoucherProductVouchersAsProviderRequest($budgetVoucher, $provider, $employee->identity)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.address', $childVoucher->address);

        $this
            ->apiMeAppVoucherAsProviderRequest($budgetVoucher, $employee->identity)
            ->assertOk()
            ->assertJsonPath('data.allowed_product_organizations.0.id', $provider->id);

        $transaction = $this->makeProviderVoucherTransaction(
            $childVoucher,
            $provider,
            ['product_id' => $product->id],
            $employee->identity,
        );

        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame($transaction->id, $reservation->voucher_transaction_id);

        $this->assertSame('voucher', $transaction->payment_source->value);
        $this->assertSame('25.00', currency_format($transaction->amount));
    }

    /**
     * @param bool $fallback
     * @throws Throwable
     * @return void
     */
    #[DataProvider('legacyTransactionRoutes')]
    public function testLegacyProviderRedeemsAnUnpricedWebshopDiscount(bool $fallback): void
    {
        if ($fallback && Env::get('DISABLE_FALLBACK_TRANSACTIONS', false)) {
            $this->markTestSkipped('The old fallback transaction route is disabled.');
        }

        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $voucher,
        ] = $this->makeVoucherCheckout();

        $fund = $fundProvider->fund;
        $sponsor = $fund->organization;
        $fund->fund_config->forceFill(['show_payment_source' => false])->save();

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE,
            'price_discount' => 20,
            'reservation_policy' => Product::RESERVATION_POLICY_REVIEW,
        ]);

        $offer = ['id' => $product->id, 'payment_type' => 'budget'];

        $this->apiUpdateFundProvider($sponsor, $fundProvider, ['enable_products' => [$offer]], $sponsor->identity);

        $approval = $product->getFundProviderProduct($fund);
        $before = $this->paymentState($voucher);

        $reservation = $this->apiMakeProductReservation([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ], $voucher->identity);

        $this->assertTrue($reservation->isPending());
        $this->assertSame('external', $reservation->payment_source->value);
        $this->assertSame($approval->id, $reservation->fund_provider_product_id);
        $this->assertSame('20.00', $reservation->price_discount);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [[...$offer, 'payment_source' => 'voucher']],
        ], $sponsor->identity);

        $this->assertSoftDeleted($approval);
        $this->assertSame('voucher', $product->getFundProviderProduct($fund)->payment_source->value);

        $child = $reservation->product_voucher;
        $this->withHeader('Client-Type', Implementation::ME_APP_IOS);

        $this->apiMeAppVoucherAsProviderRequest($child, $employee->identity)->assertOk();

        $this
            ->apiMeAppVoucherProductVouchersAsProviderRequest($voucher, $provider, $employee->identity)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.address', $child->address);

        $response = $this->makeProviderVoucherTransactionRequest(
            $child,
            $provider,
            ['product_id' => $product->id],
            $employee->identity,
            $fallback,
        );

        $response->assertSuccessful();

        $transaction = $child->transactions()->sole();

        $response->assertJsonPath('data.id', $transaction->id);
        $this->assertTrue($reservation->refresh()->isAccepted());
        $this->assertSame($transaction->id, $reservation->voucher_transaction_id);
        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertSame($provider->id, $transaction->organization_id);
        $this->assertSame($product->id, $transaction->product_id);
        $this->assertSame($approval->id, $transaction->fund_provider_product_id);
        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertSame('0.00', $transaction->amount);
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertNull($transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertNull($transaction->price_before_discount);
        $this->assertNull($transaction->price_after_discount);
        $this->assertNull($transaction->product_price);
        $this->assertSame($before, $this->paymentState($voucher));
    }

    /**
     * @return array
     */
    public static function legacyTransactionRoutes(): array
    {
        return [
            'provider' => [false],
            'fallback' => [true],
        ];
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testFreeProductPurchaseRecordsAZeroPrice(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $voucher,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($provider, 0, attributes: ['price_type' => Product::PRICE_TYPE_FREE]);
        $this->approveCheckoutOffer($fundProvider, $product);

        $transaction = $this->makeProviderVoucherTransaction(
            $voucher,
            $provider,
            ['product_id' => $product->id],
            $employee->identity,
        );

        $this->assertSame('0.00', $transaction->product_price);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testLegacyDirectDiscountRecordsNoVoucherDebit(): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $voucher,
        ] = $this->makeVoucherCheckout();

        $sponsor = $fundProvider->fund->organization;

        $product = $this->makeTestProduct($provider, 0, attributes: [
            'price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED,
            'price_discount' => 5,
        ]);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, ['allow_products' => true], $sponsor->identity);

        $balance = $voucher->amount_available;
        $this->withHeader('Client-Type', Implementation::ME_APP_IOS);

        $this
            ->apiMeAppVoucherProductsAsProviderRequest($voucher, $employee->identity)
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id);

        $transaction = $this->makeProviderVoucherTransaction(
            $voucher,
            $provider,
            ['product_id' => $product->id],
            $employee->identity,
        );

        $this->assertSame($voucher->id, $transaction->voucher_id);
        $this->assertSame($provider->id, $transaction->organization_id);
        $this->assertSame($product->id, $transaction->product_id);
        $this->assertSame($employee->id, $transaction->employee_id);
        $this->assertNull($transaction->fund_provider_product_id);
        $this->assertSame(VoucherTransaction::STATE_SUCCESS, $transaction->state);
        $this->assertSame('external', $transaction->payment_source->value);
        $this->assertSame('0.00', $transaction->amount);
        $this->assertSame('0.00', $transaction->amount_voucher);
        $this->assertNull($transaction->amount_external);
        $this->assertNull($transaction->amount_external_payment_method);
        $this->assertNull($transaction->price_before_discount);
        $this->assertNull($transaction->price_after_discount);
        $this->assertNull($transaction->product_price);
        $this->assertSame([$balance, 1], $this->paymentState($voucher));
        $this->assertFalse($voucher->product_reservations()->exists());
        $this->assertFalse($voucher->product_vouchers()->exists());
    }

    /**
     * @param array $attributes
     * @param array $approval
     * @param string $expectedSource
     * @throws Throwable
     * @return void
     */
    #[DataProvider('offersRequiringPricedCheckout')]
    public function testLegacyProviderCannotChargeAnOfferRequiringCheckoutPrice(
        array $attributes,
        array $approval,
        string $expectedSource,
    ): void {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
            'voucher' => $voucher,
        ] = $this->makeVoucherCheckout();

        $sponsor = $fundProvider->fund->organization;
        $provider->forceFill(['reservations_auto_accept' => true])->save();
        $regular = $this->makeTestProduct($provider);

        $product = $this->apiMakeProduct($provider, [
            ...$attributes,
            'reservation_enabled' => true,
            'reservation_policy' => Product::RESERVATION_POLICY_GLOBAL,
            'qr_enabled' => true,
        ], $provider->identity);

        $this->apiUpdateFundProvider($sponsor, $fundProvider, [
            'enable_products' => [
                ['id' => $regular->id, 'payment_type' => 'budget'],
                ['id' => $product->id, 'limit_per_identity' => 2, ...$approval],
            ],
        ], $sponsor->identity);

        $before = $this->paymentState($voucher);
        $payment = ['product_id' => $product->id];
        $error = __('validation.product_reservation.external_payment_not_supported');
        $this->withHeader('Client-Type', Implementation::ME_APP_IOS);

        $this
            ->apiMeAppVoucherProductsAsProviderRequest($voucher, $employee->identity)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $regular->id);

        $this
            ->makeProviderVoucherTransactionRequest($voucher, $provider, $payment, $employee->identity)
            ->assertUnprocessable()
            ->assertJsonPath('message', $error);

        $this->assertSame($before, $this->paymentState($voucher));
        $this->assertSame(0, $product->countSold());
        $this->assertFalse($voucher->product_reservations()->exists());

        $this->withHeader('Client-Type', Implementation::FRONTEND_WEBSHOP);

        $reservation = $this->apiMakeProductReservation([
            'voucher_id' => $voucher->id,
            'product_id' => $product->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ], $voucher->identity);

        $this->assertTrue($reservation->isPending());
        $this->assertTrue($reservation->requiresAppCheckout());
        $this->assertSame($attributes['price_type'], $reservation->price_type);
        $this->assertSame($expectedSource, $reservation->payment_source->value);
        $this->assertSame(1, $product->countReserved());
        $this->assertSame($before, $this->paymentState($voucher));

        $child = $reservation->product_voucher;
        $stock = $product->fresh()->stock_amount;

        $this->assertSame(['0.00', 0], $this->paymentState($child));
        $this->withHeader('Client-Type', Implementation::ME_APP_IOS);

        $this->apiMeAppVoucherAsProviderRequest($child, $employee->identity)->assertForbidden();

        $this
            ->apiMeAppVoucherProductVouchersAsProviderRequest($voucher, $provider, $employee->identity)
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->useNextPaymentIp();

        $this
            ->makeProviderVoucherTransactionRequest($child, $provider, $payment, $employee->identity)
            ->assertUnprocessable()
            ->assertJsonPath('message', $error);

        $this->assertTrue($reservation->refresh()->isPending());
        $this->assertNull($reservation->voucher_transaction_id);
        $this->assertNull($reservation->extra_payment);
        $this->assertSame(['0.00', 0], $this->paymentState($child));
        $this->assertSame($before, $this->paymentState($voucher));
        $this->assertSame(1, $product->countReserved());
        $this->assertSame(0, $product->countSold());
        $this->assertSame($stock, $product->fresh()->stock_amount);
    }

    /**
     * @return array
     */
    public static function offersRequiringPricedCheckout(): array
    {
        return [
            'voucher-funded fixed discount' => [
                ['price_type' => Product::PRICE_TYPE_DISCOUNT_FIXED, 'price_discount' => 5],
                ['payment_type' => 'budget', 'payment_source' => 'voucher'],
                'voucher',
            ],
            'external percentage discount with sponsor contribution' => [
                ['price_type' => Product::PRICE_TYPE_DISCOUNT_PERCENTAGE, 'price_discount' => 20],
                ['payment_type' => 'subsidy', 'amount' => 5, 'payment_source' => 'external'],
                'external',
            ],
            'informational offer with default source' => [
                ['price_type' => Product::PRICE_TYPE_INFORMATIONAL, 'unlimited_stock' => true],
                ['payment_type' => 'budget'],
                'external',
            ],
        ];
    }

    /**
     * @param bool $fallback
     * @throws Throwable
     * @return void
     */
    private function assertExternalIssuedVoucherRejected(bool $fallback): void
    {
        [
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'employee' => $employee,
        ] = $this->makeVoucherCheckout();

        $product = $this->makeTestProduct($provider, 25);
        $approval = $this->approveCheckoutOffer($fundProvider, $product);

        $issuedVoucher = $this->makeTestProductVoucher(
            $fundProvider->fund,
            $this->makeIdentity(),
            productId: $product->id,
        );

        $approval->update(['payment_source' => 'external']);

        $payment = ['amount' => '25.00', 'note' => "Issued voucher $issuedVoucher->id"];
        $this->withHeader('Client-Type', Implementation::ME_APP_IOS);

        $this
            ->makeProviderVoucherTransactionRequest($issuedVoucher, $provider, $payment, $employee->identity, $fallback)
            ->assertUnprocessable()
            ->assertJsonPath('message', __('validation.product_reservation.external_payment_not_supported'));

        $this->assertSame(['25.00', 0], $this->paymentState($issuedVoucher));
        $this->assertSame(0, $product->countSold());
        $this->assertDatabaseMissing('notes', ['description' => $payment['note']]);
    }
}
