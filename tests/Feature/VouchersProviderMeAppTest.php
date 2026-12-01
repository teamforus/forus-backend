<?php

namespace Tests\Feature;

use App\Models\Voucher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;
use Tests\Traits\MakesTestFundProviders;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\MakesTestProducts;
use Tests\Traits\MakesTestVouchers;
use Throwable;

class VouchersProviderMeAppTest extends TestCase
{
    use WithFaker;
    use MakesTestFunds;
    use MakesTestVouchers;
    use MakesTestProducts;
    use DatabaseTransactions;
    use MakesTestOrganizations;
    use MakesTestFundProviders;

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
}
