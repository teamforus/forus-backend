<?php

namespace Tests\Feature\Exports;

use App\Exports\VoucherTransactionsSponsorExport;
use App\Models\Organization;
use App\Models\Voucher;
use App\Models\VoucherTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\BaseExport;
use Tests\Traits\MakesProductReservations;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestOrganizations;
use Throwable;

class VoucherTransactionsSponsorExportTest extends TestCase
{
    use BaseExport;
    use MakesTestFunds;
    use DatabaseTransactions;
    use MakesTestOrganizations;
    use MakesProductReservations;

    /**
     * @var string
     */
    protected string $apiExportUrl = '/api/v1/platform/organizations/%s/sponsor/transactions/export';

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherTransactionsSponsorExport(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $organization = $this->makeTestOrganization($identity);
        $transaction = $this->prepareData($organization);

        $apiHeaders = $this->makeApiHeaders($this->makeIdentityProxy($organization->identity));

        // Assert export without fields - must be all fields by default
        $response = $this->getJson(
            sprintf($this->apiExportUrl, $organization->id) . '?data_format=csv',
            $apiHeaders
        );

        $fields = Arr::pluck(VoucherTransactionsSponsorExport::getExportFields(), 'name');
        $this->assertExportedData($response, $transaction, $fields);

        // Assert with passed all fields
        $url = sprintf($this->apiExportUrl, $organization->id) . '?' . http_build_query([
            'data_format' => 'csv',
            'fields' => VoucherTransactionsSponsorExport::getExportFieldsRaw(),
        ]);

        $response = $this->getJson($url, $apiHeaders);
        $this->assertExportedData($response, $transaction, $fields);

        // Assert specific fields
        $url = sprintf($this->apiExportUrl, $organization->id) . '?' . http_build_query([
            'data_format' => 'csv',
            'fields' => ['id'],
        ]);

        $response = $this->getJson($url, $apiHeaders);

        $this->assertExportedData($response, $transaction, [
            VoucherTransactionsSponsorExport::trans('id'),
        ]);
    }

    /**
     * Profile columns come from the requester's profile in the sponsor organization (newest values).
     *
     * @throws Throwable
     * @return void
     */
    public function testVoucherTransactionsSponsorExportProfileFields(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
        $transaction = $this->prepareData($organization);
        $identity = $transaction->voucher->identity;
        $fields = ['id', 'profile_id', 'profile_given_name', 'profile_family_name', 'profile_postal_code'];

        $profile = $identity->profiles()->create(['organization_id' => $organization->id]);

        $profile->updateRecords([
            'given_name' => 'John',
            'family_name' => 'Doe',
            'postal_code' => '1234 AB',
        ]);

        // profile of the same person in another organization must not be used
        $identity->profiles()->create([
            'organization_id' => $this->makeTestOrganization($this->makeIdentity())->id,
        ])->updateRecords([
            'given_name' => 'Other',
            'family_name' => 'Organization',
            'postal_code' => '9999 ZZ',
        ]);

        $rows = $this->assertCsvExportResponse($this->apiExportSponsorTransactions($organization, $fields));

        $this->assertExportHeaders($rows, array_map(
            fn (string $field) => VoucherTransactionsSponsorExport::trans($field),
            $fields,
        ));

        $this->assertEquals(
            [$transaction->id, $profile->id, 'John', 'Doe', '1234 AB'],
            $this->findTransactionRow($rows, $transaction),
        );

        // the newest record value is exported
        $profile->updateRecords(['given_name' => 'Johnny']);

        $rows = $this->assertCsvExportResponse($this->apiExportSponsorTransactions($organization, $fields));

        $this->assertEquals(
            [$transaction->id, $profile->id, 'Johnny', 'Doe', '1234 AB'],
            $this->findTransactionRow($rows, $transaction),
        );
    }

    /**
     * Voucher number is the voucher's own number, or for a reservation the number of the
     * voucher used to reserve (not the product voucher the transaction is made on).
     *
     * @throws Throwable
     * @return void
     */
    public function testVoucherTransactionsSponsorExportVoucherNumber(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
        $transaction = $this->prepareData($organization);

        $reservation = $this->makeBudgetReservationInDb($organization);

        if (!$reservation->isAccepted()) {
            $reservation->acceptProvider();
        }

        $reservationTransaction = $reservation->refresh()->voucher_transaction;

        $this->assertNotNull($reservationTransaction);
        $this->assertNotSame($reservation->voucher_id, $reservationTransaction->voucher_id);

        $rows = $this->assertCsvExportResponse($this->apiExportSponsorTransactions($organization, [
            'id', 'voucher_number',
        ]));

        $this->assertEquals(
            [$transaction->id, $transaction->voucher->number],
            $this->findTransactionRow($rows, $transaction),
        );

        $this->assertEquals(
            [$reservationTransaction->id, $reservation->voucher->number],
            $this->findTransactionRow($rows, $reservationTransaction),
        );
    }

    /**
     * @param Organization $organization
     * @param array $fields
     * @return TestResponse
     */
    protected function apiExportSponsorTransactions(Organization $organization, array $fields): TestResponse
    {
        return $this->getJson(sprintf($this->apiExportUrl, $organization->id) . '?' . http_build_query([
            'data_format' => 'csv',
            'fields' => $fields,
        ]), $this->makeApiHeaders($this->makeIdentityProxy($organization->identity)));
    }

    /**
     * @param array $rows
     * @param VoucherTransaction $transaction
     * @return array
     */
    protected function findTransactionRow(array $rows, VoucherTransaction $transaction): array
    {
        $row = Arr::first(array_slice($rows, 1), fn (array $row) => $row[0] == $transaction->id);
        $this->assertNotNull($row, "Transaction #$transaction->id is not in the export.");

        return $row;
    }

    /**
     * @param Organization $organization
     * @return VoucherTransaction
     */
    protected function prepareData(Organization $organization): VoucherTransaction
    {
        $fund = $this->makeTestFund($organization);

        $this
            ->makeProductVouchers($fund, 1, 1)
            ->each(function (Voucher $voucher) use ($fund) {
                $employee = $fund->organization->employees[0];
                $params = [
                    'amount' => $voucher->amount,
                    'product_id' => $voucher->product_id,
                    'employee_id' => $employee?->id,
                    'branch_id' => $employee?->office?->branch_id,
                    'branch_name' => $employee?->office?->branch_name,
                    'branch_number' => $employee?->office?->branch_number,
                    'target' => VoucherTransaction::TARGET_PROVIDER,
                    'organization_id' => $voucher->product->organization_id,
                ];

                $voucher->makeTransaction($params)->setPaid(null, Carbon::now());
            });

        $transaction = $fund->vouchers()->first()->transactions->first();
        $this->assertNotNull($transaction);

        return $transaction;
    }

    /**
     * @param TestResponse $response
     * @param VoucherTransaction $transaction
     * @param array $fields
     * @return void
     */
    protected function assertExportedData(
        TestResponse $response,
        VoucherTransaction $transaction,
        array $fields,
    ): void {
        $rows = $this->assertCsvExportResponse($response);

        $this->assertExportHeaders($rows, $fields);
        $this->assertExportCell($rows, $transaction->id, 0);
    }
}
