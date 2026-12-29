<?php

namespace Tests\Feature;

use App\Models\FundProductLimit;
use App\Models\Implementation;
use App\Models\ProductReservation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;
use Tests\Traits\MakesAssertStoreUploadedCsvFile;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestFundProductLimits;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestOrganizations;
use Throwable;

class ProductReservationsUploadBatchTest extends TestCase
{
    use WithFaker;
    use MakesTestFunds;
    use DatabaseTransactions;
    use MakesTestOrganizations;
    use MakesAssertStoreUploadedCsvFile;
    use MakesProductReservations;
    use MakesTestFundProductLimits;

    /**
     * @throws Throwable
     * @return void
     */
    public function testProductReservationsBatchStoreUploadedCsvFile(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor, fundConfigsData: ['allow_physical_cards' => true]);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity(), [
            'allow_provider_reservations_batch' => true,
        ]);

        $product = $this->makeTestProducts($provider)[0];
        $this->addProductToFund($fund, $product, false);

        $data = [
            'number' => random_int(1000000000000000, 9999999999999999),
            'product_id' => $product->id,
        ];

        $voucher = $fund->makeVoucher($this->makeIdentity());
        $voucher->addPhysicalCard($data['number']);

        $response = $this->apiMakeReservationRequestBatchRequest($provider, [$data], true)
            ->assertSuccessful()
            ->assertJsonCount(1, 'reserved')
            ->assertJsonPath('reserved.0.state', ProductReservation::STATE_ACCEPTED)
            ->assertJsonPath('errors', []);

        $this->assertAcceptedProviderReservation(
            ProductReservation::findOrFail($response->json('reserved.0.id')),
            $voucher,
            $product,
        );

        $employee = $provider->findEmployee($provider->identity);
        $log = $this->assertLogCreated($employee, $employee::EVENT_UPLOADED_RESERVATIONS, 1);

        $this->assertLoggedUploadedFileContent($log, [$data]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testBatchReportsTheRowExceedingTheSharedFundBudget(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor, fundConfigsData: ['allow_physical_cards' => true]);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity(), [
            'allow_provider_reservations_batch' => true,
        ]);

        [$first, $second] = $this->makeTestProducts($provider, count: 2, price: 30);
        $this->addProductToFund($fund, $first, approveGlobal: false);
        $this->addProductToFund($fund, $second, approveGlobal: false);
        $this->makeFundProductLimit($fund, limit: 50, limitBy: FundProductLimit::LIMIT_BY_AMOUNT);

        $voucher = $fund->makeVoucher($this->makeIdentity(), amount: 100);
        $card = $voucher->addPhysicalCard((string) random_int(1000000000000000, 9999999999999999));

        $response = $this->apiMakeReservationRequestBatchRequest($provider, [
            ['number' => $card->code, 'product_id' => $first->id],
            ['number' => $card->code, 'product_id' => $second->id],
        ], appendFileData: true);

        $response->assertOk()->assertJsonCount(1, 'reserved');
        $errors = $response->json('errors');
        $this->assertSame(['reservations.1'], array_keys($errors));
        $this->assertStringContainsString('limiet bereikt', $errors['reservations.1'][0]);

        $reservation = $voucher->product_reservations()->sole();
        $response->assertJsonPath('reserved.0.id', $reservation->id);
        $this->assertAcceptedProviderReservation($reservation, $voucher, $first);
        $this->assertSame($reservation->voucher_transaction_id, $fund->voucher_transactions()->sole()->id);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testDisabledExternalApprovalRejectsTheBatchBeforeRedeemingOtherRows(): void
    {
        $this->assertMixedBatchRejected(false, __('validation.external_payment_disabled'));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testExternalPaymentRejectsTheBatchBeforeRedeemingOtherRows(): void
    {
        $this->assertMixedBatchRejected(true, __('validation.product_reservation.external_payment_not_supported'));
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testBatchReservationsRequireIndividualProductApprovalWithoutBudgetAccess(): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());
        $fund = $this->makeTestFund($sponsor, fundConfigsData: ['allow_physical_cards' => true]);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity(), [
            'allow_provider_reservations_batch' => true,
        ]);

        [$approved, $unapproved] = $this->makeTestProducts($provider, count: 2);

        $this->addProductToFund($fund, $approved, approveGlobal: false);
        $fund->providers()->where('organization_id', $provider->id)->update(['allow_budget' => false]);

        $voucher = $fund->makeVoucher($this->makeIdentity(), amount: 100);
        $card = $voucher->addPhysicalCard((string) random_int(1000000000000000, 9999999999999999));

        $approvedRow = [
            'number' => $card->code,
            'product_id' => $approved->id,
        ];

        $this->apiMakeReservationRequestBatchRequest($provider, [$approvedRow])->assertSuccessful();

        $this->assertDatabaseHas('product_reservations', [
            'voucher_id' => $voucher->id,
            'product_id' => $approved->id,
            'state' => ProductReservation::STATE_ACCEPTED,
        ]);

        $unapprovedRow = [
            'number' => $card->code,
            'product_id' => $unapproved->id,
        ];

        $this
            ->apiMakeReservationRequestBatchRequest($provider, [$unapprovedRow])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reservations.0']);

        $this->assertDatabaseMissing('product_reservations', [
            'voucher_id' => $voucher->id,
            'product_id' => $unapproved->id,
        ]);
    }

    /**
     * @param bool $showPaymentSource
     * @param string $error
     * @throws Throwable
     * @return void
     */
    private function assertMixedBatchRejected(bool $showPaymentSource, string $error): void
    {
        $sponsor = $this->makeTestOrganization($this->makeIdentity());

        $fund = $this->makeTestFund($sponsor, fundConfigsData: [
            'allow_physical_cards' => true,
            'show_payment_source' => $showPaymentSource,
        ]);

        $provider = $this->makeTestProviderOrganization($this->makeIdentity(), [
            'allow_provider_reservations_batch' => true,
        ]);

        [$regular, $external] = $this->makeTestProducts($provider, count: 2);

        $this->addProductToFund($fund, $regular, false);
        $this->addProductToFund($fund, $external, false);
        $external->getFundProviderProduct($fund)->update(['payment_source' => 'external']);

        $voucher = $fund->makeVoucher($this->makeIdentity(), amount: 100);
        $card = $voucher->addPhysicalCard((string) random_int(1000000000000000, 9999999999999999));

        $this->withHeader('Client-Type', Implementation::FRONTEND_PROVIDER_DASHBOARD);

        $response = $this->apiMakeReservationRequestBatchRequest($provider, [
            ['number' => $card->code, 'product_id' => $regular->id],
            ['number' => $card->code, 'product_id' => $external->id],
        ]);

        $response->assertUnprocessable()->assertOnlyJsonValidationErrors(['reservations.1' => $error]);

        $this->assertFalse($voucher->product_reservations()->exists());
    }
}
