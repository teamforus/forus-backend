<?php

namespace Tests\Feature\AppProvider;

use App\Models\Fund;
use App\Modules\VoucherPass\Models\VoucherPass;
use Tests\TestCase;
use Tests\Traits\MakesProviderPassCheckout;
use Throwable;

class ProviderPassCheckoutTest extends TestCase
{
    use MakesProviderPassCheckout;

    /**
     * @throws Throwable
     * @return void
     */
    public function testScanRequiresPermissionForTheSelectedProvider(): void
    {
        ['pass' => $pass, 'provider' => $provider] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $other = $this->makeTestProviderOrganization($this->makeIdentity());

        $this
            ->apiGetProviderPassScan($pass, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.id', $pass->id);

        $this->apiGetProviderPassScan($pass, $headers, ['organization_id' => $other->id])->assertNotFound();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDeactivatedPassCannotBeChargedAfterScan(): void
    {
        ['pass' => $pass, 'provider' => $provider, 'voucher' => $voucher] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $this
            ->apiGetProviderPassScan($pass, $headers, $providerParams)
            ->assertOk()
            ->assertJsonPath('data.can_charge_amount', true);

        $pass->update(['state' => VoucherPass::STATE_DEACTIVATED]);

        $this
            ->payWithPass($pass, $headers, [
                ...$providerParams,
                'amount' => '10.00',
                'voucher_id' => $voucher->id,
                'product_category_id' => $this->makeProductCategory()->id,
            ])
            ->assertForbidden()
            ->assertJsonPath('error', 'pass_inactive')
            ->assertJsonPath('message', __('vouchers.checkout.pass_inactive'));

        $this->assertSame(0, $voucher->transactions()->count());
        $this->assertSame('60.00', $voucher->fresh()->amount_available);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testScanSummaryMatchesTheCheckoutLists(): void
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

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product);
        $this->makeTestVoucher($fund, $owner, amount: 60);
        $voucher->reserveProduct($product);

        $summary = $this->apiGetProviderPassScan($pass, $headers, $providerParams)->assertOk();
        $budget = $this->apiGetProviderPassBudgetVouchers($pass, $headers, $providerParams)->assertOk();
        $reservations = $this->apiGetProviderPassReservations($pass, $headers, $providerParams)->assertOk();
        $products = $this->apiGetProviderPassProducts($pass, $headers, $providerParams)->assertOk();

        $this->assertSame(1, $reservations->json('meta.total'));
        $this->assertSame(1, $products->json('meta.total'));

        $summary
            ->assertJsonPath('data.can_charge_amount', $budget->json('meta.total') > 0)
            ->assertJsonPath('data.redeemable_reservations_count', $reservations->json('meta.total'))
            ->assertJsonPath('data.purchasable_products_count', $products->json('meta.total'));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testListsOnlyChargeableBudgetVouchersForThePassAndProvider(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'voucher' => $voucher,
            'fund' => $fund,
            'owner' => $owner,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $this->makeTestVoucher($fund, $pass->target_identity, amount: 60);
        $this->makeTestVoucher($fund, $owner, amount: 0);

        $outside = $this->makeTestFund($fund->organization);

        $this->makeTestFundProvider($provider, $outside);
        $this->makeTestVoucher($outside, $owner, amount: 60);

        $restricted = $this->makeCoveredFund($pass, $fund);

        $this->makeTestFundProvider($provider, $restricted)->update(['allow_budget' => false]);
        $this->makeTestVoucher($restricted, $owner, amount: 60);

        $product = $this->makeTestProduct($provider);

        $this->makeTestProductVoucher($fund, $owner, productId: $product->id);

        $response = $this->apiGetProviderPassBudgetVouchers($pass, $headers, $providerParams);

        $this->assertListIds($response, [$voucher->id]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testListsEachPurchasableProductOnceForThePassAndProvider(): void
    {
        [
            'pass' => $pass,
            'provider' => $provider,
            'fundProvider' => $fundProvider,
            'fund' => $fund,
            'owner' => $owner,
        ] = $this->makePassCheckout();

        $headers = $this->makeProviderAppHeaders($provider->identity);
        $providerParams = ['organization_id' => $provider->id];

        $shared = $this->makeTestProduct($provider);
        $issued = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $shared);

        $issuedFund = $this->makeCoveredFund($pass, $fund);

        $this->addProductToFund($issuedFund, $issued, false);
        $this->makeTestVoucher($fund, $owner, amount: 60);
        $this->makeTestProductVoucher($issuedFund, $owner, productId: $issued->id);

        $outside = $this->makeTestFund($fund->organization);

        $this->addProductToFund($outside, $this->makeTestProduct($provider), false);
        $this->makeTestVoucher($outside, $owner);

        $other = $this->makeTestProviderOrganization($this->makeIdentity());

        $this->addProductToFund($fund, $this->makeTestProduct($other), false);

        $response = $this->apiGetProviderPassProducts($pass, $headers, $providerParams);

        $this->assertListIds($response, [$shared->id, $issued->id]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductVoucherChoicesMatchTheSelectedOfferAndQuoteEachVoucherSeparately(): void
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

        $product = $this->makeTestProduct($provider, 50);

        $this->approveCheckoutOffer($fundProvider, $product);

        $short = $this->makeTestVoucher($fund, $owner, amount: 40);
        $outside = $this->makeTestFund($fund->organization);

        $this->addProductToFund($outside, $product, false);
        $this->makeTestVoucher($outside, $owner, amount: 60);

        $otherFund = $this->makeCoveredFund($pass, $fund);

        $this->addProductToFund($otherFund, $this->makeTestProduct($provider), false);
        $this->makeTestVoucher($otherFund, $owner, amount: 60);

        $response = $this->apiGetProviderPassProductVoucherChoices($pass, $headers, $providerParams, $product);

        $this->assertListIds($response, [$voucher->id, $short->id]);

        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertSame('50.00', $rows[$voucher->id]['amount_voucher']);
        $this->assertSame('0.00', $rows[$voucher->id]['amount_extra']);
        $this->assertSame('40.00', $rows[$short->id]['amount_voucher']);
        $this->assertSame('10.00', $rows[$short->id]['amount_extra']);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testListsOnlyRedeemableReservationsForThePassAndProvider(): void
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

        $product = $this->makeTestProduct($provider);

        $this->approveCheckoutOffer($fundProvider, $product);

        $pending = $voucher->reserveProduct($product);

        $this->makeTestVoucher($fund, $pass->target_identity, amount: 60)->reserveProduct($product);

        $outside = $this->makeTestFund($fund->organization);
        $outsideOffer = $this->makeTestProduct($provider);

        $this->addProductToFund($outside, $outsideOffer, false);
        $this->makeTestVoucher($outside, $owner, amount: 60)->reserveProduct($outsideOffer);

        $otherProduct = $this->makeTestProduct($this->makeTestProviderOrganization($this->makeIdentity()));

        $this->addProductToFund($fund, $otherProduct, false);

        $voucher->reserveProduct($otherProduct);
        $voucher->reserveProduct($product)->acceptProvider();

        $response = $this->apiGetProviderPassReservations($pass, $headers, $providerParams);

        $this->assertListIds($response, [$pending->id]);

        $response
            ->assertJsonPath('data.0.product_id', $product->id)
            ->assertJsonPath('data.0.expire_at', $pending->expire_at->toDateString())
            ->assertJsonPath('data.0.expire_at_locale', format_date_locale($pending->expire_at));
    }

    /**
     * @param VoucherPass $pass
     * @param Fund $fund
     * @throws Throwable
     * @return Fund
     */
    private function makeCoveredFund(VoucherPass $pass, Fund $fund): Fund
    {
        $coveredFund = $this->makeTestFund($fund->organization);
        $pass->type()->firstOrFail()->funds()->attach($coveredFund->id);

        return $coveredFund;
    }
}
