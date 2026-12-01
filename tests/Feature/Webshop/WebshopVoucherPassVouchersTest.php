<?php

namespace Tests\Feature\Webshop;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\MakesTestVouchers;
use Tests\Traits\MakesVoucherPassContentFixtures;
use Throwable;

class WebshopVoucherPassVouchersTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestVoucherPasses;
    use MakesTestVouchers;
    use MakesVoucherPassContentFixtures;

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherCoverageFollowsCurrentTypeFundsUnlessOverridden(): void
    {
        [
            'sharedPass' => $pass,
            'fund' => $originalFund,
            'owner' => $owner,
            'targetHeaders' => $headers,
        ] = $this->makeSharedVoucherPassFixture();

        $passType = $pass->types()->firstOrFail();
        $replacementFund = $this->makeTestFund($originalFund->organization);
        $originalFundVoucher = $this->makeTestVoucher($originalFund, $owner);
        $replacementFundVoucher = $this->makeTestVoucher($replacementFund, $owner);

        $fetchCoveredVoucherIds = fn (): array => $this
            ->apiGetWebshopPassVouchersRequest($pass, $headers)
            ->assertOk()
            ->collect('data')
            ->pluck('id')
            ->all();

        $this->assertSame([$originalFundVoucher->id], $fetchCoveredVoucherIds());

        $passType->funds()->sync([$replacementFund->id]);
        $this->assertSame([$replacementFundVoucher->id], $fetchCoveredVoucherIds());

        $pass->explicit_funds()->attach($originalFund);
        $this->assertSame([$originalFundVoucher->id], $fetchCoveredVoucherIds());
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testCoveredVouchersAreLimitedToOwnerAndIssuingOrganization(): void
    {
        [
            'sharedPass' => $pass,
            'fund' => $fund,
            'owner' => $owner,
            'targetHeaders' => $headers,
        ] = $this->makeSharedVoucherPassFixture();

        $otherOrganizationFund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $coveredVoucher = $this->makeTestVoucher($fund, $owner);

        $this->makeTestVoucher($fund, $pass->target_identity);
        $this->makeTestVoucher($otherOrganizationFund, $owner);
        $this->makeTestVoucher($fund, $owner, ['voucher_type' => 'payout']);

        $this
            ->apiGetWebshopPassVouchersRequest($pass, $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $coveredVoucher->id);

        $pass->explicit_funds()->attach($otherOrganizationFund);
        $this->apiGetWebshopPassVouchersRequest($pass, $headers)->assertOk()->assertJsonCount(0, 'data');

        $this
            ->apiGetWebshopPassVouchersRequest($pass, $headers, ['fund_ids' => [$otherOrganizationFund->id, $fund->id]])
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testSharedVoucherShowsBalanceWithoutGrantingDirectVoucherAccess(): void
    {
        [
            'sharedPass' => $pass,
            'fund' => $fund,
            'owner' => $owner,
            'targetHeaders' => $recipientHeaders,
        ] = $this->makeSharedVoucherPassFixture();

        $ownerVoucher = $this->makeTestVoucher($fund, $owner, amount: 100);
        $ownerVoucher->makeTransaction(['amount' => 80, 'amount_voucher' => 30]);

        $this
            ->apiGetWebshopPassVouchersRequest($pass, $recipientHeaders)
            ->assertOk()
            ->assertJsonPath('data.0.number', $ownerVoucher->number)
            ->assertJsonPath('data.0.amount', currency_format(70))
            ->assertJsonPath('data.0.amount_locale', currency_format_locale(70))
            ->assertJsonMissingPath('data.0.address')
            ->assertJsonMissingPath('data.0.product_vouchers')
            ->assertJsonMissingPath('data.0.physical_card');

        $this->apiGetVoucherRequest($pass->target_identity, $ownerVoucher)->assertForbidden();
        $this->apiGetVoucherRequest($owner, $ownerVoucher)->assertOk();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testArchiveAndFundFiltersApplyBeforeVoucherPagination(): void
    {
        [
            'sharedPass' => $pass,
            'fund' => $firstSelectedFund,
            'owner' => $owner,
            'targetHeaders' => $headers,
        ] = $this->makeSharedVoucherPassFixture();

        [
            'secondSelectedFund' => $secondSelectedFund,
            'olderVoucher' => $olderVoucher,
            'newerVoucher' => $newerVoucher,
            'expiredVoucher' => $expiredVoucher,
        ] = $this->makePassVoucherPageFixture($pass, $firstSelectedFund, $owner);

        $filters = [
            'fund_ids' => [$firstSelectedFund->id, $secondSelectedFund->id],
            'type' => 'regular',
            'per_page' => 1,
            'order_by' => 'created_at',
            'order_dir' => 'asc',
        ];

        foreach ([$olderVoucher, $newerVoucher] as $index => $expectedVoucher) {

            $this
                ->apiGetWebshopPassVouchersRequest($pass, $headers, [...$filters, 'page' => $index + 1])
                ->assertOk()
                ->assertJsonPath('meta.total', 2)
                ->assertJsonPath('data.0.id', $expectedVoucher->id);
        }

        $this
            ->apiGetWebshopPassVouchersRequest($pass, $headers, [...$filters, 'archived' => 1])
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $expiredVoucher->id);
    }
}
