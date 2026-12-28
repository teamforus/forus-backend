<?php

namespace Tests\Feature\AppRequester;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestFunds;
use Throwable;

class RequesterProductTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestFunds;

    /**
     * @throws Throwable
     * @return void
     */
    public function testListAndDetailsShowTheRequesterPriceAndPaymentSourceForEachFund(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $voucherFund = $this->makeTestFund($sponsor);
        $externalFund = $this->makeTestFund($sponsor, fundConfigsData: ['show_payment_source' => true]);
        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->makeTestProduct($provider, 100, attributes: ['expire_at' => today()->addMonth()]);

        $this->addProductToFund($voucherFund, $product, false);
        $this->addProductToFund($externalFund, $product, false);

        $product->getFundProviderProduct($voucherFund)->update(['limit_per_identity_unlimited' => true]);

        $product->getFundProviderProduct($externalFund)->update([
            'payment_type' => 'subsidy',
            'amount' => 30,
            'payment_source' => 'external',
            'limit_per_identity' => 0,
            'limit_per_identity_unlimited' => false,
        ]);

        $headers = $this->makeRequesterAppHeaders();

        $list = $this->apiGetRequesterAppProducts($headers, ['organization_id' => $provider->id])->assertOk();
        $details = $this->apiGetRequesterAppProduct($product, $headers)->assertOk();

        foreach ([$list->collect('data')->sole(), $details->json('data')] as $row) {
            $this->assertSame($product->id, $row['id']);
            $this->assertSame(currency_format_locale(70), $row['user_price']['value']);

            $funds = collect($row['funds'])->keyBy('id');

            $this->assertNull($funds[$voucherFund->id]['limit']);
            $this->assertSame(0, $funds[$externalFund->id]['limit']);
            $this->assertSame($product->expire_at->toDateString(), $funds[$externalFund->id]['expire_at']);
            $this->assertSame(currency_format_locale(100), $funds[$voucherFund->id]['user_price']['value']);
            $this->assertSame('voucher', $funds[$voucherFund->id]['payment_source']);
            $this->assertSame(currency_format_locale(70), $funds[$externalFund->id]['user_price']['value']);
            $this->assertSame('external', $funds[$externalFund->id]['payment_source']);
            $this->assertTrue($funds[$externalFund->id]['external_payment_required']);
            $this->assertArrayNotHasKey('amount_sponsor', $funds[$externalFund->id]);
            $this->assertArrayNotHasKey('amount_sponsor_locale', $funds[$externalFund->id]);
        }

        $externalFund->fund_config->forceFill(['show_payment_source' => false])->save();

        $details = $this->apiGetRequesterAppProduct($product, $headers)->assertOk();
        $funds = $details->collect('data.funds')->keyBy('id');

        $this->assertTrue($funds[$voucherFund->id]['feature_reservations_enabled']);
        $this->assertSame('external', $funds[$externalFund->id]['payment_source']);
        $this->assertFalse($funds[$externalFund->id]['external_payment_required']);
        $this->assertFalse($funds[$externalFund->id]['feature_scanning_enabled']);
        $this->assertFalse($funds[$externalFund->id]['feature_reservations_enabled']);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRemovingABookmarkOnlyChangesTheCurrentRequestersProducts(): void
    {
        $fund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $provider = $this->makeTestProviderOrganization($this->makeIdentity());
        $product = $this->makeTestProduct($provider);
        $this->addProductToFund($fund, $product, false);
        $headers = $this->makeRequesterAppHeaders($this->makeIdentity());
        $otherHeaders = $this->makeRequesterAppHeaders($this->makeIdentity());

        $this->apiBookmarkRequesterAppProduct($product, $headers)->assertOk()->assertJsonPath('data.bookmarked', true);
        $this
            ->apiBookmarkRequesterAppProduct($product, $otherHeaders)
            ->assertOk()
            ->assertJsonPath('data.bookmarked', true);

        $this->apiRemoveRequesterAppBookmark($product, $headers)->assertOk()->assertJsonPath('data.bookmarked', false);

        $this->apiGetRequesterAppProduct($product, $headers)->assertOk()->assertJsonPath('data.bookmarked', false);
        $bookmarks = $this->apiGetRequesterAppProducts($headers, ['bookmarked' => 1])->assertOk();
        $this->assertSame([], $bookmarks->collect('data')->pluck('id')->all());

        $this->apiGetRequesterAppProduct($product, $otherHeaders)->assertOk()->assertJsonPath('data.bookmarked', true);
        $otherBookmarks = $this->apiGetRequesterAppProducts($otherHeaders, ['bookmarked' => 1])->assertOk();
        $this->assertSame([$product->id], $otherBookmarks->collect('data')->pluck('id')->all());
    }
}
