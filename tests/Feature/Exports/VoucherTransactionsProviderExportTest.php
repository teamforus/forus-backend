<?php

namespace Tests\Feature\Exports;

use App\Exports\VoucherTransactionsProviderExport;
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
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestOrganizations;
use Throwable;

class VoucherTransactionsProviderExportTest extends TestCase
{
    use BaseExport;
    use MakesTestFunds;
    use DatabaseTransactions;
    use MakesTestOrganizations;

    /**
     * @var string
     */
    protected string $apiExportUrl = '/api/v1/platform/organizations/%s/provider/transactions/export';

    /**
     * @throws Throwable
     * @return void
     */
    public function testVoucherTransactionsProviderExport(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $organization = $this->makeTestOrganization($identity);

        $transaction = $this->prepareData($organization);

        $providerOrganization = $transaction->product->organization;
        $this->assertNotNull($providerOrganization);

        $apiHeaders = $this->makeApiHeaders($this->makeIdentityProxy($providerOrganization->identity));

        // Assert export without fields - must be all fields by default
        $response = $this->getJson(
            sprintf($this->apiExportUrl, $providerOrganization->id) . '?data_format=csv',
            $apiHeaders
        );

        $fields = Arr::pluck(VoucherTransactionsProviderExport::getExportFields(), 'name');
        $this->assertExportedData($response, $transaction, $fields);

        // requester profile data and the sponsor voucher number are sponsor only
        $fieldKeys = VoucherTransactionsProviderExport::getExportFieldsRaw();

        $profileGroup = Arr::first(
            VoucherTransactionsSponsorExport::getExportFieldGroups(),
            fn (array $group) => $group['key'] === 'profile',
        );

        $this->assertNotEmpty($profileGroup['fields'] ?? null);

        foreach (['voucher_number', ...Arr::pluck($profileGroup['fields'], 'key')] as $key) {
            $this->assertNotContains($key, $fieldKeys);
        }

        $this->getJson(sprintf($this->apiExportUrl, $providerOrganization->id) . '?' . http_build_query([
            'data_format' => 'csv',
            'fields' => ['id', 'profile_given_name'],
        ]), $apiHeaders)->assertJsonValidationErrors('fields.1');

        // Assert with passed all fields
        $url = sprintf($this->apiExportUrl, $providerOrganization->id) . '?' . http_build_query([
            'data_format' => 'csv',
            'fields' => VoucherTransactionsProviderExport::getExportFieldsRaw(),
        ]);

        $response = $this->getJson($url, $apiHeaders);
        $this->assertExportedData($response, $transaction, $fields);

        // Assert specific fields
        $url = sprintf($this->apiExportUrl, $providerOrganization->id) . '?' . http_build_query([
            'data_format' => 'csv',
            'fields' => ['id'],
        ]);

        $response = $this->getJson($url, $apiHeaders);

        $this->assertExportedData($response, $transaction, [
            VoucherTransactionsProviderExport::trans('id'),
        ]);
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
