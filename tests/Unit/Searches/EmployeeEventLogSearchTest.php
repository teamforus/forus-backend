<?php

namespace Tests\Unit\Searches;

use App\Models\BankConnection;
use App\Models\Employee;
use App\Models\Fund;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\VoucherTransactionBulk;
use App\Searches\EmployeeEventLogSearch;
use App\Services\BIConnectionService\Models\BIConnection;
use App\Services\EventLogService\Models\EventLog;
use App\Services\MollieService\Models\MollieConnection;
use App\Traits\DoesTesting;
use Illuminate\Support\Facades\Config;
use Tests\Traits\MakesTestBankConnections;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestIdentityProviders;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\MakesTestVouchers;

class EmployeeEventLogSearchTest extends SearchTestCase
{
    use DoesTesting;
    use MakesTestFunds;
    use MakesTestVouchers;
    use MakesTestOrganizations;
    use MakesTestBankConnections;
    use MakesTestIdentityProviders;

    /**
     * @return void
     */
    public function testQueryBuilds(): void
    {
        $identity = $this->makeIdentity();
        $organization = $this->makeTestOrganization($identity);
        $employee = $organization->employees()->firstOrFail();
        $search = new EmployeeEventLogSearch($employee, [], EventLog::query());

        $this->assertQueryBuilds($search->query());
    }

    /**
     * @return void
     */
    public function testFiltersByQueryOnIdentityEmail(): void
    {
        [$organization, $employee] = $this->makeOrganizationEmployee();
        ['events' => $events, 'permissions' => $permissions] = $this->getEventConfig('fund');

        $fund = $this->makeTestFund($organization);

        $matchIdentity = $this->makeIdentity('match@test.com');
        $otherIdentity = $this->makeIdentity('other@test.com');
        $matchLogs = $this->createLogs($fund, $events, $matchIdentity->address);

        $this->createLogs($fund, $events, $otherIdentity->address);
        $role = $this->attachRoleToEmployee($employee);

        $this->assertSearchMatchesPermissions($role, $permissions, fn () => new EmployeeEventLogSearch($employee, [
            'q' => 'match@test.com',
            'loggable' => ['fund'],
        ], EventLog::query()), collect($matchLogs)->pluck('id')->toArray());
    }

    /**
     * @return void
     */
    public function testFiltersByLoggableTypeFund(): void
    {
        [$organization, $employee, $employeeIdentity] = $this->makeOrganizationEmployee();
        ['events' => $events, 'permissions' => $permissions] = $this->getEventConfig('fund');

        $fund = $this->makeTestFund($organization);
        $logs = $this->createLogs($fund, $events, $employeeIdentity->address);
        $role = $this->attachRoleToEmployee($employee);

        $this->assertSearchMatchesPermissions($role, $permissions, fn () => new EmployeeEventLogSearch($employee, [
            'loggable' => ['fund'],
        ], EventLog::query()), collect($logs)->pluck('id')->toArray());
    }

    /**
     * @return void
     */
    public function testFiltersByLoggableId(): void
    {
        [$organization, $employee, $employeeIdentity] = $this->makeOrganizationEmployee();
        ['events' => $events, 'permissions' => $permissions] = $this->getEventConfig('fund');

        $fund = $this->makeTestFund($organization);
        $otherFund = $this->makeTestFund($organization);
        $matchLogs = $this->createLogs($fund, $events, $employeeIdentity->address);

        $this->createLogs($otherFund, $events, $employeeIdentity->address);
        $role = $this->attachRoleToEmployee($employee);

        $this->assertSearchMatchesPermissions($role, $permissions, fn () => new EmployeeEventLogSearch($employee, [
            'loggable' => ['fund'],
            'loggable_id' => $fund->id,
        ], EventLog::query()), collect($matchLogs)->pluck('id')->toArray());
    }

    /**
     * @return void
     */
    public function testReturnsNoResultsWhenLoggableIsEmpty(): void
    {
        [$organization, $employee, $employeeIdentity] = $this->makeOrganizationEmployee();
        ['events' => $events, 'permissions' => $permissions] = $this->getEventConfig('fund');

        $fund = $this->makeTestFund($organization);
        $role = $this->attachRoleToEmployee($employee);

        $this->createLogs($fund, $events, $employeeIdentity->address);

        $this->assertSearchMatchesPermissions($role, $permissions, fn () => new EmployeeEventLogSearch($employee, [
            'loggable' => [],
        ], EventLog::query()), []);
    }

    /**
     * @return void
     */
    public function testVoucherExportedSpecialCase(): void
    {
        [$organization, $employee, $employeeIdentity] = $this->makeOrganizationEmployee();
        ['events' => $events, 'permissions' => $permissions] = $this->getEventConfig('voucher');

        $fund = $this->makeTestFund($organization);
        $voucher = $this->makeTestVoucher($fund, $this->makeIdentity(), dispatchCreated: false);

        $log = $fund->logs()->create([
            'event' => Fund::EVENT_VOUCHERS_EXPORTED,
            'data' => ['fund_export_voucher_ids' => [$voucher->id]],
            'identity_address' => $employeeIdentity->address,
        ]);

        $voucherLogs = $this->createLogs($voucher, $events, $employeeIdentity->address);
        $role = $this->attachRoleToEmployee($employee);

        $this->assertSearchMatchesPermissions($role, $permissions, fn () => new EmployeeEventLogSearch($employee, [
            'loggable' => ['voucher'],
            'loggable_id' => $voucher->id,
        ], EventLog::query()), collect($voucherLogs)->pluck('id')->push($log->id)->toArray());
    }

    /**
     * @return void
     */
    public function testVoucherExportedLogsDoNotLeakIntoNonVoucherSearches(): void
    {
        [$organization, $employee, $employeeIdentity] = $this->makeOrganizationEmployee();
        ['permissions' => $permissions] = $this->getEventConfig('bank_connection');

        $fund = $this->makeTestFund($organization);
        $missingBankConnectionId = BankConnection::query()->max('id') + 1;

        $leakedLog = $fund->logs()->create([
            'event' => Fund::EVENT_VOUCHERS_EXPORTED,
            'data' => ['fund_export_voucher_ids' => [$missingBankConnectionId]],
            'identity_address' => $employeeIdentity->address,
        ]);

        $role = $this->attachRoleToEmployee($employee);
        $role->permissions()->sync(Permission::whereIn('key', [
            ...$permissions,
            Permission::MANAGE_VOUCHERS,
        ])->pluck('id')->toArray());

        $search = new EmployeeEventLogSearch($employee, [
            'loggable' => ['bank_connection'],
            'loggable_id' => $missingBankConnectionId,
        ], EventLog::query());

        $actual = collect($search->query()->pluck('id')->toArray())->sort()->values()->toArray();
        $this->assertSame([], $actual);
        $this->assertNotContains($leakedLog->id, $actual);
    }

    /**
     * @return void
     */
    public function testFiltersByLoggableTypeBankConnection(): void
    {
        [$organization, $employee, $employeeIdentity] = $this->makeOrganizationEmployee();
        ['events' => $events, 'permissions' => $permissions] = $this->getEventConfig('bank_connection');

        $this->makeTestFund($organization);

        $bankConnection = $this->makeBankConnection($organization);
        $logs = $this->createLogs($bankConnection, $events, $employeeIdentity->address);
        $role = $this->attachRoleToEmployee($employee);

        $this->assertSearchMatchesPermissions($role, $permissions, fn () => new EmployeeEventLogSearch($employee, [
            'loggable' => ['bank_connection'],
        ], EventLog::query()), collect($logs)->pluck('id')->toArray());
    }

    /**
     * @return void
     */
    public function testFiltersByLoggableTypeEmployees(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $ownerEmployee = $organization->employees()->firstOrFail();
        $employeeIdentity = $this->makeIdentity('employee@test.com');
        $employee = $organization->employees()->create([
            'identity_address' => $employeeIdentity->address,
        ]);

        ['events' => $events, 'permissions' => $permissions] = $this->getEventConfig('employees');

        $logs = $this->createLogs($employee, $events, $employeeIdentity->address);
        $role = $this->attachRoleToEmployee($employee);
        $ownerLogs = $ownerEmployee->logs()->whereIn('event', $events)->pluck('id')->toArray();

        $this->assertSearchMatchesPermissions($role, $permissions, fn () => new EmployeeEventLogSearch($employee, [
            'loggable' => ['employees'],
        ], EventLog::query()), collect($logs)->pluck('id')->merge($ownerLogs)->toArray());
    }

    /**
     * @return void
     */
    public function testFiltersByLoggableTypeOrganization(): void
    {
        $this->assertLoggableTypeIsFilteredByPermissions(
            'organization',
            fn (Organization $organization) => $organization,
        );
    }

    /**
     * @return void
     */
    public function testFiltersByLoggableTypeBIConnection(): void
    {
        $this->assertLoggableTypeIsFilteredByPermissions(
            'bi_connection',
            fn (Organization $organization) => $organization->bi_connection()->create([
                'access_token' => BIConnection::makeToken(),
            ]),
        );
    }

    /**
     * @return void
     */
    public function testFiltersByLoggableTypeImplementation(): void
    {
        $this->assertLoggableTypeIsFilteredByPermissions(
            'implementation',
            fn (Organization $organization) => $this->makeTestImplementation($organization),
        );
    }

    /**
     * @return void
     */
    public function testFiltersByLoggableTypeMollieConnection(): void
    {
        $this->assertLoggableTypeIsFilteredByPermissions(
            'mollie_connection',
            fn (Organization $organization) => $organization->mollie_connections()->create(),
        );
    }

    /**
     * @return void
     */
    public function testFiltersByLoggableTypeVoucherTransactionBulk(): void
    {
        $this->assertLoggableTypeIsFilteredByPermissions(
            'voucher_transaction_bulk',
            function (Organization $organization) {
                $this->makeTestImplementation($organization);

                return $this->makeBankConnection($organization)->voucher_transaction_bulks()->create([
                    'state' => VoucherTransactionBulk::STATE_DRAFT,
                ]);
            },
        );
    }

    /**
     * @return void
     */
    public function testIdentityProviderConnectionLogsAreVisibleForTheOwnerOnly(): void
    {
        [$organization, $employee, $employeeIdentity] = $this->makeOrganizationEmployee();
        $events = Config::get('forus.event_permissions.identity_provider_connection.events');
        $ownerEmployee = $organization->findEmployee($organization->identity_address);

        $logs = $this->createLogs($this->makeEntraConnection($organization), $events, $employeeIdentity->address);
        $employee->roles()->sync(Role::pluck('id')->toArray());

        $ownerSearch = new EmployeeEventLogSearch($ownerEmployee, [
            'loggable' => ['identity_provider_connection'],
        ], EventLog::query());

        $employeeSearch = new EmployeeEventLogSearch($employee, [
            'loggable' => ['identity_provider_connection'],
        ], EventLog::query());

        $this->assertEqualsCanonicalizing(
            collect($logs)->pluck('id')->toArray(),
            $ownerSearch->query()->pluck('id')->toArray(),
        );

        // an employee with all the roles still can't see the rows
        $this->assertSame([], $employeeSearch->query()->pluck('id')->toArray());
    }

    /**
     * @return void
     */
    public function testIncludesLogsOfDeletedEmployeesAndMollieConnections(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $ownerEmployee = $organization->findEmployee($organization->identity_address);
        $employee = $organization->addEmployee($this->makeIdentity('employee@test.com'));
        $mollieConnection = $organization->mollie_connections()->create();

        $logs = [
            ...$this->createLogs($employee, [Employee::EVENT_DELETED], $organization->identity_address),
            ...$this->createLogs($mollieConnection, [MollieConnection::EVENT_DELETED], $organization->identity_address),
        ];

        $employee->delete();
        $mollieConnection->delete();

        $search = new EmployeeEventLogSearch($ownerEmployee, [
            'loggable' => ['employees', 'mollie_connection'],
        ], EventLog::query());

        $ids = $search->query()->pluck('id')->toArray();

        foreach ($logs as $log) {
            $this->assertContains($log->id, $ids);
        }
    }

    /**
     * @param string $type
     * @param callable $makeLoggable
     * @return void
     */
    private function assertLoggableTypeIsFilteredByPermissions(string $type, callable $makeLoggable): void
    {
        [$organization, $employee, $employeeIdentity] = $this->makeOrganizationEmployee();
        ['events' => $events, 'permissions' => $permissions] = $this->getEventConfig($type);

        $loggable = $makeLoggable($organization);
        $otherLoggable = $makeLoggable($this->makeTestOrganization($this->makeIdentity()));
        $logs = $this->createLogs($loggable, $events, $employeeIdentity->address);

        // rows of another organization and events that are not in the config are not listed
        $this->createLogs($otherLoggable, $events, $employeeIdentity->address);
        $this->createLogs($loggable, ['event_outside_the_config'], $employeeIdentity->address);

        $role = $this->attachRoleToEmployee($employee);
        $buildSearch = fn () => new EmployeeEventLogSearch($employee, ['loggable' => [$type]], EventLog::query());

        $this->assertSearchMatchesPermissions($role, $permissions, $buildSearch, collect($logs)->pluck('id')->toArray());

        // without the permission of the type the rows are not listed
        $role->permissions()->sync(Permission::where('key', Permission::VIEW_FUNDS)->pluck('id')->toArray());

        $this->assertSame([], $buildSearch()->query()->pluck('id')->toArray());
    }

    /**
     * @param Role $role
     * @param array $permissions
     * @param callable $buildSearch
     * @param array $expectedIds
     * @return void
     */
    private function assertSearchMatchesPermissions(
        Role $role,
        array $permissions,
        callable $buildSearch,
        array $expectedIds,
    ): void {
        $expected = collect($expectedIds)->sort()->values()->toArray();

        foreach ($permissions as $permission) {
            $role->permissions()->sync(Permission::where('key', $permission)->pluck('id')->toArray());

            $search = $buildSearch();
            $actual = collect($search->query()->pluck('id')->toArray())->sort()->values()->toArray();

            $this->assertSame($expected, $actual);
        }
    }

    /**
     * @return array{0: Organization, 1: Employee, 2: Identity}
     */
    private function makeOrganizationEmployee(): array
    {
        $organization = $this->makeTestOrganization($this->makeIdentity());
        $employeeIdentity = $this->makeIdentity('employee@test.com');
        $employee = $organization->addEmployee($employeeIdentity);

        return [$organization, $employee, $employeeIdentity];
    }

    /**
     * @param $employee
     * @return Role
     */
    private function attachRoleToEmployee($employee): Role
    {
        $role = Role::firstOrFail();
        $employee->roles()->sync([$role->id]);

        return $role;
    }

    /**
     * @param string $key
     * @return array{events: array<int, string>, permissions: array<int, string>}
     */
    private function getEventConfig(string $key): array
    {
        $events = Config::get("forus.event_permissions.$key.events");
        $this->assertNotEmpty($events);

        $permissions = Config::get("forus.event_permissions.$key.permissions");
        $this->assertNotEmpty($permissions);

        return [
            'events' => $events,
            'permissions' => $permissions,
        ];
    }

    /**
     * @param $loggable
     * @param array $events
     * @param string $identityAddress
     * @return array<int, EventLog>
     */
    private function createLogs($loggable, array $events, string $identityAddress): array
    {
        return array_map(fn (string $event) => $loggable->logs()->create([
            'event' => $event,
            'data' => [],
            'identity_address' => $identityAddress,
        ]), $events);
    }
}
