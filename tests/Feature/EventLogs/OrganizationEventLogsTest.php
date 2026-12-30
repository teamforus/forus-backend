<?php

namespace Tests\Feature\EventLogs;

use App\Models\BusinessType;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Traits\MakesCmsMedia;
use Tests\Traits\MakesTestOrganizations;
use Tests\Traits\TestsEventLogs;
use Throwable;

class OrganizationEventLogsTest extends TestCase
{
    use MakesCmsMedia;
    use TestsEventLogs;
    use DatabaseTransactions;
    use MakesTestOrganizations;

    /**
     * @return void
     */
    public function testUpdateWithoutChangesIsNotLogged(): void
    {
        $organization = $this->makeEventLogOrganization();
        $lastLogId = $this->getLastEventLogId();

        $this->updateOrganization($organization, [
            ...$organization->only([
                'name', 'iban', 'btw', 'email', 'phone', 'website', 'business_type_id',
                'email_public', 'phone_public', 'website_public',
            ]),
            'auth_2fa_policy' => Organization::AUTH_2FA_POLICY_OPTIONAL,
            'auth_2fa_remember_ip' => false,
        ]);

        $this->assertOrganizationEventLogRows([], $organization, $organization->identity, ['organization'], $lastLogId);
    }

    /**
     * @return void
     */
    public function testChangedDetailsAreLogged(): void
    {
        $organization = $this->makeEventLogOrganization();
        $lastLogId = $this->getLastEventLogId();

        $oldIban = $organization->iban;
        $newIban = fake()->iban('NL');
        $oldBusinessType = $organization->business_type;
        $newBusinessType = BusinessType::where('id', '!=', $oldBusinessType->id)->firstOrFail();

        $this->updateOrganization($organization, [
            'name' => 'New name',
            'kvk' => Organization::GENERIC_KVK,
            'iban' => $newIban,
            'btw' => 'NL123456789B01',
            'email' => 'new@example.com',
            'email_public' => true,
            'phone' => '+31 6 87654321',
            'phone_public' => true,
            'website' => 'https://new.example.com',
            'website_public' => true,
            'business_type_id' => $newBusinessType->id,
        ]);

        $rows = $this->assertOrganizationEventLogRows([
            'name_changed',
            'kvk_changed',
            'iban_changed',
            'btw_changed',
            'email_changed',
            'email_public_changed',
            'phone_changed',
            'phone_public_changed',
            'website_changed',
            'website_public_changed',
            'business_type_changed',
        ], $organization, $organization->identity, ['organization'], $lastLogId);

        // each row stores the previous and the new value
        $this->assertSame([
            ['Test organization', 'New name'],
            ['12345678', Organization::GENERIC_KVK],
            [$oldIban, $newIban],
            ['', 'NL123456789B01'],
            ['old@example.com', 'new@example.com'],
            [false, true],
            ['+31 6 12345678', '+31 6 87654321'],
            [false, true],
            ['https://old.example.com', 'https://new.example.com'],
            [false, true],
            [$oldBusinessType->name, $newBusinessType->name],
        ], $this->getEventLogRowsChanges($rows));

        // each row shows who made the change and links to the organization
        $this->assertSame([$organization->identity->email], $rows->pluck('identity_email')->unique()->values()->toArray());
        $this->assertStringContainsString("/organizations/$organization->id/edit", $rows[0]['loggable_locale']);
        $this->assertStringContainsString('New name', $rows[0]['loggable_locale']);
    }

    /**
     * @return void
     */
    public function testOnlyTheChangedFieldIsLogged(): void
    {
        $organization = $this->makeEventLogOrganization();
        $lastLogId = $this->getLastEventLogId();

        $this->updateOrganization($organization, [
            ...$organization->only(['name', 'email', 'website', 'business_type_id']),
            'phone' => '+31 6 87654321',
        ]);

        $rows = $this->assertOrganizationEventLogRows(
            ['phone_changed'],
            $organization,
            $organization->identity,
            ['organization'],
            $lastLogId,
        );

        $this->assertSame([['+31 6 12345678', '+31 6 87654321']], $this->getEventLogRowsChanges($rows));
    }

    /**
     * @return void
     */
    public function testClearedFieldIsLoggedAsEmpty(): void
    {
        $organization = $this->makeEventLogOrganization(['btw' => 'NL123456789B01']);
        $lastLogId = $this->getLastEventLogId();

        $this->updateOrganization($organization, ['btw' => '']);

        $rows = $this->assertOrganizationEventLogRows(
            ['btw_changed'],
            $organization,
            $organization->identity,
            ['organization'],
            $lastLogId,
        );

        [[$oldValue, $value]] = $this->getEventLogRowsChanges($rows);

        $this->assertSame('NL123456789B01', $oldValue);
        $this->assertEmpty($value);
    }

    /**
     * @return void
     */
    public function testChanged2FASettingsAreLogged(): void
    {
        $organization = $this->makeEventLogOrganization(['allow_2fa_restrictions' => true]);
        $lastLogId = $this->getLastEventLogId();

        $this->updateOrganization($organization, [
            'auth_2fa_policy' => Organization::AUTH_2FA_POLICY_REQUIRED,
            'auth_2fa_remember_ip' => true,
            'auth_2fa_restrict_bi_connections' => true,
            'auth_2fa_funds_policy' => Organization::AUTH_2FA_FUNDS_POLICY_RESTRICT,
            'auth_2fa_funds_remember_ip' => false,
            'auth_2fa_funds_restrict_emails' => true,
            'auth_2fa_funds_restrict_auth_sessions' => true,
            'auth_2fa_funds_restrict_reimbursements' => true,
        ]);

        // the owner has no 2FA, so make it optional again (not logged) to read the logs
        $organization->refresh()->update(['auth_2fa_policy' => Organization::AUTH_2FA_POLICY_OPTIONAL]);

        $rows = $this->assertOrganizationEventLogRows([
            'auth_2fa_policy_changed',
            'auth_2fa_remember_ip_changed',
            'auth_2fa_restrict_bi_connections_changed',
            'auth_2fa_funds_policy_changed',
            'auth_2fa_funds_remember_ip_changed',
            'auth_2fa_funds_restrict_emails_changed',
            'auth_2fa_funds_restrict_auth_sessions_changed',
            'auth_2fa_funds_restrict_reimbursements_changed',
        ], $organization, $organization->identity, ['organization'], $lastLogId);

        // each row stores the previous and the new value
        $this->assertSame([
            [Organization::AUTH_2FA_POLICY_OPTIONAL, Organization::AUTH_2FA_POLICY_REQUIRED],
            [false, true],
            [false, true],
            [Organization::AUTH_2FA_FUNDS_POLICY_OPTIONAL, Organization::AUTH_2FA_FUNDS_POLICY_RESTRICT],
            [true, false],
            [false, true],
            [false, true],
            [false, true],
        ], $this->getEventLogRowsChanges($rows));

        // the full event name is stored, the longest ones are longer than 40 characters
        $this->assertDatabaseHas('event_logs', [
            'loggable_id' => $organization->id,
            'loggable_type' => $organization->getMorphClass(),
            'event' => 'auth_2fa_funds_restrict_reimbursements_changed',
        ]);
    }

    /**
     * @throws Throwable
     * @return void
     */
    public function testChangedLogoIsLogged(): void
    {
        $organization = $this->makeEventLogOrganization();
        $lastLogId = $this->getLastEventLogId();

        $this->updateOrganization($organization, [
            'media_uid' => $this->makeMedia('organization_logo', $organization->identity)->uid,
        ]);

        $this->assertOrganizationEventLogRows(
            ['logo_changed'],
            $organization,
            $organization->identity,
            ['organization'],
            $lastLogId,
        );
    }

    /**
     * @return void
     */
    public function testOwnershipTransferIsLogged(): void
    {
        $organization = $this->makeEventLogOrganization();
        $previousOwner = $organization->identity;
        $newOwner = $this->makeIdentity($this->makeUniqueEmail());
        $employee = $organization->addEmployee($newOwner, Role::where('key', 'admin')->pluck('id')->toArray());
        $lastLogId = $this->getLastEventLogId();

        $this->apiTransferOrganizationOwnershipRequest($organization, $employee, $previousOwner)->assertSuccessful();
        $this->assertSame($newOwner->address, $organization->refresh()->identity_address);

        $rows = $this->assertOrganizationEventLogRows(
            ['ownership_transferred'],
            $organization,
            $newOwner,
            ['organization'],
            $lastLogId,
        );

        // the row stores the previous and the new owner
        $this->assertSame([[$previousOwner->email, $newOwner->email]], $this->getEventLogRowsChanges($rows));
    }

    /**
     * @return void
     */
    public function testOwnershipTransferToTheCurrentOwnerIsNotLogged(): void
    {
        $organization = $this->makeEventLogOrganization();
        $employee = $organization->findEmployee($organization->identity_address);
        $lastLogId = $this->getLastEventLogId();

        $this->apiTransferOrganizationOwnershipRequest($organization, $employee, $organization->identity)->assertSuccessful();

        $this->assertOrganizationEventLogRows([], $organization, $organization->identity, ['organization'], $lastLogId);
    }

    /**
     * @return void
     */
    public function testOrganizationLogsRequireManageOrganizationPermission(): void
    {
        $organization = $this->makeEventLogOrganization();
        $otherOrganization = $this->makeEventLogOrganization();
        $lastLogId = $this->getLastEventLogId();

        $manager = $this->makeTestEmployeeWithPermissions($organization, [Permission::MANAGE_ORGANIZATION]);
        $viewer = $this->makeTestEmployeeWithPermissions($organization, [Permission::VIEW_FUNDS]);

        $this->updateOrganization($organization, ['phone' => '+31 6 87654321']);

        $loggable = ['organization'];

        $this->assertCount(1, $this->getEventLogRows($organization, $organization->identity, $loggable, $lastLogId));
        $this->assertCount(1, $this->getEventLogRows($organization, $manager->identity, $loggable, $lastLogId));
        $this->assertCount(0, $this->getEventLogRows($organization, $viewer->identity, $loggable, $lastLogId));

        // rows of another organization are not visible
        $this->assertCount(0, $this->getEventLogRows($otherOrganization, $otherOrganization->identity, $loggable, $lastLogId));
    }

    /**
     * @param array $organizationData
     * @return Organization
     */
    protected function makeEventLogOrganization(array $organizationData = []): Organization
    {
        $organization = $this->makeTestOrganization($this->makeIdentity($this->makeUniqueEmail()), [
            'name' => 'Test organization',
            'kvk' => '12345678',
            'email' => 'old@example.com',
            'phone' => '+31 6 12345678',
            'website' => 'https://old.example.com',
            ...$organizationData,
        ]);

        return $organization->refresh();
    }

    /**
     * @param Organization $organization
     * @param array $data
     * @return void
     */
    protected function updateOrganization(Organization $organization, array $data): void
    {
        $this->patchJson(
            "/api/v1/platform/organizations/$organization->id",
            $data,
            $this->makeApiHeaders($organization->identity),
        )->assertSuccessful();
    }
}
