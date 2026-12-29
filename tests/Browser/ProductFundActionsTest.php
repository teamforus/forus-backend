<?php

namespace Tests\Browser;

use App\Models\Fund;
use App\Models\FundRequest;
use App\Models\Implementation;
use App\Models\Organization;
use Illuminate\Foundation\Testing\WithFaker;
use Laravel\Dusk\Browser;
use Tests\Browser\Traits\HasFrontendActions;
use Tests\Browser\Traits\HasProductReservationActions;
use Tests\DuskTestCase;
use Tests\Traits\MakesTestFundRequests;
use Tests\Traits\MakesTestFunds;
use Throwable;

class ProductFundActionsTest extends DuskTestCase
{
    use WithFaker;
    use MakesTestFunds;
    use HasFrontendActions;
    use HasProductReservationActions;
    use MakesTestFundRequests;

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductFundActionsAndReservationAvailability(): void
    {
        $implementation = Implementation::byKey('nijmegen');
        $fundConfigs = $this->getVoucherFundSettings();
        $payoutConfigs = $this->getPayoutFundSettings();

        $fund = $this->createFund($implementation->organization, $fundConfigs);
        $fund2 = $this->createFund($implementation->organization, $fundConfigs);
        $payout = $this->createFund($implementation->organization, $payoutConfigs);

        try {
            $requester = $this->makeIdentity($this->makeUniqueEmail());
            $product = $this->makeTestProviderWithProducts(1)[0];
            $this->addProductToFund($fund, $product, false);

            $this->browse(function (Browser $browser) use (
                $implementation,
                $requester,
                $product,
                $fund,
                $fund2,
                $payout,
            ) {
                // guest without vouchers
                $this->visitReservationProduct($browser, $implementation, $product);

                $browser
                    ->waitFor('@showApplicableFunds')
                    ->assertVisible('@productLogin')
                    ->assertMissing('@reserveProduct');

                $this->assertFundsScroll($browser, '@showApplicableFunds');

                // authenticated requester without vouchers
                $this->loginIdentity($browser, $requester);
                $this->assertIdentityAuthenticatedOnWebshop($browser, $requester);
                $this->assertFundActions($browser, $fund, ['fundRequest']);

                $browser
                    ->waitFor('@showApplicableFunds')
                    ->assertMissing('@productLogin')
                    ->assertMissing('@reserveProduct');

                // pending fund application
                $records = $this->getVoucherFundSettings()['requester_records'];
                $request = $this->setCriteriaAndMakeFundRequest($requester, $fund, $records);

                $browser->refresh();
                $this->assertFundActions($browser, $fund, ['fundRequests']);

                // approved application with an available voucher
                $this->approveFundRequest($request);
                $browser->refresh();
                $this->assertFundActions($browser, $fund, ['walletButton']);
                $browser->waitFor('@reserveProduct')->assertMissing('@showApplicableFunds');
                $this->assertFundsScroll($browser, '@seeAllFundOptions');

                // second fund available for activation
                $this->addProductToFund($fund2, $product, false);
                $browser->refresh();
                $this->assertFundActions($browser, $fund2, ['fundActivate']);

                // approved payout fund
                $records = $this->getPayoutFundSettings()['requester_records'];
                $this->approveFundRequest($this->setCriteriaAndMakeFundRequest($requester, $payout, $records));

                $this->addProductToFund($payout, $product, false);
                $browser->refresh();
                $this->assertFundActions($browser, $payout, ['walletButton']);

                // only regular vouchers are available for reservations
                $this->openReservationModal($browser);
                $voucher = $fund->vouchers()->where('identity_id', $requester->id)->sole();
                $payoutVoucher = $payout->vouchers()->where('identity_id', $requester->id)->sole();

                $browser
                    ->waitFor("@reservationVoucher$voucher->id")
                    ->assertMissing("@reservationVoucher$payoutVoucher->id")
                    ->click('@closeModalButton')
                    ->waitUntilMissing('@modalProductReserve');

                // sold-out product
                $product->update(['total_amount' => 0]);
                $product->updateSoldOutState();

                $browser->refresh();
                $this->assertFundActions($browser, $fund, ['walletButton']);

                $browser
                    ->waitFor('@showApplicableFunds')
                    ->assertMissing('@reserveProduct')
                    ->assertMissing('@seeAllFundOptions');

                // fund with an external application link
                $fund->update([
                    'external_link_text' => $this->faker->word(),
                    'external_link_url' => 'https://example.org/apply',
                ]);

                $browser->refresh();
                $this->assertFundActions($browser, $fund, ['walletButton', 'externalLink']);

                $browser
                    ->assertSeeIn("@listFundsRow$fund->id @externalLink", $fund->external_link_text)
                    ->assertAttribute("@listFundsRow$fund->id @externalLink", 'href', $fund->external_link_url);

                $this->logout($browser);
            });
        } finally {
            $this->deleteFund($fund);
            $this->deleteFund($fund2);
            $this->deleteFund($payout);
        }
    }

    /**
     * @param Organization $organization
     * @param array $settings
     * @throws Throwable
     * @return Fund
     */
    protected function createFund(Organization $organization, array $settings): Fund
    {
        return $this
            ->makeTestFund($organization, [], $settings['fund_config'])
            ->syncCriteria($settings['fund_criteria'] ?? [])
            ->refresh();
    }

    /**
     * @return array
     */
    protected function getPayoutFundSettings(): array
    {
        return [
            'fund_config' => [
                'outcome_type' => 'payout',
                'iban_record_key' => 'iban',
                'iban_name_record_key' => 'iban_name',
            ],
            'fund_criteria' => [[
                'record_type_key' => 'children_nth',
                'operator' => '>',
                'value' => 2,
                'show_attachment' => false,
            ], [
                'record_type_key' => 'iban',
                'operator' => '*',
                'value' => '',
                'show_attachment' => false,
            ], [
                'record_type_key' => 'iban_name',
                'operator' => '*',
                'value' => '',
                'show_attachment' => false,
            ]],
            'requester_records' => [
                'iban' => $this->faker->iban(),
                'iban_name' => $this->makeIbanName(),
                'children_nth' => 3,
            ],
        ];
    }

    /**
     * @return array
     */
    protected function getVoucherFundSettings(): array
    {
        return [
            'fund_config' => [
                'outcome_type' => 'voucher',
            ],
            'fund_criteria' => [[
                'record_type_key' => 'children_nth',
                'operator' => '>',
                'value' => 2,
                'show_attachment' => false,
            ]],
            'requester_records' => [
                'children_nth' => 3,
            ],
        ];
    }

    /**
     * @param Browser $browser
     * @param Fund $fund
     * @param array $expected
     * @throws Throwable
     * @return void
     */
    private function assertFundActions(Browser $browser, Fund $fund, array $expected): void
    {
        $row = "@listFundsRow$fund->id";
        $browser->waitFor("$row @fundActionsReady")->assertMissing("$row @reserveProduct");

        foreach (['fundRequest', 'fundRequests', 'fundActivate', 'walletButton', 'externalLink'] as $action) {
            if (in_array($action, $expected, true)) {
                $browser->assertVisible("$row @$action");
            } else {
                $browser->assertMissing("$row @$action");
            }
        }

        if (in_array('walletButton', $expected, true)) {
            $browser->assertAttributeContains("$row @walletButton", 'href', '/tegoeden');
        }
    }

    /**
     * @param Browser $browser
     * @param string $action
     * @throws Throwable
     * @return void
     */
    private function assertFundsScroll(Browser $browser, string $action): void
    {
        $browser->waitFor($action)->click($action);
        $browser->waitFor('@productFunds');

        $browser->waitUntil(
            "document.querySelector('[data-dusk=productFunds]').getBoundingClientRect().top < innerHeight",
        );

        $browser->assertMissing('@modalProductReserve');
    }

    /**
     * @param FundRequest $fundRequest
     * @throws Throwable
     * @return void
     */
    private function approveFundRequest(FundRequest $fundRequest): void
    {
        $employee = $fundRequest->fund->organization->employees[0];
        $this->assertNotNull($employee);

        $fundRequest->assignEmployee($employee);
        $fundRequest->refresh();

        $fundRequest->approve();
        $fundRequest->refresh();
    }
}
