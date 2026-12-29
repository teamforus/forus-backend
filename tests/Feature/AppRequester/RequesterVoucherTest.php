<?php

namespace Tests\Feature\AppRequester;

use App\Events\Vouchers\VoucherSendToEmailEvent;
use App\Models\FundConfig;
use App\Models\Implementation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\Traits\MakesTestVoucherPasses;
use Tests\Traits\MakesTestVouchers;
use Tests\Traits\MakesVoucherPassContentFixtures;
use Throwable;

class RequesterVoucherTest extends TestCase
{
    use DatabaseTransactions;
    use MakesTestVoucherPasses;
    use MakesTestVouchers;
    use MakesVoucherPassContentFixtures;

    /**
     * @throws Throwable
     * @return void
     */
    public function testListsOnlyOwnedVouchersAcrossPages(): void
    {
        ['fund' => $fund, 'owner' => $passOwner, 'target' => $requester] = $this->makeRequesterPassFixture();
        $this->makeTestVoucher($fund, $passOwner);
        $firstVoucher = $this->makeTestVoucher($fund, $requester, amount: 100);
        $secondVoucher = $this->makeTestVoucher($fund, $requester, amount: 100);
        $firstVoucher->forceFill(['created_at' => $secondVoucher->created_at->copy()->subDay()])->save();

        $product = $this->makeTestProduct($this->makeTestProviderOrganization($this->makeIdentity()));
        $this->addProductToFund($fund, $product, false);
        $firstVoucher->reserveProduct($product);
        $headers = $this->makeRequesterAppHeaders($requester);

        foreach ([1 => $firstVoucher, 2 => $secondVoucher] as $page => $expectedVoucher) {
            $this
                ->apiGetRequesterAppVouchers($headers, [
                    'order_by' => 'created_at',
                    'order_dir' => 'asc',
                    'per_page' => 1,
                    'page' => $page,
                ])
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('meta.total', 2)
                ->assertJsonPath('data.0.id', $expectedVoucher->id);
        }
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testRequesterAppListsExternalVouchersWhileLegacyAppsExcludeThem(): void
    {
        $requester = $this->makeIdentity();
        $sponsor = $this->makeTestOrganization($this->makeIdentity());

        $internalFund = $this->makeTestFund($sponsor, fundConfigsData: [
            'vouchers_type' => FundConfig::VOUCHERS_TYPE_INTERNAL,
        ]);

        $externalFund = $this->makeTestFund($sponsor, fundConfigsData: [
            'vouchers_type' => FundConfig::VOUCHERS_TYPE_EXTERNAL,
        ]);

        $internalVoucher = $this->makeTestVoucher($internalFund, $requester, amount: 100);
        $externalVoucher = $this->makeTestVoucher($externalFund, $requester, amount: 100);
        $headers = $this->makeRequesterAppHeaders($requester);

        $response = $this->apiGetRequesterAppVouchers($headers, [])->assertOk()->assertJsonPath('meta.total', 2);
        $vouchers = $response->collect('data')->keyBy('id');

        $this->assertFalse($vouchers[$internalVoucher->id]['external']);
        $this->assertSame($internalVoucher->address, $vouchers[$internalVoucher->id]['address']);
        $this->assertTrue($vouchers[$externalVoucher->id]['external']);
        $this->assertNull($vouchers[$externalVoucher->id]['address']);

        $filters = ['in_wallet' => 1, 'has_providers' => 0];
        $webshopHeaders = $this->makeWebshopHeaders($requester, $externalFund);

        $mobileFunds = $this->apiGetRequesterAppFunds($headers, $filters)->assertOk();
        $webshopFunds = $this->apiGetWebshopFundsRequest($filters, $webshopHeaders)->assertOk();

        $this->assertContains($externalFund->id, $mobileFunds->collect('data')->pluck('id'));
        $this->assertContains($externalFund->id, $webshopFunds->collect('data')->pluck('id'));

        $this
            ->apiGetWebshopVouchersRequest([...$headers, 'Client-Type' => Implementation::ME_APP_IOS])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $internalVoucher->id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOwnerHistoryIncludesReservationPaymentsAndDeniesThePassRecipient(): void
    {
        [
            'sharedPass' => $pass,
            'fund' => $fund,
            'owner' => $owner,
            'target' => $recipient,
        ] = $this->makeRequesterPassFixture();

        [
            'parentVoucher' => $voucher,
            'directTransaction' => $directTransaction,
            'reservationTransactionId' => $reservationTransactionId,
        ] = $this->makePassReservationHistoryFixture($pass, $fund, $owner);

        $response = $this
            ->apiGetRequesterAppVoucherHistory($voucher, $this->makeRequesterAppHeaders($owner))
            ->assertOk();

        $response->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(
            [$directTransaction->id, $reservationTransactionId],
            $response->collect('data')->pluck('id')->all(),
        );

        $this
            ->apiGetRequesterAppVoucherHistory($voucher, $this->makeRequesterAppHeaders($recipient))
            ->assertForbidden();
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testOnlyTheOwnerCanEmailTheSharedVoucher(): void
    {
        ['fund' => $fund, 'owner' => $owner, 'target' => $recipient] = $this->makeRequesterPassFixture();
        $voucher = $this->makeTestVoucher($fund, $owner);
        Event::fake([VoucherSendToEmailEvent::class]);

        $this->apiEmailRequesterAppVoucher($voucher, $this->makeRequesterAppHeaders($recipient))->assertForbidden();

        Event::assertNotDispatched(VoucherSendToEmailEvent::class);

        $this->apiEmailRequesterAppVoucher($voucher, $this->makeRequesterAppHeaders($owner))->assertOk();

        Event::assertDispatched(VoucherSendToEmailEvent::class, fn ($event) => $event->getVoucher()->is($voucher));
    }
}
