<?php

namespace Tests\Traits;

use App\Models\BusinessType;
use App\Models\Employee;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Role;

trait MakesTestOrganizations
{
    /**
     * @param Identity $identity
     * @param array $organizationData
     * @return Organization
     */
    public function makeTestProviderOrganization(Identity $identity, array $organizationData = []): Organization
    {
        $organization = $this->makeTestOrganization($identity, [
            'reservations_enabled' => true,
            'reservation_allow_extra_payments' => true,
            ...$organizationData,
        ]);

        return $organization->refresh();
    }

    /**
     * @return Organization
     */
    protected function makeTestTvsOrganization(): Organization
    {
        return $this->makeTestOrganization($this->makeIdentity(), [
            'bsn_enabled' => true,
            'tvs_digid_config' => $this->makeTestTvsConfig(),
        ]);
    }

    /**
     * @return array
     */
    protected function makeTestTvsConfig(): array
    {
        return [
            'entity_id' => 'https://dv.example.test',
            'service_uuid' => fake()->uuid(),
            'authn_context' => 'test-context',
            'certificate' => 'test-certificate',
            'private_key' => 'test-private-key',
        ];
    }

    /**
     * @param Identity $identity
     * @param array $organizationData
     * @param bool $withEmployee
     * @return Organization
     */
    protected function makeTestOrganization(
        Identity $identity,
        array $organizationData = [],
        bool $withEmployee = true,
    ): Organization {
        $organization = Organization::forceCreate([
            'name' => fake()->text(30),
            'email' => fake()->email(),
            'email_public' => false,
            'phone' => fake()->phoneNumber(),
            'phone_public' => false,
            'website' => fake()->url(),
            'website_public' => false,
            'description' => fake()->text(400),
            'business_type_id' => BusinessType::pluck('id')->random(),
            'btw' => '',
            'iban' => fake()->iban('NL'),
            'identity_address' => $identity->address,
            ...$organizationData,
        ]);

        if ($withEmployee) {
            $organization->addEmployee($identity, Role::pluck('id')->toArray());
        }

        return $organization;
    }

    /**
     * @param Organization $organization
     * @param array $permissions
     * @param Identity|null $identity
     * @return Employee
     */
    protected function makeTestEmployeeWithPermissions(
        Organization $organization,
        array $permissions,
        ?Identity $identity = null,
    ): Employee {
        $role = Role::create(['key' => token_generator()->generate(32)]);
        $role->attachPermissions($permissions);

        return $organization->addEmployee($identity ?? $this->makeIdentity($this->makeUniqueEmail()), [$role->id]);
    }
}
