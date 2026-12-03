<?php

namespace Tests\Feature\AppRequester;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\MakesTestVouchers;
use Tests\Traits\MakesVoucherPassContentFixtures;
use Throwable;

class RequesterAppVoucherPassVouchersTest extends TestCase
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
            'target' => $recipient,
        ] = $this->makeRequesterPassFixture();

        $passType = $pass->types()->firstOrFail();
        $replacementFund = $this->makeTestFund($originalFund->organization);
        $originalFundVoucher = $this->makeTestVoucher($originalFund, $owner);
        $replacementFundVoucher = $this->makeTestVoucher($replacementFund, $owner);

        $fetchCoveredVoucherIds = fn (): array => $this
            ->apiGetRequesterAppPassVouchersRequest($pass, $recipient)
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
            'target' => $recipient,
        ] = $this->makeRequesterPassFixture();

        $otherOrganizationFund = $this->makeTestFund($this->makeTestOrganization($this->makeIdentity()));
        $coveredVoucher = $this->makeTestVoucher($fund, $owner);

        $this->makeTestVoucher($fund, $pass->target_identity);
        $this->makeTestVoucher($otherOrganizationFund, $owner);
        $this->makeTestVoucher($fund, $owner, ['voucher_type' => 'payout']);

        $this
            ->apiGetRequesterAppPassVouchersRequest($pass, $recipient)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $coveredVoucher->id);

        $pass->explicit_funds()->attach($otherOrganizationFund);
        $this->apiGetRequesterAppPassVouchersRequest($pass, $recipient)->assertOk()->assertJsonCount(0, 'data');

        $this
            ->apiGetRequesterAppPassVouchersRequest($pass, $recipient, [
                'fund_ids' => [$otherOrganizationFund->id, $fund->id],
            ])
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
            'target' => $recipient,
        ] = $this->makeRequesterPassFixture();

        $ownerVoucher = $this->makeTestVoucher($fund, $owner, amount: 100);
        $ownerVoucher->makeTransaction(['amount' => 80, 'amount_voucher' => 30]);

        $this
            ->apiGetRequesterAppPassVouchersRequest($pass, $recipient)
            ->assertOk()
            ->assertJsonPath('data.0.number', $ownerVoucher->number)
            ->assertJsonPath('data.0.amount', currency_format(70))
            ->assertJsonPath('data.0.amount_locale', currency_format_locale(70))
            ->assertJsonMissingPath('data.0.address')
            ->assertJsonMissingPath('data.0.product_vouchers')
            ->assertJsonMissingPath('data.0.physical_card');

        $this->apiGetRequesterAppVoucherRequest($ownerVoucher, $recipient)->assertForbidden();
        $this->apiGetRequesterAppVoucherRequest($ownerVoucher, $owner)->assertOk();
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
            'target' => $recipient,
        ] = $this->makeRequesterPassFixture();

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
                ->apiGetRequesterAppPassVouchersRequest($pass, $recipient, [...$filters, 'page' => $index + 1])
                ->assertOk()
                ->assertJsonPath('meta.total', 2)
                ->assertJsonPath('data.0.id', $expectedVoucher->id);
        }

        $this
            ->apiGetRequesterAppPassVouchersRequest($pass, $recipient, [...$filters, 'archived' => 1])
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $expiredVoucher->id);
    }
}
