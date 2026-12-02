<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\Identity;
use App\Models\Note;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\ProfileBankAccount;
use App\Scopes\Builders\EmployeeQuery;
use App\Scopes\Builders\IdentityQuery;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;

class OrganizationPolicy
{
    use HandlesAuthorization;

    /**
     * @param Identity|null $identity
     * @return bool
     */
    public function viewAny(?Identity $identity): bool
    {
        return !$identity || $identity->exists;
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function show(Identity $identity, Organization $organization): bool
    {
        return $organization->isEmployee($identity);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function showFinances(Identity $identity, Organization $organization): bool
    {
        return $organization->identityCan($identity, Permission::VIEW_FINANCES);
    }

    /**
     * @param Identity $identity
     * @return bool
     */
    public function store(Identity $identity): bool
    {
        return $identity->exists && !$identity->isManagedByIdentityProvider();
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function update(Identity $identity, Organization $organization): bool
    {
        return $organization->identityCan($identity, Permission::MANAGE_ORGANIZATION);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function updateIban(Identity $identity, Organization $organization): bool
    {
        return $this->update($identity, $organization) && $organization->isOwner($identity);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function updateAutoAllowReservations(Identity $identity, Organization $organization): bool
    {
        return $organization->isOwner($identity);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function listSponsorProviders(Identity $identity, Organization $organization): bool
    {
        return $organization->identityCan($identity, [
            Permission::MANAGE_PROVIDERS, Permission::VIEW_FINANCES,
        ], false);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @param Organization $provider
     * @return bool
     * @noinspection PhpUnused
     */
    public function viewSponsorProvider(
        Identity $identity,
        Organization $organization,
        Organization $provider
    ): bool {
        return $organization->whereHas('funds.providers', function (Builder $builder) use ($provider) {
            $builder->where('organization_id', $provider->id);
        })->exists() && $this->listSponsorProviders($identity, $organization);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @param int $employeeId
     * @return bool
     * @noinspection PhpUnused
     */
    public function transferOwnership(Identity $identity, Organization $organization, int $employeeId): bool
    {
        if (!$organization->isOwner($identity)) {
            return false;
        }

        /** @var Employee|null $employee */
        $employee = $organization->employeesOfRoleQuery('admin')->find($employeeId);

        return $employee && !$employee->identity->isManagedByIdentityProvider();
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function showFeatures(Identity $identity, Organization $organization): bool
    {
        return EmployeeQuery::whereCanViewOrganizationFeatures(Employee::query(), $organization->id, $identity->address)->exists();
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function indexSponsorIdentities(Identity $identity, Organization $organization): bool
    {
        return $organization->identityCan($identity, [
            Permission::VIEW_IDENTITIES, Permission::MANAGE_IDENTITIES,
        ], false);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function storeSponsorIdentities(
        Identity $identity,
        Organization $organization,
    ): bool {
        return
            $organization->allow_profiles_create &&
            $organization->identityCan($identity, Permission::MANAGE_IDENTITIES);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @param Identity $sponsorIdentity
     * @return bool
     */
    public function showSponsorIdentities(
        Identity $identity,
        Organization $organization,
        Identity $sponsorIdentity,
    ): bool {
        return
            $this->organizationHasAccessToSponsorIdentity($organization, $sponsorIdentity) &&
            $organization->identityCan($identity, [Permission::VIEW_IDENTITIES, Permission::MANAGE_IDENTITIES], false);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @param Identity $sponsorIdentity
     * @return bool
     */
    public function updateSponsorIdentities(
        Identity $identity,
        Organization $organization,
        Identity $sponsorIdentity,
    ): bool {
        return
            $this->organizationHasAccessToSponsorIdentity($organization, $sponsorIdentity) &&
            $organization->identityCan($identity, [Permission::MANAGE_IDENTITIES]);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @param Identity $sponsorIdentity
     * @param ProfileBankAccount $profileBankAccount
     * @return bool
     */
    public function updateSponsorIdentitiesBankAccounts(
        Identity $identity,
        Organization $organization,
        Identity $sponsorIdentity,
        ProfileBankAccount $profileBankAccount,
    ): bool {
        return
            $this->organizationHasAccessToSponsorIdentity($organization, $sponsorIdentity) &&
            $organization->identityCan($identity, [Permission::MANAGE_IDENTITIES]) &&
            $profileBankAccount->profile->organization_id === $organization->id &&
            $profileBankAccount->profile->identity_id === $sponsorIdentity->id;
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @param Identity $sponsorIdentity
     * @return Response|bool
     */
    public function viewPersonBSNData(
        Identity $identity,
        Organization $organization,
        Identity $sponsorIdentity,
    ): Response|bool {
        if (!$organization->identityCan($identity, [
            Permission::VIEW_IDENTITIES,
            Permission::MANAGE_IDENTITIES,
            Permission::VIEW_PERSON_BSN_DATA,
        ], false)) {
            return $this->deny(__('policies.identities.invalid_permissions'));
        }

        if (!$sponsorIdentity->bsn) {
            return $this->deny(__('policies.identities.bsn_is_unknown'));
        }

        if (!$organization->bsn_enabled) {
            return $this->deny(__('policies.identities.bsn_not_enabled'));
        }

        if (!$organization->hasIConnectApiOin()) {
            return $this->deny(__('policies.identities.person_bsn_api_not_available'));
        }

        return $this->organizationHasAccessToSponsorIdentity($organization, $sponsorIdentity);
    }

    /**
     * Determine whether the user can view identity notes.
     *
     * @param Identity $identity
     * @param Organization $organization
     * @param Identity $sponsorIdentity
     * @return bool
     */
    public function viewAnyIdentityNoteAsSponsor(
        Identity $identity,
        Organization $organization,
        Identity $sponsorIdentity,
    ): bool {
        return
            $this->organizationHasAccessToSponsorIdentity($organization, $sponsorIdentity) &&
            $organization->identityCan($identity, [
                Permission::VIEW_IDENTITIES, Permission::MANAGE_IDENTITIES,
            ], false);
    }

    /**
     * Determine whether the user can store identity note.
     *
     * @param Identity $identity
     * @param Organization $organization
     * @param Identity $sponsorIdentity
     * @return bool
     */
    public function storeIdentityNoteAsSponsor(
        Identity $identity,
        Organization $organization,
        Identity $sponsorIdentity,
    ): bool {
        return
            $this->organizationHasAccessToSponsorIdentity($organization, $sponsorIdentity) &&
            $organization->identityCan($identity, [
                Permission::VIEW_IDENTITIES, Permission::MANAGE_IDENTITIES,
            ], false);
    }

    /**
     * Determine whether the user can delete identity note.
     *
     * @param Identity $identity
     * @param Organization $organization
     * @param Identity $sponsorIdentity
     * @param Note $note
     * @return bool
     */
    public function destroyIdentityNoteAsSponsor(
        Identity $identity,
        Organization $organization,
        Identity $sponsorIdentity,
        Note $note
    ): bool {
        return
            $this->organizationHasAccessToSponsorIdentity($organization, $sponsorIdentity) &&
            $note->employee?->identity_address === $identity->address &&
            $organization->identityCan($identity, [
                Permission::VIEW_IDENTITIES, Permission::MANAGE_IDENTITIES,
            ], false);
    }

    /**
     * @param Organization $organization
     * @param Identity $sponsorIdentity
     * @return bool
     */
    protected function organizationHasAccessToSponsorIdentity(
        Organization $organization,
        Identity $sponsorIdentity,
    ): bool {
        return IdentityQuery::relatedToOrganization(Identity::query()->where([
            'id' => $sponsorIdentity->id,
        ]), $organization->id)->exists();
    }
}
