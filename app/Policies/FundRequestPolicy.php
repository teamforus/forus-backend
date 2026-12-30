<?php

namespace App\Policies;

use App\Models\Fund;
use App\Models\FundRequest;
use App\Models\FundRequestMissedRecord;
use App\Models\Identity;
use App\Models\Note;
use App\Models\Organization;
use App\Models\Permission;
use App\Scopes\Builders\FundRequestQuery;
use App\Services\FundRequest\HouseholdFormDefinition;
use App\Services\FundRequest\HouseholdMembership;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\App;

class FundRequestPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view the fundRequest.
     *
     * @param Identity $identity
     * @param Fund|null $fund
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function viewAnyAsRequester(Identity $identity, ?Fund $fund = null): Response|bool
    {
        if ($fund && !$fund->isActive()) {
            return $this->deny(__('policies.fund_requests.fund_not_active'));
        }

        return $identity->exists;
    }

    /**
     * Determine whether the user can view the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Fund $fund
     * @return bool|\Illuminate\Auth\Access\Response
     * @noinspection PhpUnused
     */
    public function viewAsRequester(
        Identity $identity,
        FundRequest $fundRequest,
        Fund $fund
    ): Response|bool {
        if (!$this->checkIntegrityRequester($fund, $fundRequest)) {
            return $this->deny(__('policies.fund_requests.invalid_endpoint'));
        }

        if ($fundRequest->identity_id !== $identity->id) {
            return $this->deny(__('policies.fund_requests.not_requester'));
        }

        return true;
    }

    /**
     * Determine whether the user can create fundRequests.
     *
     * @param Identity $identity
     * @param Fund $fund
     * @return bool|\Illuminate\Auth\Access\Response
     * @noinspection PhpUnused
     */
    public function createAsRequester(Identity $identity, Fund $fund): Response|bool
    {
        $household = $fund->usesHouseholdForm();

        if ($household && (!HouseholdFormDefinition::isSupportedFund($fund) || $fund->start_date->isAfter(today()))) {
            return $this->deny(__('policies.fund_requests.fund_not_active'));
        }

        if (!$fund->isActive()) {
            return $this->deny(__('policies.fund_requests.fund_not_active'));
        }

        if (!$fund->fund_config->allow_fund_requests) {
            return $this->deny(__('policies.misc.unauthorized_action'));
        }

        if (!$household && HouseholdFormDefinition::containsHouseholdQuestions($fund->criteria)) {
            return $this->deny(trans('validation.fund_request.household_changed'));
        }

        if (($household || $fund->fund_config->implementation->digid_required) && !$identity->bsn) {
            return $this->deny(__('policies.fund_requests.bsn_is_required'));
        }

        if ($fund->fund_config->email_required && !$identity->email) {
            return $this->deny(__('policies.fund_requests.email_is_required'));
        }

        if ($household && resolve(HouseholdMembership::class)->hasHouseholdClaim($fund, $identity)) {
            return $this->deny(trans('validation.fund_request.household_conflict'));
        }

        // has pending fund requests
        if ($fund->fund_requests()->where([
            'identity_id' => $identity->id,
            'state' => FundRequest::STATE_PENDING,
        ])->exists()) {
            return $this->deny(__('policies.fund_requests.pending_request_exists'));
        }

        $alreadyReceived = $household
            ? $fund->identityHasActiveVoucher($identity)
            : FundRequestQuery::whereApprovedAndVoucherIsActive($fund->fund_requests(), $identity->id)->exists();

        if ($alreadyReceived) {
            return $this->deny(__('policies.fund_requests.approved_request_exists'));
        }

        return $identity->exists;
    }

    /**
     * Determine whether the user can view the fundRequest.
     *
     * @param Identity $identity
     * @param Organization $organization
     * @return bool|\Illuminate\Auth\Access\Response
     * @noinspection PhpUnused
     */
    public function viewAnyAsValidator(
        Identity $identity,
        Organization $organization
    ): Response|bool {
        if (!$organization->identityCan($identity, [
            Permission::VALIDATE_RECORDS,
            Permission::MANAGE_VALIDATORS,
        ], false)) {
            return $this->deny(__('policies.fund_requests.invalid_validator'));
        }

        return true;
    }

    /**
     * Determine whether the user can view the fundRequest.
     *
     * @param Identity $identity
     * @param Organization $organization
     * @return bool|\Illuminate\Auth\Access\Response
     * @noinspection PhpUnused
     */
    public function exportAnyAsValidator(
        Identity $identity,
        Organization $organization
    ): Response|bool {
        return $this->viewAnyAsValidator($identity, $organization);
    }

    /**
     * Determine whether the user can view the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function viewAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization
    ): Response|bool {
        if (!$this->checkIntegrityValidator($organization, $fundRequest)) {
            return $this->deny(__('policies.fund_requests.invalid_endpoint'));
        }

        return $this->viewAnyAsValidator($identity, $organization);
    }

    /**
     * Determine whether the user can update the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return bool|\Illuminate\Auth\Access\Response
     * @noinspection PhpUnused
     */
    public function assignAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization
    ): Response|bool {
        if ($fundRequest->expired) {
            return $this->deny(__('policies.fund_requests.expired'));
        }

        if (!$this->checkIntegrityValidator($organization, $fundRequest)) {
            return $this->deny(__('policies.fund_requests.invalid_endpoint'));
        }

        if (!$organization->identityCan($identity, Permission::VALIDATE_RECORDS)) {
            return $this->deny(__('policies.fund_requests.invalid_validator'));
        }

        // only pending requests could be assigned
        if (!$fundRequest->isPending()) {
            return $this->deny(__('policies.fund_requests.not_pending'));
        }

        return !$fundRequest->employee;
    }

    /**
     * Determine whether the validator can resolve the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @param bool $checkResolvingIssues
     * @return Response|bool
     */
    public function resolveAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
        bool $checkResolvingIssues = false,
    ): Response|bool {
        return $this->baseResolveAsValidator($identity, $fundRequest, $organization, $checkResolvingIssues);
    }

    /**
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     */
    public function reviewHousehold(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
    ): Response|bool {
        if (!$fundRequest->is_household || $fundRequest->employee?->organization_id !== $organization->id) {
            return false;
        }

        // Check for approval errors separately so opening the preview does not write to the log.
        $response = $this->resolveAsValidator($identity, $fundRequest, $organization);

        if ($response !== true) {
            return $response;
        }

        return !$fundRequest->getResolvingError() &&
            (!$this->hasWarningMissedRecords($fundRequest) || $fundRequest->missing_records_approved);
    }

    /**
     * Determine whether the validator can approve the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function approveAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
    ): Response|bool {
        $response = $this->resolveAsValidator($identity, $fundRequest, $organization, true);

        if ($response !== true) {
            return $response;
        }

        return !$fundRequest->is_household &&
            (!$this->hasWarningMissedRecords($fundRequest) || $fundRequest->missing_records_approved);
    }

    /**
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     */
    public function copyToProfileAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
    ): Response|bool {
        $response = $this->approveAsValidator($identity, $fundRequest, $organization);

        if ($response !== true) {
            return $response;
        }

        return $organization->allow_profiles &&
            $fundRequest->fund->fund_config->allow_fund_request_profile_copy &&
            $organization->identityCan($identity, Permission::MANAGE_IDENTITIES);
    }

    /**
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function approveMissedRecords(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
    ): Response|bool {
        return $this->resolveAsValidator($identity, $fundRequest, $organization, true);
    }

    /**
     * Determine whether the user can update the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function resignAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
    ): Response|bool {
        return $this->baseResolveAsValidator($identity, $fundRequest, $organization, requireValidationPermission: false);
    }

    /**
     * Determine whether the validator can disregard the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return bool|\Illuminate\Auth\Access\Response
     * @noinspection PhpUnused
     */
    public function disregard(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
    ): Response|bool {
        return $this->resolveAsValidator($identity, $fundRequest, $organization);
    }

    /**
     * Determine whether the validator can disregard the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return bool|\Illuminate\Auth\Access\Response
     * @noinspection PhpUnused
     */
    public function disregardUndo(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization
    ): Response|bool {
        $response = $this->baseResolveAsValidator(
            $identity,
            $fundRequest,
            $organization,
            requiredState: FundRequest::STATE_DISREGARDED,
        );

        if ($response !== true) {
            return $response;
        }

        $query = FundRequest::where([
            'fund_id' => $fundRequest->fund_id,
            'identity_id' => $fundRequest->identity_id,
        ])->where('id', '!=', $fundRequest->id);

        // has other pending requests
        if ((clone $query)->where('state', $fundRequest::STATE_PENDING)->exists()) {
            return $this->deny(__('policies.fund_requests.fund_request_replaced'));
        }

        // has other approved requests
        if (FundRequestQuery::whereApprovedAndVoucherIsActive($query, $fundRequest->identity_id)->exists()) {
            return $this->deny(__('policies.fund_requests.approved_request_exists'));
        }

        return true;
    }

    /**
     * Determine whether the validator can resolve the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function addPartnerBsnNumber(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization
    ): Response|bool {
        $response = $this->resolveAsValidator($identity, $fundRequest, $organization);

        if ($response !== true) {
            return $response;
        }

        if (!$organization->bsn_enabled) {
            return $this->deny(__('policies.fund_requests.bsn_not_enabled'));
        }

        return !$fundRequest->is_household && $fundRequest->records()->where([
            'record_type_key' => 'partner_bsn',
        ])->doesntExist();
    }

    /**
     * Determine whether the user can view the fundRequest.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function assignEmployeeAsSupervisor(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
    ): Response|bool {
        if (!$this->checkIntegrityValidator($organization, $fundRequest)) {
            return $this->deny(__('policies.fund_requests.invalid_endpoint'));
        }

        if (!$organization->identityCan($identity, Permission::MANAGE_VALIDATORS)) {
            return $this->deny(__('policies.fund_requests.invalid_permissions'));
        }

        if (!$fundRequest->isPending()) {
            return $this->deny(__('policies.fund_requests.not_pending'));
        }

        if ($fundRequest->expired) {
            return $this->deny(__('policies.fund_requests.expired'));
        }

        return true;
    }

    /**
     * @param $identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return bool|\Illuminate\Auth\Access\Response
     * @noinspection PhpUnused
     */
    public function resignEmployeeAsSupervisor(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization
    ): Response|bool {
        $response = $this->assignEmployeeAsSupervisor($identity, $fundRequest, $organization);

        if ($response !== true) {
            return $response;
        }

        return $fundRequest->employee !== null;
    }

    /**
     * Determine whether the user can view fund request notes.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function viewAnyNoteAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
    ): Response|bool {
        if (!$this->checkIntegrityValidator($organization, $fundRequest)) {
            return $this->deny(__('policies.fund_requests.invalid_endpoint'));
        }

        return $this->viewAnyAsValidator($identity, $organization);
    }

    /**
     * Determine whether the user can store fund request note.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function storeNoteAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization
    ): Response|bool {
        if (!$this->checkIntegrityValidator($organization, $fundRequest)) {
            return $this->deny(__('policies.fund_requests.invalid_endpoint'));
        }

        if (!$organization->identityCan($identity, Permission::VALIDATE_RECORDS)) {
            return false;
        }

        return $fundRequest->employee->identity_address === $identity->address;
    }

    /**
     * Determine whether the user can delete reimbursement note.
     *
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @param Note $note
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function destroyNoteAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
        Note $note
    ): Response|bool {
        if (!$this->checkIntegrityValidator($organization, $fundRequest)) {
            return $this->deny(__('policies.fund_requests.invalid_endpoint'));
        }

        if (!$organization->identityCan($identity, Permission::VALIDATE_RECORDS)) {
            return false;
        }

        if ($note->employee?->identity_address !== $identity->address) {
            return $this->deny(__('policies.fund_requests.not_note_author'));
        }

        return true;
    }

    /**
     * @param FundRequest $fundRequest
     * @return bool
     */
    protected function hasWarningMissedRecords(FundRequest $fundRequest): bool
    {
        return $fundRequest->missed_records()->where(['type' => FundRequestMissedRecord::TYPE_WARNING])->exists();
    }

    /**
     * @param Identity $identity
     * @param FundRequest $fundRequest
     * @param Organization $organization
     * @param bool $checkResolvingIssues
     * @param string $requiredState
     * @param bool $requireValidationPermission
     * @return Response|bool
     */
    private function baseResolveAsValidator(
        Identity $identity,
        FundRequest $fundRequest,
        Organization $organization,
        bool $checkResolvingIssues = false,
        string $requiredState = FundRequest::STATE_PENDING,
        bool $requireValidationPermission = true,
    ): Response|bool {
        if ($requireValidationPermission && !$organization->identityCan($identity, Permission::VALIDATE_RECORDS)) {
            return $this->deny(__('policies.fund_requests.invalid_validator'));
        }

        if (!$this->checkIntegrityValidator($organization, $fundRequest)) {
            return $this->deny(__('policies.fund_requests.invalid_endpoint'));
        }

        if ($fundRequest->state !== $requiredState) {
            return $requiredState === FundRequest::STATE_PENDING
                ? $this->deny(__('policies.fund_requests.not_pending'))
                : false;
        }

        // should be properly configured
        if ($checkResolvingIssues && ($error = $fundRequest->getResolvingError())) {
            $fundRequest->fund->logError($error, ['fund_request_id' => $fundRequest->id]);

            return $this->deny(App::hasDebugModeEnabled() ?
                $error :
                __('policies.fund_requests.configuration_issue'));
        }

        // has to be assigned
        if ($fundRequest->employee?->identity_address !== $identity->address) {
            return $this->deny(__('policies.fund_requests.not_assigned'));
        }

        if ($fundRequest->expired) {
            return $this->deny(__('policies.fund_requests.expired'));
        }

        return true;
    }

    /**
     * @param Fund $fund
     * @param FundRequest $fundRequest
     * @return bool
     */
    private function checkIntegrityRequester(Fund $fund, FundRequest $fundRequest): bool
    {
        return $fundRequest->fund_id === $fund->id;
    }

    /**
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @return bool
     */
    private function checkIntegrityValidator(
        Organization $organization,
        FundRequest $fundRequest,
    ): bool {
        return $fundRequest->fund->organization_id === $organization->id;
    }
}
