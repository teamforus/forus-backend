<?php

namespace Tests\Feature\EventLogs;

use App\Models\Fund;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\VoucherTransactionBulk;
use App\Services\EventLogService\Models\EventLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\MakesTestBankConnections;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\MakesVoucherTransaction;
use Tests\Traits\TestsEventLogs;

class ExportEventLogsTest extends TestCase
{
    use TestsEventLogs;
    use MakesTestFunds;
    use DatabaseTransactions;
    use MakesTestOrganizations;
    use MakesVoucherTransaction;
    use MakesTestBankConnections;

    /**
     * @return void
     */
    public function testSponsorExportsAreLogged(): void
    {
        [$organization, $fund] = $this->makeSponsorWithFund();

        // two vouchers of two people, each one with a transaction to the same provider
        $this->makeTransactions($fund, 2);
        $this->makeBulk($organization);
        $lastLogId = $this->getLastEventLogId();

        $this->exportData($organization, 'employees/export')->assertSuccessful();
        $this->exportData($organization, 'sponsor/identities/export')->assertSuccessful();
        $this->exportData($organization, 'sponsor/transactions/export')->assertSuccessful();
        $this->exportData($organization, 'sponsor/transaction-bulks/export')->assertSuccessful();
        $this->exportData($organization, 'sponsor/providers/export')->assertSuccessful();
        $this->exportData($organization, 'sponsor/providers/finances-export')->assertSuccessful();
        $this->exportData($organization, 'fund-requests/export')->assertSuccessful();
        $this->exportData($organization, 'reimbursements/export')->assertSuccessful();
        $this->exportData($organization, 'prevalidations/export')->assertSuccessful();
        $this->exportData($organization, 'sponsor/finances-overview-export', ['year' => now()->year])->assertSuccessful();

        // the export of the logs counts the ten rows above
        $this->exportData($organization, 'logs/export', ['loggable' => ['organization']])->assertSuccessful();

        $rows = $this->assertOrganizationEventLogRows([
            'employees_exported',
            'identities_exported',
            'transactions_exported',
            'transaction_bulks_exported',
            'providers_exported',
            'provider_finances_exported',
            'fund_requests_exported',
            'reimbursements_exported',
            'prevalidations_exported',
            'fund_finances_exported',
            'event_logs_exported',
        ], $organization, $organization->identity, ['organization'], $lastLogId);

        // each row stores the number of exported items, the finances overview has no items to count
        $this->assertSame(
            [1, 2, 2, 1, 1, 1, 0, 0, 0, null, 10],
            $this->getEventLogRowsData($rows)->pluck('export_count')->toArray(),
        );

        // each row shows who made the export
        $this->assertSame([$organization->identity->email], $rows->pluck('identity_email')->unique()->values()->toArray());
    }

    /**
     * @return void
     */
    public function testProviderExportsAreLoggedForTheProvider(): void
    {
        [$organization, $fund] = $this->makeSponsorWithFund();

        $provider = $this->makeTransactions($fund, 2)->first()->provider;
        $provider->forceFill(['name' => 'Test provider'])->save();
        $lastLogId = $this->getLastEventLogId();

        $this->exportData($provider, 'provider/transactions/export')->assertSuccessful();
        $this->exportData($provider, 'product-reservations/export')->assertSuccessful();

        $rows = $this->assertOrganizationEventLogRows(
            ['provider_transactions_exported', 'reservations_exported'],
            $provider,
            $provider->identity,
            ['organization'],
            $lastLogId,
        );

        $this->assertSame([2, 0], $this->getEventLogRowsData($rows)->pluck('export_count')->toArray());

        // the exports of the provider are not part of the logs of the sponsor
        $this->assertOrganizationEventLogRows([], $organization, $organization->identity, ['organization'], $lastLogId);
    }

    /**
     * @return void
     */
    public function testExportLogsRequireManageOrganizationPermission(): void
    {
        [$organization] = $this->makeSponsorWithFund();
        $lastLogId = $this->getLastEventLogId();

        $manager = $this->makeTestEmployeeWithPermissions($organization, [Permission::MANAGE_ORGANIZATION]);
        $viewer = $this->makeTestEmployeeWithPermissions($organization, [Permission::VIEW_FUNDS]);

        $this->exportData($organization, 'employees/export')->assertSuccessful();

        $this->assertCount(1, $this->getEventLogRows($organization, $manager->identity, ['organization'], $lastLogId));
        $this->assertCount(0, $this->getEventLogRows($organization, $viewer->identity, ['organization'], $lastLogId));
    }

    /**
     * @return void
     */
    public function testFundIdentitiesExportIsLoggedForTheFund(): void
    {
        [$organization, $fund] = $this->makeSponsorWithFund();

        $this->makeTestVoucher($fund, $this->makeIdentity($this->makeUniqueEmail()));
        $this->makeTestVoucher($fund, $this->makeIdentity($this->makeUniqueEmail()));
        $lastLogId = $this->getLastEventLogId();

        $this->exportData($organization, "funds/$fund->id/identities/export", ['fields' => ['id', 'email']])->assertSuccessful();

        $this->assertOrganizationEventLogRows(
            ['fund_identities_exported'],
            $organization,
            $organization->identity,
            ['fund'],
            $lastLogId,
        );

        $log = $fund->logs()->where('id', '>', $lastLogId)->sole();

        $this->assertSame(2, $log->data['export_count']);
        $this->assertSame(['id', 'email'], $log->data['export_fields']);
        $this->assertSame('csv', $log->data['export_data_format']);
    }

    /**
     * @return void
     */
    public function testVouchersExportIsLoggedPerFundWithItsOwnVouchers(): void
    {
        [$organization, $fund] = $this->makeSponsorWithFund();
        $otherFund = $this->makeTestFund($organization, ['name' => 'Other fund']);

        $vouchers = [
            $this->makeTestVoucher($fund, $this->makeIdentity($this->makeUniqueEmail())),
            $this->makeTestVoucher($fund, $this->makeIdentity($this->makeUniqueEmail())),
        ];

        $otherVoucher = $this->makeTestVoucher($otherFund, $this->makeIdentity($this->makeUniqueEmail()));
        $lastLogId = $this->getLastEventLogId();

        $this->exportData($organization, 'sponsor/vouchers/export', ['source' => 'all', 'type' => 'all'])->assertSuccessful();

        $fundLog = $fund->logs()->where('id', '>', $lastLogId)->sole();
        $otherFundLog = $otherFund->logs()->where('id', '>', $lastLogId)->sole();

        // each fund gets a row with only its own vouchers
        $this->assertSame(Fund::EVENT_VOUCHERS_EXPORTED, $fundLog->event);
        $this->assertEqualsCanonicalizing(array_column($vouchers, 'id'), $fundLog->data['fund_export_voucher_ids']);
        $this->assertSame([$otherVoucher->id], $otherFundLog->data['fund_export_voucher_ids']);

        $rows = $this->assertOrganizationEventLogRows(
            [Fund::EVENT_VOUCHERS_EXPORTED, Fund::EVENT_VOUCHERS_EXPORTED],
            $organization,
            $organization->identity,
            ['fund'],
            $lastLogId,
        );

        $this->assertEqualsCanonicalizing([$fundLog->id, $otherFundLog->id], $rows->pluck('id')->toArray());

        // the history of a voucher shows the export of its own fund only
        foreach ([[$vouchers[0], $fundLog], [$otherVoucher, $otherFundLog]] as [$voucher, $log]) {
            $exportRows = $this
                ->apiGetOrganizationLogsRequest($organization, $organization->identity, [
                    'loggable' => ['voucher'],
                    'loggable_id' => $voucher->id,
                    'per_page' => 100,
                ])
                ->assertSuccessful()
                ->json('data');

            $exportRows = array_values(array_filter($exportRows, fn (array $row) => $row['event'] === Fund::EVENT_VOUCHERS_EXPORTED));

            $this->assertSame([$log->id], array_column($exportRows, 'id'));
        }
    }

    /**
     * @return void
     */
    public function testSepaExportIsLoggedWithTheNumberOfPaymentsAndTheFile(): void
    {
        [$organization, $fund] = $this->makeSponsorWithFund();

        $this->makeTransactions($fund, 2);
        $bulk = $this->makeBulk($organization);
        $bulk->forceFill(['sepa_xml' => '<?xml version="1.0"?><Document>sepa-file</Document>'])->save();
        $lastLogId = $this->getLastEventLogId();

        $this->getJson(
            "/api/v1/platform/organizations/$organization->id/sponsor/transaction-bulks/$bulk->id/export-sepa",
            $this->makeApiHeaders($organization->identity),
        )->assertSuccessful();

        // older logs don't have the number of payments stored
        $bulk->logs()->create(['event' => VoucherTransactionBulk::EVENT_EXPORTED, 'data' => [
            'sponsor_id' => $organization->id,
            'transaction_bulk_id' => $bulk->id,
        ]]);

        $rows = $this->assertOrganizationEventLogRows(
            ['exported', 'exported'],
            $organization,
            $organization->identity,
            ['voucher_transaction_bulk'],
            $lastLogId,
        );

        // the old row has a sentence of its own, because it has no number of payments
        $this->assertSame([2, null], $this->getEventLogRowsData($rows)->pluck('export_count')->toArray());
        $this->assertNotSame($rows[0]['event_locale'], $rows[1]['event_locale']);

        $this->assertStringContainsString("/organizations/$organization->id/transaction-bulks/$bulk->id", $rows[0]['loggable_locale']);
        $this->assertStringContainsString("#$bulk->id", $rows[0]['loggable_locale']);

        // the file is stored in the log, but not shown in the activity log
        /** @var EventLog $log */
        $log = $bulk->logs()->where('event', VoucherTransactionBulk::EVENT_EXPORTED)->oldest('id')->firstOrFail();

        $this->assertSame(2, $log->data['export_count']);
        $this->assertSame($bulk->sepa_xml, $log->data['transaction_bulk_sepa_xml']);
        $this->assertStringNotContainsString('sepa-file', $rows->toJson());
    }

    /**
     * @return void
     */
    public function testSepaExportLogsRequireManageTransactionBulksPermission(): void
    {
        [$organization, $fund] = $this->makeSponsorWithFund();

        $this->makeTransactions($fund, 1);
        $bulk = $this->makeBulk($organization);
        $lastLogId = $this->getLastEventLogId();

        $bulk->logs()->create(['event' => VoucherTransactionBulk::EVENT_EXPORTED, 'data' => []]);

        // other events of the bulk are not part of the activity log
        $bulk->logs()->create(['event' => VoucherTransactionBulk::EVENT_SUBMITTED, 'data' => []]);

        $manager = $this->makeTestEmployeeWithPermissions($organization, [Permission::MANAGE_TRANSACTION_BULKS]);
        $viewer = $this->makeTestEmployeeWithPermissions($organization, [Permission::VIEW_FUNDS]);
        $otherOrganization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
        $loggable = ['voucher_transaction_bulk'];

        $this->assertCount(1, $this->getEventLogRows($organization, $organization->identity, $loggable, $lastLogId));
        $this->assertCount(1, $this->getEventLogRows($organization, $manager->identity, $loggable, $lastLogId));
        $this->assertCount(0, $this->getEventLogRows($organization, $viewer->identity, $loggable, $lastLogId));
        $this->assertCount(0, $this->getEventLogRows($otherOrganization, $otherOrganization->identity, $loggable, $lastLogId));
    }

    /**
     * @return array{0: Organization, 1: Fund}
     */
    protected function makeSponsorWithFund(): array
    {
        $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()), [
            'name' => 'Test organization',
            'allow_manual_bulk_processing' => true,
        ]);

        $this->makeTestImplementation($organization);

        return [$organization, $this->makeTestFund($organization, ['name' => 'Test fund'])];
    }

    /**
     * @param Organization $organization
     * @return VoucherTransactionBulk
     */
    protected function makeBulk(Organization $organization): VoucherTransactionBulk
    {
        $this->makeBankConnection($organization);

        return VoucherTransactionBulk::findOrFail(
            VoucherTransactionBulk::buildBulksForOrganization($organization)[0] ?? null,
        );
    }

    /**
     * @param Organization $organization
     * @param string $path
     * @param array $query
     * @param Identity|null $identity
     * @return TestResponse
     */
    protected function exportData(
        Organization $organization,
        string $path,
        array $query = [],
        ?Identity $identity = null,
    ): TestResponse {
        return $this->getJson(
            "/api/v1/platform/organizations/$organization->id/$path?" . http_build_query([
                'data_format' => 'csv',
                ...$query,
            ]),
            $this->makeApiHeaders($identity ?: $organization->identity),
        );
    }
}
