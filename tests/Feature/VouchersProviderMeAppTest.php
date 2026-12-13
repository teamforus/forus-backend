<?php

namespace Tests\Feature;

use App\Models\Identity;
use App\Models\Implementation;
use App\Models\Voucher;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Gate;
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
