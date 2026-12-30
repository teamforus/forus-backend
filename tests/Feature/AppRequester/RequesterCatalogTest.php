<?php

namespace Tests\Feature\AppRequester;

use App\Models\Fund;
use App\Modules\VoucherPass\Models\VoucherPass;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\MakesTestVouchers;
use Throwable;

class RequesterCatalogTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestVoucherPasses;
    use MakesTestVouchers;

    /**
     * @throws Throwable
     * @return void
     */
    public function testFundsPickerDefaultsToActiveFundsWithApprovedProviders(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $withProvider = $this->makeTestFund($sponsor);
        $withoutProvider = $this->makeTestFund($sponsor);
        $paused = $this->makeTestFund($sponsor);

        $this->makeTestFundProvider($provider, $withProvider);
        $this->makeTestFundProvider($provider, $paused);
        $paused->update(['state' => Fund::STATE_PAUSED]);

        $headers = $this->makeRequesterAppHeaders();
        $fixtureIds = [$withProvider->id, $withoutProvider->id, $paused->id];

        $defaultIds = $this->fixtureIdsAcrossPages(
            fn (int $page) => $this->apiGetRequesterAppFunds($headers, ['page' => $page]),
            $fixtureIds,
        );

        $this->assertSame([$withProvider->id], $defaultIds);

        $unfilteredIds = $this->fixtureIdsAcrossPages(
            fn (int $page) => $this->apiGetRequesterAppFunds($headers, ['in_wallet' => 0, 'page' => $page]),
            $fixtureIds,
        );

        $this->assertSame($defaultIds, $unfilteredIds);

        $idsWithoutProviders = $this->fixtureIdsAcrossPages(
            fn (int $page) => $this->apiGetRequesterAppFunds($headers, ['has_providers' => 0, 'page' => $page]),
            $fixtureIds,
        );

        $this->assertSame([$withoutProvider->id], $idsWithoutProviders);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testWalletFilterReturnsNoFundsForGuestsOrAnEmptyWallet(): void
    {
        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $this->makeTestFundProvider($this->makeTestProviderOrganization($this->makeIdentity()), $fund);
        $this->makeTestVoucher($fund, amount: 100);

        $filters = ['in_wallet' => 1];
        $this->apiGetWebshopFundsRequest($filters)->assertOk()->assertJsonCount(0, 'data');

        foreach ([false, $this->makeIdentity()] as $viewer) {
            $this
                ->apiGetRequesterAppFunds($this->makeRequesterAppHeaders($viewer), $filters)
                ->assertOk()
                ->assertJsonPath('meta.total', 0);
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testWalletFilterRequiresTheSharedPassOwnersVoucherAndRespectsOverrides(): void
    {
        [
            'organization' => $sponsor,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $target,
            'sharedPass' => $pass,
        ] = $this->makeRequesterPassFixture();

        $override = $this->makeTestFund($sponsor);
        $otherOwner = $this->makeIdentity();
        $otherPass = $this->makeTestVoucherPass($sponsor, $otherOwner, $target);

        $otherPass->explicit_funds()->attach($override);
        $this->makeTestVoucher($fund, $otherOwner);
        $this->makeTestVoucher($override, $owner);

        $headers = $this->makeRequesterAppHeaders($target);
        $filters = ['in_wallet' => 1, 'has_providers' => 0];

        $this->apiGetRequesterAppFunds($headers, $filters)->assertOk()->assertJsonPath('meta.total', 0);
        $this->makeTestVoucher($fund, $owner);
        $this->apiGetRequesterAppFunds($headers, $filters)->assertOk()->assertJsonPath('data.0.id', $fund->id);

        $this
            ->apiGetWebshopFundsRequest($filters, $this->makeWebshopHeaders($target, $fund))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $fund->id);

        $foreignFund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));

        $this->makeTestVoucher($foreignFund, $owner);
        $pass->explicit_funds()->attach([$override->id, $foreignFund->id]);

        $this
            ->apiGetRequesterAppFunds($headers, $filters)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $override->id);

        $pass->update(['state' => VoucherPass::STATE_DEACTIVATED]);
        $this->apiGetRequesterAppFunds($headers, $filters)->assertOk()->assertJsonPath('meta.total', 0);

        $pass->forceFill(['state' => VoucherPass::STATE_ACTIVE, 'deactivated_by_owner' => true])->save();
        $this->apiGetRequesterAppFunds($headers, $filters)->assertOk()->assertJsonPath('meta.total', 0);

        $this->makeTestVoucher($override, $target, amount: 0);
        $this->apiGetRequesterAppFunds($headers, $filters)->assertOk()->assertJsonPath('data.0.id', $override->id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testWalletFundsAreDistinctBeforePaginationAndScopedToTheWebshop(): void
    {
        [
            'organization' => $sponsor,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $target,
        ] = $this->makeRequesterPassFixture();

        $outside = $this->makeTestFund($sponsor, implementation: $this->makeTestImplementation($sponsor));
        $expired = $this->makeTestFund($sponsor);

        $fund->forceFill(['created_at' => now()->subDay()])->save();

        $this->makeTestVoucher($fund, $owner);
        $this->makeTestVoucher($fund, $target, amount: 0);
        $this->makeTestVoucher($outside, $target);
        $this->makeTestVoucher($expired, $target, ['expire_at' => today()->subDay()]);

        $filters = ['in_wallet' => 1, 'has_providers' => 0, 'per_page' => 1];
        $headers = $this->makeRequesterAppHeaders($target);

        $ids = $this->fixtureIdsAcrossPages(
            fn (int $page) => $this
                ->apiGetRequesterAppFunds($headers, [...$filters, 'page' => $page])
                ->assertJsonPath('meta.total', 2),
            [$fund->id, $outside->id, $expired->id],
        );

        $this->assertSame([$fund->id, $outside->id], $ids);

        $this
            ->apiGetWebshopFundsRequest($filters, $this->makeWebshopHeaders($target, $fund))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $fund->id);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function testReservationVoucherAloneDoesNotQualifyAFundForTheWalletFilter(): void
    {
        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $product = $this->makeTestProduct($this->makeTestProviderOrganization($this->makeIdentity()));

        $this->addProductToFund($fund, $product, false);

        $owner = $this->makeIdentity();
        $voucher = $this->makeTestVoucher($fund, $owner);
        $reservation = $voucher->reserveProduct($product);

        $this->assertNotNull($reservation->product_voucher);

        $headers = $this->makeRequesterAppHeaders($owner);
        $filters = ['in_wallet' => 1];

        $this->apiGetRequesterAppFunds($headers, $filters)->assertOk()->assertJsonPath('data.0.id', $fund->id);

        $voucher->update(['expire_at' => today()->subDay()]);
        $this->apiGetRequesterAppFunds($headers, $filters)->assertOk()->assertJsonPath('meta.total', 0);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testProviderPickerRequiresAVisibleEligibleProduct(): void
    {
        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $prefix = Str::random(12);
        $visible = $this->makeTestProviderOrganization($this->makeIdentity(), ['name' => "$prefix visible"]);
        $hidden = $this->makeTestProviderOrganization($this->makeIdentity(), ['name' => "$prefix hidden"]);

        $this->addProductToFund($fund, $this->makeTestProduct($visible), false);

        $hiddenProduct = $this->makeTestProduct($hidden, attributes: ['show_on_webshop' => false]);

        $this->addProductToFund($fund, $hiddenProduct, false);

        $response = $this->apiGetRequesterAppProviders($this->makeRequesterAppHeaders(), ['q' => $prefix])->assertOk();

        $this->assertSame([$visible->id], $response->collect('data')->pluck('id')->all());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testUsedCategoryPickerReturnsTheRootOfAnEligibleProduct(): void
    {
        $root = $this->makeProductCategory();
        $child = $this->makeProductCategory($root->id);
        $unused = $this->makeProductCategory();
        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->makeTestProduct($provider, product_category_id: $child->id);

        $this->addProductToFund($fund, $product, false);

        $headers = $this->makeRequesterAppHeaders();

        $ids = $this->fixtureIdsAcrossPages(
            fn (int $page) => $this->apiGetRequesterAppCategories($headers, ['used' => 1, 'page' => $page]),
            [$root->id, $child->id, $unused->id],
        );

        $this->assertSame([$root->id], $ids);
    }

    /**
     * @param callable $requestPage
     * @param int[] $fixtureIds
     * @return int[]
     */
    private function fixtureIdsAcrossPages(callable $requestPage, array $fixtureIds): array
    {
        $ids = collect();
        $page = 1;

        do {
            $response = $requestPage($page)->assertOk();

            $ids = $ids->concat($response->collect('data')->pluck('id')->intersect($fixtureIds));
        } while (++$page <= $response->json('meta.last_page'));

        return $ids->all();
    }
}
