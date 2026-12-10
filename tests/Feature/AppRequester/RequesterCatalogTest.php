<?php

namespace Tests\Feature\AppRequester;

use App\Models\Fund;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\MakesTestFunds;

class RequesterCatalogTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestFunds;

    /**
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

        $idsWithoutProviders = $this->fixtureIdsAcrossPages(
            fn (int $page) => $this->apiGetRequesterAppFunds($headers, ['has_providers' => 0, 'page' => $page]),
            $fixtureIds,
        );

        $this->assertSame([$withoutProvider->id], $idsWithoutProviders);
    }

    /**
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
