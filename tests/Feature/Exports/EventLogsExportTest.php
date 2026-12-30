<?php

namespace Tests\Feature\Exports;

use App\Exports\EventLogsExport;
use App\Models\Employee;
use App\Models\Fund;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\BaseExport;
use Tests\Traits\MakesTestFunds;
use Tests\Traits\MakesTestOrganizations;
use Throwable;

class EventLogsExportTest extends TestCase
{
    use BaseExport;
    use MakesTestFunds;
    use DatabaseTransactions;
    use MakesTestOrganizations;

    /**
     * @var string
     */
    protected string $apiExportUrl = '/api/v1/platform/organizations/%s/logs/export';

    /**
     * @throws Throwable
     * @return void
     */
    public function testEventLogsExport(): void
    {
        $identity = $this->makeIdentity($this->makeUniqueEmail());
        $organization = $this->makeTestOrganization($identity);
        $roles = Role::pluck('id')->toArray();

        // create base employee (using it we will create new employee by api call)
        $employee = $organization->addEmployee($this->makeIdentity($this->makeUniqueEmail()), $roles);

        // create new employee by api call to create log with base employee
        $newEmployee = $this->apiMakeEmployee($organization, [
            'email' => $this->makeUniqueEmail(),
            'roles' => $roles,
        ], $employee->identity);

        $apiHeaders = $this->makeApiHeaders($this->makeIdentityProxy($organization->identity));

        $baseQuery = [
            'data_format' => 'csv',
            'q' => $employee->identity->email,
            'loggable' => ['fund', 'bank_connection', 'employees'],
        ];

        // Assert export without fields - must be all fields by default
        $response = $this->getJson(
            sprintf($this->apiExportUrl, $organization->id) . '?' . http_build_query($baseQuery),
            $apiHeaders
        );

        $fields = Arr::pluck(EventLogsExport::getExportFields(), 'name');
        $this->assertExportedData($response, $employee, $newEmployee, $fields);

        // Assert with passed all fields
        $url = sprintf($this->apiExportUrl, $organization->id) . '?' . http_build_query([
            ...$baseQuery,
            'fields' => EventLogsExport::getExportFieldsRaw(),
        ]);

        $response = $this->getJson($url, $apiHeaders);
        $this->assertExportedData($response, $employee, $newEmployee, $fields);

        // Assert specific fields
        $url = sprintf($this->apiExportUrl, $organization->id) . '?' . http_build_query([
            ...$baseQuery,
            'fields' => ['created_at', 'loggable', 'event', 'identity_email'],
        ]);

        $response = $this->getJson($url, $apiHeaders);

        $this->assertExportedData($response, $employee, $newEmployee, [
            EventLogsExport::trans('created_at'),
            EventLogsExport::trans('loggable'),
            EventLogsExport::trans('event'),
            EventLogsExport::trans('identity_email'),
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testEventLogsExportHidesBackofficeAddressFromEmployeesWhoCannotManageFunds(): void
    {
        $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()));
        $fund = $this->makeTestFund($organization, ['name' => 'Test fund']);
        $viewer = $this->makeTestEmployeeWithPermissions($organization, [Permission::VIEW_FUNDS]);

        $fund->log(Fund::EVENT_BACKOFFICE_API_ADDRESS_ADDED, ['fund' => $fund], [
            'old_value' => null,
            'value' => 'https://backoffice.example.com',
        ]);

        $ownerRows = $this->exportEventLogRows($organization, $organization->identity, ['fund']);
        $viewerRows = $this->exportEventLogRows($organization, $viewer->identity, ['fund']);

        $this->assertCount(2, $ownerRows);
        $this->assertCount(2, $viewerRows);

        $this->assertStringContainsString('https://backoffice.example.com', $ownerRows[1][1]);

        $this->assertNotEmpty($viewerRows[1][1]);
        $this->assertStringNotContainsString('backoffice.example.com', implode(' ', $viewerRows[1]));
    }

    /**
     * @param Organization $organization
     * @param Identity $identity
     * @param array $loggable
     * @return array
     */
    protected function exportEventLogRows(Organization $organization, Identity $identity, array $loggable): array
    {
        $url = sprintf($this->apiExportUrl, $organization->id) . '?' . http_build_query([
            'data_format' => 'csv',
            'loggable' => $loggable,
            'fields' => ['loggable', 'event'],
        ]);

        return $this->assertCsvExportResponse($this->getJson($url, $this->makeApiHeaders($identity)));
    }

    /**
     * @param TestResponse $response
     * @param Employee $employee
     * @param Employee $newEmployee
     * @param array $fields
     * @return void
     */
    protected function assertExportedData(
        TestResponse $response,
        Employee $employee,
        Employee $newEmployee,
        array $fields
    ): void {
        $rows = $this->assertCsvExportResponse($response);

        $this->assertExportHeaders($rows, $fields);
        $this->assertStringContainsString("#$newEmployee->id", $rows[1][1]);
        $this->assertStringContainsString($newEmployee->identity->email, $rows[1][2]);
        $this->assertExportCell($rows, $employee->identity->email, 3);
    }
}
