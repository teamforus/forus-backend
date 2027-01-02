<?php

namespace App\Policies;

use App\Models\FundRequest;
use App\Models\FundRequestClarification;
use App\Models\FundRequestRecord;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Permission;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

class FundRequestClarificationPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can update the fundRequestClarification.
     *
     * @param Identity $identity
     * @param FundRequestClarification $requestClarification
     * @param FundRequest $fundRequest
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function update(
        Identity $identity,
        FundRequestClarification $requestClarification,
        FundRequest $fundRequest
    ): Response|bool {
        if ($fundRequest->expired) {
            return $this->deny(__('policies.fund_requests.expired'));
        }

        if (!$this->checkIntegrityRequester($fundRequest, $requestClarification)) {
            return $this->deny('fund_requests.invalid_endpoint');
        }

        // only fund requester is allowed to see records
        if ($fundRequest->identity_id !== $identity->id) {
            return $this->deny('fund_requests.not_requester');
        }

        if ($requestClarification->fund_request_record->isBsn()) {
            return false;
        }

        if ($requestClarification->state !== $requestClarification::STATE_PENDING) {
            return $this->deny('fund_requests.already_resolved');
        }

        return true;
    }

    /**
     * Determine whether the user can view fundRequestRecords.
     *
     * @param Identity $identity
     * @param FundRequest $request
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function viewAnyValidator(
        Identity $identity,
        FundRequest $request,
        Organization $organization
    ): Response|bool {
        return $this->validateValidatorAccess($identity, $organization, $request);
    }

    /**
     * Determine whether the user can view the fundRequestClarification.
     *
     * @param Identity $identity
     * @param FundRequestClarification $requestClarification
     * @param FundRequest $request
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function viewValidator(
        Identity $identity,
        FundRequestClarification $requestClarification,
        FundRequest $request,
        Organization $organization
    ): Response|bool {
        return Gate::forUser($identity)->inspect('viewAsValidator', [
            $requestClarification->fund_request_record, $request, $organization,
        ]);
    }

    /**
     * Determine whether the user can update the fundRequestClarification.
     *
     * @param Identity $identity
     * @param FundRequestClarification $requestClarification
     * @param FundRequest $request
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function updateValidator(
        Identity $identity,
        FundRequestClarification $requestClarification,
        FundRequest $request,
        Organization $organization
    ): Response|bool {
        if ($request->expired) {
            return $this->deny(__('policies.fund_requests.expired'));
        }

        $access = $this->validateValidatorAccess(
            $identity,
            $organization,
            $request,
            $requestClarification,
            requireAssignment: true
        );

        if ($access !== true) {
            return $access;
        }

        return !$requestClarification->fund_request_record->isBsn() &&
            $requestClarification->state === $requestClarification::STATE_PENDING;
    }

    /**
     * Determine whether the user can update the fundRequestClarification.
     *
     * @param Identity $identity
     * @param FundRequestClarification $requestClarification
     * @param FundRequest $request
     * @param Organization $organization
     * @return Response|bool
     * @noinspection PhpUnused
     */
    public function closeValidator(
        Identity $identity,
        FundRequestClarification $requestClarification,
        FundRequest $request,
        Organization $organization
    ): Response|bool {
        return $this->updateValidator($identity, $requestClarification, $request, $organization);
    }

    /**
     * Determine whether the user can create fundRequestClarifications.
     *
     * @param Identity $identity
     * @param FundRequest $request
     * @param FundRequestRecord $record
     * @param Organization $organization
     * @return Response|bool
     */
    public function create(
        Identity $identity,
        FundRequest $request,
        FundRequestRecord $record,
        Organization $organization
    ): Response|bool {
        if ($request->expired) {
            return $this->deny(__('policies.fund_requests.expired'));
        }

        $access = $this->validateValidatorAccess($identity, $organization, $request, requireAssignment: true);

        if ($access !== true) {
            return $access;
        }

        if ($record->isBsn()) {
            return false;
        }

        $hasPendingClarification = $record
            ->fund_request_clarifications()
            ->where('state', FundRequestClarification::STATE_PENDING)
            ->exists();

        if ($hasPendingClarification) {
            return false;
        }

        if (!$request->identity->email) {
            return $this->deny(__('policies.fund_requests.request_identity_has_no_email'));
        }

        if (!$record->fund_criterion || !$request->fund->criteria()->where('id', $record->fund_criterion_id)->exists()) {
            return $this->deny(__('policies.fund_requests.record_not_part_fund_criteria'));
        }

        return true;
    }

    /**
     * @param Identity $identity
     * @param Organization $organization
     * @param FundRequest $request
     * @param FundRequestClarification|null $requestClarification
     * @param bool $requireAssignment
     * @return Response|bool
     */
    private function validateValidatorAccess(
        Identity $identity,
        Organization $organization,
        FundRequest $request,
        FundRequestClarification $requestClarification = null,
        bool $requireAssignment = false,
    ): Response|bool {
        if (!$this->checkIntegrityValidator($organization, $request, $requestClarification)) {
            return $this->deny(__('policies.fund_requests.invalid_endpoint'));
        }

        if (!$organization->identityCan($identity, Permission::VALIDATE_RECORDS)) {
            return $this->deny(__('policies.fund_requests.invalid_validator'));
        }

        return !$requireAssignment || $request->employee?->identity_address === $identity->address;
    }

    /**
     * @param FundRequest $request
     * @param FundRequestClarification|null $fundRequestClarification
     * @return bool
     * @noinspection PhpUnused
     */
    private function checkIntegrityRequester(
        FundRequest $request,
        FundRequestClarification $fundRequestClarification = null,
    ): bool {
        if ($fundRequestClarification->fund_request_record->fund_request_id !== $request->id) {
            return false;
        }

        return true;
    }

    /**
     * @param Organization $organization
     * @param FundRequest $fundRequest
     * @param FundRequestClarification|null $fundRequestClarification
     * @return bool
     */
    private function checkIntegrityValidator(
        Organization $organization,
        FundRequest $fundRequest,
        FundRequestClarification $fundRequestClarification = null
    ): bool {
        if ($fundRequest->fund->organization_id !== $organization->id) {
            return false;
        }

        return !$fundRequestClarification ||
            $fundRequestClarification->fund_request_record->fund_request_id === $fundRequest->id;
    }
}
