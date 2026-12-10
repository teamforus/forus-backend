<?php

namespace App\Modules\VoucherPass\Policies;

use App\Models\Identity;
use App\Models\Organization;
use App\Models\Permission;
use App\Modules\VoucherPass\Models\VoucherPass;

class VoucherPassPolicy
{
    /**
     * @param Identity $identity
     * @return bool
     */
    public function viewAnyRequester(Identity $identity): bool
    {
        return $identity->exists;
    }

    /**
     * @param Identity $identity
     * @param VoucherPass $pass
     * @return bool
     */
    public function viewRequester(Identity $identity, VoucherPass $pass): bool
    {
        return $this->isOwnerOrRecipient($identity, $pass);
    }

    /**
     * @param Identity $identity
     * @param VoucherPass $pass
     * @return bool
     */
    public function updateOwnerDeactivation(Identity $identity, VoucherPass $pass): bool
    {
        return $pass->owner_identity_id === $identity->id && $pass->state === VoucherPass::STATE_ACTIVE;
    }

    /**
     * @param Identity $identity
     * @param VoucherPass $pass
     * @return bool
     */
    public function viewVouchersRequester(Identity $identity, VoucherPass $pass): bool
    {
        return $this->viewContentRequester($identity, $pass);
    }

    /**
     * @param Identity $identity
     * @param VoucherPass $pass
     * @return bool
     */
    public function viewTransactionsRequester(Identity $identity, VoucherPass $pass): bool
    {
        return $this->viewContentRequester($identity, $pass);
    }

    /**
     * @param Identity $identity
     * @param VoucherPass $pass
     * @return bool
     */
    public function viewContentRequester(Identity $identity, VoucherPass $pass): bool
    {
        return $this->isOwnerOrRecipient($identity, $pass) && $pass->effectiveState() === VoucherPass::STATE_ACTIVE;
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function viewAny(Identity $identity, Organization $organization): bool
    {
        return $this->canManage($identity, $organization);
    }

    /**
     * @param Identity $identity
     * @param VoucherPass $voucherPass
     * @param Organization $organization
     * @return bool
     */
    public function view(Identity $identity, VoucherPass $voucherPass, Organization $organization): bool
    {
        return $voucherPass->organization_id === $organization->id && $this->canManage($identity, $organization);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function create(Identity $identity, Organization $organization): bool
    {
        return $this->canManage($identity, $organization);
    }

    /**
     * @param Identity $identity
     * @param VoucherPass $voucherPass
     * @param Organization $organization
     * @return bool
     */
    public function update(Identity $identity, VoucherPass $voucherPass, Organization $organization): bool
    {
        return $voucherPass->organization_id === $organization->id && $this->canManage($identity, $organization);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    private function canManage(Identity $identity, Organization $organization): bool
    {
        return
            $organization->is_sponsor &&
            $organization->allow_voucher_passes &&
            $organization->allow_profiles &&
            $organization->bsn_enabled &&
            $organization->identityCan($identity, Permission::MANAGE_IDENTITIES);
    }

    /**
     * @param Identity $identity
     * @param VoucherPass $pass
     * @return bool
     */
    private function isOwnerOrRecipient(Identity $identity, VoucherPass $pass): bool
    {
        return $pass->owner_identity_id === $identity->id || $pass->target_identity_id === $identity->id;
    }
}
