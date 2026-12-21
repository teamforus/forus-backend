<?php

namespace App\Policies;

use App\Models\Identity;
use App\Models\Implementation;
use App\Models\ImplementationSocialMedia;
use App\Models\Organization;
use App\Models\Permission;
use Illuminate\Auth\Access\HandlesAuthorization;

class ImplementationPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view any implementations public data.
     *
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function viewAnyPublic(Identity $identity, Organization $organization): bool
    {
        return $organization->identityCan($identity, [
            Permission::MANAGE_IMPLEMENTATION,
            Permission::MANAGE_IMPLEMENTATION_CMS,
            Permission::VIEW_IMPLEMENTATIONS,
        ], false);
    }

    /**
     * Determine whether the user can view any implementations.
     *
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function viewAny(Identity $identity, Organization $organization): bool
    {
        return $organization->identityCan($identity, [
            Permission::MANAGE_IMPLEMENTATION, Permission::MANAGE_IMPLEMENTATION_CMS,
        ], false);
    }

    /**
     * Determine whether the user can view the implementation.
     *
     * @param Identity $identity
     * @param Implementation $implementation
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function view(
        Identity $identity,
        Implementation $implementation,
        Organization $organization
    ): bool {
        if (!$this->checkIntegrity($implementation, $organization)) {
            return false;
        }

        return $organization->identityCan($identity, [
            Permission::MANAGE_IMPLEMENTATION, Permission::MANAGE_IMPLEMENTATION_CMS,
        ], false);
    }

    /**
     * Determine whether the user can update the implementation CMS.
     *
     * @param Identity $identity
     * @param Implementation $implementation
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function updateCMS(
        Identity $identity,
        Implementation $implementation,
        Organization $organization
    ): bool {
        return $this->canManageCMS($identity, $implementation, $organization);
    }

    /**
     * Determine whether the user can manage the implementation's social media record.
     *
     * @param Identity $identity
     * @param Implementation $implementation
     * @param Organization $organization
     * @param ImplementationSocialMedia $socialMedia
     * @return bool
     * @noinspection PhpUnused
     */
    public function updateCMSSocialMedia(
        Identity $identity,
        Implementation $implementation,
        Organization $organization,
        ImplementationSocialMedia $socialMedia,
    ): bool {
        return $socialMedia->implementation_id === $implementation->id &&
            $this->canManageCMS($identity, $implementation, $organization);
    }

    /**
     * Determine whether the user can update the implementation.
     *
     * @param Identity $identity
     * @param Implementation $implementation
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function updateEmail(
        Identity $identity,
        Implementation $implementation,
        Organization $organization
    ): bool {
        if (!$this->checkIntegrity($implementation, $organization)) {
            return false;
        }

        return $organization->identityCan($identity, Permission::MANAGE_IMPLEMENTATION);
    }

    /**
     * Determine whether the user can update the implementation.
     *
     * @param Identity $identity
     * @param Implementation $implementation
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function updateEmailBranding(
        Identity $identity,
        Implementation $implementation,
        Organization $organization
    ): bool {
        if (!$this->checkIntegrity($implementation, $organization)) {
            return false;
        }

        return $organization->identityCan($identity, Permission::MANAGE_IMPLEMENTATION_CMS);
    }

    /**
     * Determine whether the user can update the implementation.
     *
     * @param Identity $identity
     * @param Implementation $implementation
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function updateDigiD(
        Identity $identity,
        Implementation $implementation,
        Organization $organization
    ): bool {
        if (!$this->checkIntegrity($implementation, $organization)) {
            return false;
        }

        return $organization->identityCan($identity, Permission::MANAGE_IMPLEMENTATION);
    }

    /**
     * Determine whether the user can update the implementation auth page.
     *
     * @param Identity $identity
     * @param Implementation $implementation
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function updateAuthPage(
        Identity $identity,
        Implementation $implementation,
        Organization $organization
    ): bool {
        if (!$this->checkIntegrity($implementation, $organization)) {
            return false;
        }

        return $organization->identityCan($identity, Permission::MANAGE_IMPLEMENTATION_CMS);
    }

    /**
     * @param Identity $identity
     * @param Implementation $implementation
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function updatePreChecks(
        Identity $identity,
        Implementation $implementation,
        Organization $organization,
    ): bool {
        if (!$this->checkIntegrity($implementation, $organization)) {
            return false;
        }

        return $organization->identityCan($identity, Permission::MANAGE_IMPLEMENTATION) && $organization->allow_pre_checks;
    }

    /**
     * @param Identity $identity
     * @param Implementation $implementation
     * @param Organization $organization
     * @return bool
     */
    private function canManageCMS(Identity $identity, Implementation $implementation, Organization $organization): bool
    {
        return $this->checkIntegrity($implementation, $organization) &&
            $organization->identityCan($identity, Permission::MANAGE_IMPLEMENTATION_CMS);
    }

    /**
     * @param Implementation $implementation
     * @param Organization $organization
     * @return bool
     */
    private function checkIntegrity(
        Implementation $implementation,
        Organization $organization
    ): bool {
        return $implementation->organization_id === $organization->id;
    }
}
