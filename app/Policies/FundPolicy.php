<?php

namespace App\Policies;

use App\Models\Fund;
use App\Models\FundConfig;
use App\Models\FundCriterion;
use App\Models\FundRequestMember;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Profile;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

class FundPolicy
{
    use HandlesAuthorization;

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function viewAny(Identity $identity, Organization $organization): bool
    {
        return $organization->identityCan($identity, [
            Permission::VIEW_FUNDS,
            Permission::MANAGE_FUNDS,
            Permission::MANAGE_PAYOUTS,
            Permission::VIEW_IDENTITIES,
            Permission::MANAGE_IDENTITIES,
            Permission::VIEW_FINANCES,
        ], false);
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @return bool
     */
    public function store(Identity $identity, Organization $organization): bool
    {
        return $organization->identityCan($identity, Permission::MANAGE_FUNDS);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     */
    public function show(Identity $identity, Fund $fund, Organization $organization): bool
    {
        if ($fund->organization_id !== $organization->id) {
            return false;
        }

        return $fund->public || $fund->organization->identityCan($identity, [
            Permission::MANAGE_FUNDS, Permission::VIEW_FINANCES, Permission::VIEW_FUNDS,
        ], false);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function showIdentities(Identity $identity, Fund $fund, Organization $organization): bool
    {
        if ($fund->organization_id !== $organization->id) {
            return false;
        }

        return $fund->organization->identityCan($identity, Permission::MANAGE_VOUCHERS);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function viewIdentitiesSponsor(
        Identity $identity,
        Fund $fund,
        Organization $organization
    ): bool {
        if ($fund->organization_id !== $organization->id) {
            return false;
        }

        return $fund->organization->identityCan($identity, [
            Permission::MANAGE_IMPLEMENTATION_NOTIFICATIONS,
            Permission::VIEW_IDENTITIES,
            Permission::MANAGE_IDENTITIES,
        ], false);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @param Identity $fundIdentity
     * @return bool
     * @noinspection PhpUnused
     */
    public function showIdentitySponsor(
        Identity $identity,
        Fund $fund,
        Organization $organization,
        Identity $fundIdentity
    ): bool {
        return
            $this->viewIdentitiesSponsor($identity, $fund, $organization) &&
            $fund->activeIdentityQuery()->where('id', $fundIdentity->id)->exists();
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function sendIdentityNotifications(
        Identity $identity,
        Fund $fund,
        Organization $organization
    ): bool {
        if ($fund->organization_id !== $organization->id) {
            return false;
        }

        if (!$fund->organization->allow_custom_fund_notifications) {
            return false;
        }

        return $fund->organization->identityCan($identity, Permission::MANAGE_IMPLEMENTATION_NOTIFICATIONS);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function topUp(Identity $identity, Fund $fund, Organization $organization): Response|bool
    {
        $hasPermission = $this->show($identity, $fund, $organization);
        $bankConnection = $organization->bank_connection_active;

        if (!$fund->isConfigured()) {
            return false;
        }

        if (!$bankConnection || ($bankConnection->bank->isBunq() && !$bankConnection->useContext())) {
            return $this->deny('Bank connection invalid or expired.', 403);
        }

        if ($fund->external) {
            return $this->deny('Top-up not allowed for external funds', 403);
        }

        return $hasPermission;
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     */
    public function update(Identity $identity, Fund $fund, Organization $organization): bool
    {
        if ($fund->organization_id !== $organization->id) {
            return false;
        }

        return $fund->organization->identityCan($identity, Permission::MANAGE_FUNDS);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     */
    public function updateTexts(Identity $identity, Fund $fund, Organization $organization): bool
    {
        if ($fund->organization_id !== $organization->id) {
            return false;
        }

        return $fund->organization->identityCan($identity, Permission::MANAGE_FUND_TEXTS);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function archive(Identity $identity, Fund $fund, Organization $organization): bool
    {
        return !$fund->isArchived() && $fund->isClosed() && $this->update($identity, $fund, $organization);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function unarchive(Identity $identity, Fund $fund, Organization $organization): bool
    {
        return $fund->archived && $this->update($identity, $fund, $organization);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function updateBackoffice(Identity $identity, Fund $fund, Organization $organization): bool
    {
        return $organization->backoffice_available &&
            !$fund->external &&
            $fund->isConfigured() &&
            $this->update($identity, $fund, $organization);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @return Response|bool
     */
    public function check(Identity $identity, Fund $fund): Response|bool
    {
        if ($fund->getImplementation()?->digid_required && $fund->identityRequireBsnConfirmation($identity)) {
            return $this->deny('BSN session expired, please sign-in again.');
        }

        return $fund->isConfigured();
    }

    /**
     *
     * @param Identity $identity
     * @param Fund $fund
     * @param string|null $logScope from where the policy is called
     * @param CarbonImmutable|null $referenceDate
     * @return Response|bool
     */
    public function apply(
        Identity $identity,
        Fund $fund,
        ?string $logScope,
        ?CarbonImmutable $referenceDate = null,
    ): Response|bool {
        if ($fund->blocksOrdinaryApplication()) {
            return false;
        }

        $restrictions = $this->checkAwardRestrictions($identity, $fund, $logScope);

        if ($restrictions !== true) {
            return $restrictions;
        }

        $referenceDate ??= $fund->effectiveReferenceDate();

        $criteria = $fund->awardCriteria();
        $keys = $criteria->flatMap(fn (FundCriterion $criterion) => $criterion->recordKeys());
        $values = $fund->getTrustedRecordOfTypes($identity, $keys->all());

        if (!$criteria->every(fn (FundCriterion $criterion) => $criterion->isSatisfiedBy($values, $referenceDate))) {
            return $this->deny(__('fund.unmet_criteria'));
        }

        return true;
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Profile $profile
     * @param CarbonImmutable $referenceDate
     * @param string|null $logScope
     * @return Response|bool
     */
    public function applyFromProfile(
        Identity $identity,
        Fund $fund,
        Profile $profile,
        CarbonImmutable $referenceDate,
        ?string $logScope = null,
    ): Response|bool {
        if ($profile->identity_id !== $identity->id || $profile->organization_id !== $fund->organization_id) {
            return false;
        }

        if (!$profile->requester_import_rows()->where('organization_id', $fund->organization_id)->exists()) {
            return false;
        }

        if ($fund->fund_config?->isPayoutOutcome()) {
            return $this->deny(__('fund.profile_payout_not_supported'));
        }

        $restrictions = $this->checkAwardRestrictions($identity, $fund, $logScope, fromProfile: true);

        if ($restrictions !== true) {
            return $restrictions;
        }

        return $fund->checkProfileCriteria($profile, $referenceDate) ?: $this->deny(__('fund.unmet_criteria'));
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function showFinances(Identity $identity, Fund $fund, Organization $organization): bool
    {
        if ($fund->organization_id !== $organization->id) {
            return false;
        }

        if (!$fund->isConfigured()) {
            return false;
        }

        return $fund->public ||
            $fund->organization->identityCan($identity, Permission::VIEW_FINANCES);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     * @noinspection PhpUnused
     */
    public function manageVouchers(Identity $identity, Fund $fund, Organization $organization): bool
    {
        if ($fund->organization_id !== $organization->id) {
            return false;
        }

        if (!$fund->isConfigured()) {
            return false;
        }

        return $fund->organization->identityCan($identity, Permission::MANAGE_VOUCHERS);
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @param Organization $organization
     * @return bool
     */
    public function destroy(Identity $identity, Fund $fund, Organization $organization): bool
    {
        if ($fund->organization_id !== $organization->id) {
            return false;
        }

        return
            $organization->identityCan($identity, Permission::MANAGE_FUNDS) &&
            $fund->state === Fund::STATE_WAITING;
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @return bool
     * @noinspection PhpUnused
     */
    public function idealRequest(Identity $identity, Fund $fund): bool
    {
        return $identity->exists && $fund->public;
    }

    /**
     * @param Identity $identity
     * @param Fund $fund
     * @return string|null
     */
    public function viewPersonBsnApiRecords(Identity $identity, Fund $fund): ?string
    {
        return
            $identity->bsn &&
            $fund->isConfigured() &&
            $fund->organization->bsn_enabled &&
            !$fund->usesHouseholdForm() &&
            $fund->fund_config->allow_fund_request_prefill &&
            $fund->organization->hasIConnectApiOin();
    }

    /**
     * Check all household members before issuing vouchers. New identities have no existing vouchers.
     *
     * @internal
     * @param Fund $fund
     * @param array<string, Identity|null> $identities
     * @throws ValidationException
     * @return array<string, Response|bool>
     */
    public function householdAwardRestrictions(Fund $fund, array $identities): array
    {
        if (
            $fund->fund_config?->outcome_type !== FundConfig::OUTCOME_TYPE_VOUCHER ||
            $fund->fund_config->partner_deny || $fund->checksPartnerBackoffice()
        ) {
            throw ValidationException::withMessages(['fund' => trans('validation.fund_request.household_fund')]);
        }

        $existing = new Collection(array_values(array_filter($identities)));
        $existing->loadMissing('identity_provider_managed_membership');

        $issued = $existing->isEmpty() ? [] : $fund->unexpiredVouchersQuery()
            ->whereIn('identity_id', $existing->modelKeys())
            ->orderBy('id')
            ->pluck('identity_id')
            ->all();

        return array_map(function (?Identity $identity) use ($fund, $issued) {
            return $this->checkAwardRestrictions($identity, $fund, null, issuedIdentityIds: $issued);
        }, $identities);
    }

    /**
     * @param Identity|null $identity
     * @param Fund $fund
     * @param string|null $logScope
     * @param bool $fromProfile
     * @param int[]|null $issuedIdentityIds
     * @return Response|bool
     */
    private function checkAwardRestrictions(
        ?Identity $identity,
        Fund $fund,
        ?string $logScope,
        bool $fromProfile = false,
        ?array $issuedIdentityIds = null,
    ): Response|bool {
        if ($identity && !$identity->canReceiveVouchers()) {
            return false;
        }

        if (!$fromProfile && !$fund->isActive()) {
            return $this->deny(__('fund.state_' . $fund->state));
        }

        if ($fund->external) {
            return $this->deny(__('fund.type_external'));
        }

        if (!$fund->isConfigured()) {
            return $this->deny(__('fund.not_configured'));
        }

        if ($fromProfile && !$fund->canCreateVouchersFromProfiles()) {
            return $this->deny(__('fund.state_' . $fund->state));
        }

        if (!$identity) {
            return true;
        }

        if ($fund->checksPartnerBackoffice() && $identity->bsn) {
            try {
                $response = $fund->getBackofficeApi()->partnerBsn($identity->bsn);

                if (!$response->getLog()->success()) {
                    throw new Exception(implode('', [
                        'Backoffice partner check response error: ',
                        "scope: $logScope, fund_id: $fund->id, identity_address: $identity->address",
                    ]));
                }

                $partnerBsn = $response->getBsn();
                $partner = $partnerBsn ? Identity::findByBsn($partnerBsn) : false;

                if ($partner && $fund->identityHasActiveVoucher($partner)) {
                    return $this->deny(__('fund.taken_by_partner'));
                }
            } catch (Throwable $e) {
                logger()->error('FundPolicy@apply: ' . $e->getMessage());

                return $this->deny(__('fund.backoffice_error'));
            }
        }

        if ($fund->fund_config->partner_deny && $fund->isTakenByPartner($identity)) {
            return $this->deny(__('fund.taken_by_partner'));
        }

        // The same identity can't apply twice to the same fund
        $alreadyReceived = $issuedIdentityIds === null
            ? $fund->identityHasActiveVoucher($identity)
            : in_array($identity->id, $issuedIdentityIds, true);

        if ($alreadyReceived) {
            $code = $issuedIdentityIds === null ? null : FundRequestMember::REASON_EXISTING_VOUCHER;

            return $this->deny(__('fund.already_received'), $code);
        }

        return true;
    }
}
