<?php

namespace Tests\Feature\EventLogs;

use App\Models\Employee;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\TestsEventLogs;

class EmployeeEventLogsTest extends TestCase
{
    use TestsEventLogs;
    use DatabaseTransactions;
    use MakesTestOrganizations;

    /**
     * @return void
     */
    public function testEmployeeCreatedLogListsTheRoles(): void
    {
        $organization = $this->makeEventLogOrganization();
        $lastLogId = $this->getLastEventLogId();
        $email = $this->makeUniqueEmail();

        $employee = $this->apiMakeEmployee($organization, [
            'email' => $email,
            'roles' => $this->getRoleIds(['finance', 'validation']),
        ], $organization->identity);

        $rows = $this->assertOrganizationEventLogRows(
            ['created'],
            $organization,
            $organization->identity,
            ['employees'],
            $lastLogId,
        );

        $data = $this->getEventLogRowsData($rows)[0];

        $this->assertSame($email, $data['employee_email']);
        $this->assertSame($organization->name, $data['organization_name']);
        $this->assertSame($this->getRoleNames($employee), $data['employee_roles']);
        $this->assertStringContainsString($this->getRoleName('finance'), $data['employee_roles']);
        $this->assertStringContainsString($this->getRoleName('validation'), $data['employee_roles']);
    }

    /**
     * @return void
     */
    public function testEmployeeCreatedLogWithoutRoles(): void
    {
        $organization = $this->makeEventLogOrganization();
        $lastLogId = $this->getLastEventLogId();
        $email = $this->makeUniqueEmail();

        $organization->addEmployee($this->makeIdentity($email));

        $rows = $this->assertOrganizationEventLogRows(
            ['created'],
            $organization,
            $organization->identity,
            ['employees'],
            $lastLogId,
        );

        $data = $this->getEventLogRowsData($rows)[0];

        $this->assertSame($email, $data['employee_email']);
        $this->assertEmpty($data['employee_roles']);
    }

    /**
     * @return void
     */
    public function testEmployeeUpdatedLogListsAddedAndRemovedRoles(): void
    {
        $organization = $this->makeEventLogOrganization();
        $email = $this->makeUniqueEmail();
        $employee = $organization->addEmployee($this->makeIdentity($email), $this->getRoleIds(['finance']));
        $lastLogId = $this->getLastEventLogId();

        // role added
        $this->updateEmployeeRoles($organization, $employee, ['finance', 'validation']);

        // role removed
        $this->updateEmployeeRoles($organization, $employee, ['validation']);

        // one role added and another one removed
        $this->updateEmployeeRoles($organization, $employee, ['finance']);

        // the same roles are not logged
        $this->updateEmployeeRoles($organization, $employee, ['finance']);

        $rows = $this->assertOrganizationEventLogRows(
            ['updated', 'updated', 'updated'],
            $organization,
            $organization->identity,
            ['employees'],
            $lastLogId,
        );

        $finance = $this->getRoleName('finance');
        $validation = $this->getRoleName('validation');

        $this->assertSame([
            [$email, $validation, ''],
            [$email, '', $finance],
            [$email, $finance, $validation],
        ], $this->getEventLogRowsData($rows)->map(fn (array $data) => [
            $data['employee_email'],
            $data['employee_roles_assigned'],
            $data['employee_roles_removed'],
        ])->toArray());
    }

    /**
     * @return void
     */
    public function testEmployeeDeletedLogListsTheRolesAndStaysVisible(): void
    {
        $organization = $this->makeEventLogOrganization();
        $email = $this->makeUniqueEmail();
        $employee = $organization->addEmployee($this->makeIdentity($email), $this->getRoleIds(['finance']));
        $withoutRoles = $organization->addEmployee($this->makeIdentity($this->makeUniqueEmail()));
        $lastLogId = $this->getLastEventLogId();

        $this->deleteEmployee($organization, $employee);
        $this->deleteEmployee($organization, $withoutRoles);

        $this->assertSoftDeleted($employee);

        $rows = $this->assertOrganizationEventLogRows(
            ['deleted', 'deleted'],
            $organization,
            $organization->identity,
            ['employees'],
            $lastLogId,
        );

        $data = $this->getEventLogRowsData($rows);

        $this->assertSame([$email, $withoutRoles->identity->email], $data->pluck('employee_email')->toArray());
        $this->assertSame($this->getRoleName('finance'), $data[0]['employee_roles']);
        $this->assertEmpty($data[1]['employee_roles']);

        // the row of the removed employee still links to the employees page
        $this->assertStringContainsString("#$employee->id", $rows[0]['loggable_locale']);
        $this->assertStringContainsString("/organizations/$organization->id/employees", $rows[0]['loggable_locale']);
    }

    /**
     * @return void
     */
    public function testLogsOfRemovedEmployeeStayVisible(): void
    {
        $organization = $this->makeEventLogOrganization();
        $lastLogId = $this->getLastEventLogId();
        $email = $this->makeUniqueEmail();

        $employee = $organization->addEmployee($this->makeIdentity($email), $this->getRoleIds(['finance']));
        $this->updateEmployeeRoles($organization, $employee, ['validation']);
        $this->deleteEmployee($organization, $employee);

        $rows = $this->getEventLogRows($organization, $organization->identity, ['employees'], $lastLogId);

        $this->assertSame(['created', 'updated', 'deleted'], $rows->pluck('event')->toArray());
    }

    /**
     * @return Organization
     */
    protected function makeEventLogOrganization(): Organization
    {
        return $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()), [
            'name' => 'Test organization',
        ]);
    }

    /**
     * @param array $keys
     * @return array
     */
    protected function getRoleIds(array $keys): array
    {
        return array_map(fn (string $key) => Role::where('key', $key)->firstOrFail()->id, $keys);
    }

    /**
     * @param string $key
     * @return string
     */
    protected function getRoleName(string $key): string
    {
        return Role::where('key', $key)->firstOrFail()->name;
    }

    /**
     * @param Employee $employee
     * @return string
     */
    protected function getRoleNames(Employee $employee): string
    {
        return $employee->roles->pluck('name')->join(', ');
    }

    /**
     * @param Organization $organization
     * @param Employee $employee
     * @param array $roles
     * @return void
     */
    protected function updateEmployeeRoles(Organization $organization, Employee $employee, array $roles): void
    {
        $this->patchJson(
            "/api/v1/platform/organizations/$organization->id/employees/$employee->id",
            ['roles' => $this->getRoleIds($roles)],
            $this->makeApiHeaders($organization->identity),
        )->assertSuccessful();
    }

    /**
     * @param Organization $organization
     * @param Employee $employee
     * @param Identity|null $identity
     * @return void
     */
    protected function deleteEmployee(Organization $organization, Employee $employee, ?Identity $identity = null): void
    {
        $this->deleteJson(
            "/api/v1/platform/organizations/$organization->id/employees/$employee->id",
            [],
            $this->makeApiHeaders($identity ?: $organization->identity),
        )->assertSuccessful();
    }
}
