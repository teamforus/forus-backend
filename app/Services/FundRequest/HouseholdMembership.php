<?php

namespace App\Services\FundRequest;

use App\Models\Fund;
use App\Models\FundRequest;
use App\Models\FundRequestMember;
use App\Models\FundRequestRecord;
use App\Models\Identity;
use App\Models\Organization;
use App\Scopes\Builders\FundQuery;
use App\Scopes\Builders\VoucherQuery;
use App\Services\FileService\Models\File;
use App\Services\IdentityBsnService\Exceptions\IdentityBsnException;
use App\Services\IdentityBsnService\IdentityBsnService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

class HouseholdMembership
{
    private const array ADULTS = ['applicant', 'partner'];

    /**
     * @param IdentityBsnService $bsnService
     */
    public function __construct(private readonly IdentityBsnService $bsnService)
    {
    }

    /**
     * Check whether the identity belongs to a pending or approved household for this fund and period.
     *
     * @param Fund $fund
     * @param Identity $identity
     * @return bool
     */
    public function hasHouseholdClaim(Fund $fund, Identity $identity): bool
    {
        if (!$identity->bsn) {
            return false;
        }

        $reference = $this->subjectRef($fund, $this->bsnService->normalizeBsn($identity->bsn));

        return $this->activeClaimsQuery([$reference])->exists();
    }

    /**
     * Submit the household application and register its members.
     *
     * @param Fund $fund
     * @param Identity $applicant
     * @param HouseholdAnswers $answers
     * @param array $records
     * @param string|null $contact
     * @throws Throwable
     * @return FundRequest
     */
    public function submit(
        Fund $fund,
        Identity $applicant,
        HouseholdAnswers $answers,
        array $records,
        ?string $contact,
    ): FundRequest {
        $bsns = $answers->memberBsns();

        return $this->withBsnLocks($bsns, function (Collection $identitiesByBsn) use (
            $fund,
            $applicant,
            $answers,
            $records,
            $contact,
            $bsns,
        ) {
            $locked = $this->lockFund($fund);
            $identity = $this->resolveApplicant($identitiesByBsn, $bsns, $applicant->id);
            $gate = Gate::forUser($identity);

            $gate->authorize('check', $locked);
            $gate->authorize('createAsRequester', [FundRequest::class, $locked]);

            $code = $locked->organization->municipality_code;

            if (!$locked->usesHouseholdForm() || $code !== $answers->definition->municipalityCode) {
                $this->throwHouseholdChanged();
            }

            HouseholdFormDefinition::validatePeriodOverlap($locked);
            HouseholdFormDefinition::awardRecordKeys($locked, $answers->definition->individualCriteria($locked));
            $answers->validateMembersAndDelivery();

            $claims = $this->validateClaims($locked, $bsns, $identitiesByBsn);
            $this->lockAttachments($records, $identity);
            $locked->setRelation('criteria', $fund->criteria);
            $request = $locked->makeFundRequest($identity, $records, $contact, isHousehold: true);

            if ($code !== null) {
                $record = $request->records()->create([
                    'source' => FundRequestRecord::SOURCE_SPONSOR,
                    'record_type_key' => 'municipality_code',
                    'value' => $code,
                ]);

                if (!$record->exists) {
                    $this->throwHouseholdChanged();
                }
            }

            $this->syncClaims($request, $claims);
            $request->refresh();

            if ($locked->default_validator_employee) {
                $request->assignEmployee($locked->default_validator_employee);
                $request->setRelation('employee', $locked->default_validator_employee);
            }

            return $request;
        });
    }

    /**
     * Recheck household claims before restoring a disregarded application.
     *
     * @param FundRequest $request
     * @param Closure(FundRequest): FundRequest $restore
     * @throws Throwable
     * @return FundRequest
     */
    public function withDisregardUndoLocks(FundRequest $request, Closure $restore): FundRequest
    {
        $definition = HouseholdFormDefinition::forFund($request->fund, $request);
        $bsns = $this->prepareAnswers($request, $definition)->memberBsns();

        return $this->withBsnLocks($bsns, function (Collection $identitiesByBsn) use (
            $request,
            $bsns,
            $restore,
        ): FundRequest {
            $locked = $this->lockRequest($request, $identitiesByBsn, $bsns);

            Gate::authorize('disregardUndo', [$locked, $locked->fund->organization]);

            $this->validateFundForUpdate($locked->fund);
            $this->validateClaims($locked->fund, $bsns, $identitiesByBsn, $locked);

            return $restore($locked);
        });
    }

    /**
     * Lock both the original and updated BSNs before changing household membership.
     *
     * @param FundRequest $request
     * @param FundRequestRecord $record
     * @param string $value
     * @param Closure(FundRequest): FundRequestRecord $callback
     * @throws Throwable
     * @return FundRequestRecord
     */
    public function withRecordUpdateLocks(
        FundRequest $request,
        FundRequestRecord $record,
        string $value,
        Closure $callback,
    ): FundRequestRecord {
        $definition = HouseholdFormDefinition::forFund($request->fund, $request);
        $current = $this->prepareAnswers($request, $definition);
        $updated = $this->prepareAnswers($request, $definition, $record, $value);
        $currentBsns = $current->memberBsns();
        $updatedBsns = $updated->memberBsns();
        $bsns = [...array_values($currentBsns), ...array_values($updatedBsns)];

        return $this->withBsnLocks($bsns, function (Collection $identitiesByBsn) use (
            $request,
            $current,
            $updated,
            $callback,
            $currentBsns,
            $updatedBsns,
        ): FundRequestRecord {
            $locked = $this->lockRequest($request, $identitiesByBsn, $currentBsns);
            $this->validateFundForUpdate($locked->fund);
            $updated->validateCorrection($current);

            if ($currentBsns !== $updatedBsns) {
                $claims = $this->validateClaims($locked->fund, $updatedBsns, $identitiesByBsn, $locked);
                $this->syncClaims($locked, $claims);
            }

            return $callback($locked);
        });
    }

    /**
     * Lock the household members and application before approval.
     *
     * @param FundRequest $request
     * @param Closure(FundRequest, Collection<int|string, Identity|null>, array<string, string>): FundRequest $approve
     * @throws Throwable
     * @return FundRequest
     */
    public function withApprovalLocks(FundRequest $request, Closure $approve): FundRequest
    {
        $definition = HouseholdFormDefinition::forFund($request->fund, $request);
        $bsns = $this->prepareAnswers($request, $definition)->memberBsns();

        return $this->withBsnLocks($bsns, function (Collection $identitiesByBsn) use (
            $request,
            $bsns,
            $approve,
        ): FundRequest {
            $locked = $this->lockRequest($request, $identitiesByBsn, $bsns, approval: true);

            return $approve($locked, $identitiesByBsn, $bsns);
        });
    }

    /**
     * Find existing identities by BSN without creating new ones.
     *
     * @param FundRequest $request
     * @param array<string, string> $bsns
     * @throws ValidationException
     * @return Collection<int|string, Identity|null>
     */
    public function previewIdentities(FundRequest $request, array $bsns): Collection
    {
        $matches = $this->bsnService->findIdentityMatchesByBsns(array_values($bsns));
        $identitiesByBsn = collect();

        foreach ($matches as $bsn => $group) {
            if ($group->count() > 1) {
                $this->throwHouseholdConflict();
            }

            $identitiesByBsn->put($bsn, $group->first());
        }

        /** @var Identity|null $applicant */
        $applicant = $identitiesByBsn->get($bsns['applicant']);
        $known = $identitiesByBsn->filter()->pluck('id');

        if ($known->duplicates()->isNotEmpty() || $applicant?->id !== $request->identity_id) {
            $this->throwHouseholdConflict();
        }

        return $identitiesByBsn;
    }

    /**
     * Check applicants and partners for unexpired vouchers and claims in any household role.
     * Preview and approval also check each child's BSN for competing claims.
     *
     * @param Fund $fund
     * @param array<string, string> $bsns
     * @param Collection<int|string, Identity|null> $identitiesByBsn
     * @param FundRequest|null $request
     * @param bool $approval
     * @param bool $lock
     * @throws ValidationException
     * @return array<string, string>
     */
    public function validateClaims(
        Fund $fund,
        array $bsns,
        Collection $identitiesByBsn,
        ?FundRequest $request = null,
        bool $approval = false,
        bool $lock = true,
    ): array {
        $subjectRefs = $this->subjectRefs($fund, $bsns);

        if ($approval && !$lock && $request?->members->pluck('subject_ref', 'slot')->all() != $subjectRefs) {
            $this->throwHouseholdChanged();
        }

        $conflicts = $this->activeClaimsQuery($approval ? $subjectRefs : Arr::only($subjectRefs, self::ADULTS));

        if ($request) {
            $conflicts->where('fund_request_id', '!=', $request->id);
        }

        $adults = Arr::only($bsns, self::ADULTS);
        $ids = $identitiesByBsn->only(array_values($adults))->filter()->pluck('id');
        $vouchers = VoucherQuery::whereNotExpired($fund->vouchers()->getQuery())->whereIn('identity_id', $ids);

        if ($lock) {
            $conflicts->lockForUpdate();
            $vouchers->lockForUpdate();
        }

        if ($conflicts->first(['fund_request_members.id']) || $vouchers->first(['vouchers.id'])) {
            $this->throwHouseholdConflict();
        }

        return $subjectRefs;
    }

    /**
     * Find household claims belonging to pending or approved applications.
     *
     * @param array<string, string>|list<string> $subjectRefs
     * @return Builder
     */
    private function activeClaimsQuery(array $subjectRefs): Builder
    {
        return FundRequestMember::query()
            ->join('fund_requests', 'fund_requests.id', '=', 'fund_request_members.fund_request_id')
            ->whereIn('subject_ref', array_values($subjectRefs))
            ->whereIn('fund_requests.state', [FundRequest::STATE_PENDING, FundRequest::STATE_APPROVED]);
    }

    /**
     * Identify the same person by BSN across household applications for the same fund and period.
     *
     * @param Fund $fund
     * @param string $bsn
     * @return string
     */
    private function subjectRef(Fund $fund, string $bsn): string
    {
        $scope = implode(':', [
            'household-v1', $fund->organization_id, $fund->id,
            $fund->start_date->toDateString(), $fund->end_date->toDateString(), $bsn,
        ]);

        return hash_hmac('sha256', $scope, Crypt::getKey());
    }

    /**
     * Generate a claim reference for each household member.
     *
     * @param Fund $fund
     * @param array<string, string> $bsns
     * @return array<string, string>
     */
    private function subjectRefs(Fund $fund, array $bsns): array
    {
        return array_map(fn (string $bsn) => $this->subjectRef($fund, $bsn), $bsns);
    }

    /**
     * Update household membership while preserving unchanged members.
     *
     * @param FundRequest $request
     * @param array<string, string> $claims
     * @return void
     */
    private function syncClaims(FundRequest $request, array $claims): void
    {
        $existing = $request->wasRecentlyCreated ? [] : $request->members->pluck('subject_ref', 'slot')->all();
        $removed = array_diff_assoc($existing, $claims);
        $added = array_diff_assoc($claims, $existing);

        if ($removed) {
            $request->members()->whereIn('slot', array_keys($removed))->delete();
        }

        if ($added) {
            $rows = [];

            foreach ($added as $slot => $ref) {
                $rows[] = [
                    'fund_request_id' => $request->id,
                    'slot' => $slot,
                    'subject_ref' => $ref,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            FundRequestMember::query()->insert($rows);
        }

        $request->unsetRelation('members');
    }

    /**
     * Prepare the current answers or apply a proposed correction without saving it.
     *
     * @param FundRequest $request
     * @param HouseholdFormDefinition $definition
     * @param FundRequestRecord|null $edit
     * @param string|null $value
     * @throws ValidationException
     * @return HouseholdAnswers
     */
    private function prepareAnswers(
        FundRequest $request,
        HouseholdFormDefinition $definition,
        ?FundRequestRecord $edit = null,
        ?string $value = null,
    ): HouseholdAnswers {
        $bsn = $request->identity?->bsn;
        $records = $request->records->keyBy('id');

        if (!$bsn) {
            $this->throwHouseholdChanged();
        }

        if ($edit) {
            /** @var FundRequestRecord|null $record */
            $record = $records->get($edit->id);

            if (!$record || $record->value !== $edit->value) {
                $this->throwHouseholdChanged();
            }

            $records->put($edit->id, (clone $record)->fill(compact('value')));
        }

        return new HouseholdAnswers($definition, $records, $request->fund->effectiveReferenceDate(), $bsn);
    }

    /**
     * Lock the application and check that its answers and household members have not changed.
     *
     * @param FundRequest $request
     * @param Collection<int|string, Identity|null> $identitiesByBsn
     * @param array<string, string> $bsns
     * @param bool $approval
     * @throws ValidationException
     * @return FundRequest
     */
    private function lockRequest(
        FundRequest $request,
        Collection $identitiesByBsn,
        array $bsns,
        bool $approval = false,
    ): FundRequest {
        $locked = $request->lockForChange();
        $locked->lockRecordsForUpdate();
        $locked->setRelation('members', $locked->members()->orderBy('id')->lockForUpdate()->get());

        if ($this->recordSnapshot($locked) !== $this->recordSnapshot($request)) {
            $this->throwHouseholdChanged();
        }

        $fund = $this->lockFund($request->fund, $approval);
        $locked->setRelation('fund', $fund);
        $locked->setRelation('identity', $this->resolveApplicant($identitiesByBsn, $bsns, $locked->identity_id));

        if ($locked->members->pluck('subject_ref', 'slot')->all() != $this->subjectRefs($fund, $bsns)) {
            $this->throwHouseholdChanged();
        }

        return $locked;
    }

    /**
     * Check whether the fund still allows household applications before editing or restoring a request.
     *
     * @param Fund $fund
     * @throws ValidationException
     * @return void
     */
    private function validateFundForUpdate(Fund $fund): void
    {
        if (
            !$fund->usesHouseholdForm() ||
            !HouseholdFormDefinition::isSupportedFund($fund) ||
            !$fund->isConfigured() ||
            !$fund->isActive() ||
            $fund->start_date->isAfter(today())
        ) {
            $this->throwHouseholdChanged();
        }
    }

    /**
     * Collect the answer values used to detect concurrent changes.
     *
     * @param FundRequest $request
     * @return array
     */
    private function recordSnapshot(FundRequest $request): array
    {
        return $request->records->sortBy('id')->map->only([
            'id', 'fund_criterion_id', 'record_type_key', 'value', 'source',
        ])->values()->all();
    }

    /**
     * Lock the application fund and include potential award funds during approval.
     *
     * @param Fund $fund
     * @param bool $approval
     * @throws ValidationException
     * @return Fund
     */
    private function lockFund(Fund $fund, bool $approval = false): Fund
    {
        $sponsor = Organization::query()->sharedLock()->findOrFail($fund->organization_id);
        $funds = $sponsor->funds();

        // Lock the candidate funds and their settings before the first consistent read of the applicant.
        if ($approval) {
            FundQuery::whereActiveFilter($funds->where('external', false));
        } else {
            $funds->whereKey($fund->id);
        }

        $locked = $funds->with(['fund_config' => static function (HasOne $config) {
            $config->orderBy('fund_id')->sharedLock();
        }])->orderBy('id')->sharedLock()->get()->find($fund->id);

        if (!$locked?->fund_config) {
            $this->throwHouseholdChanged();
        }

        $locked->setRelation('organization', $sponsor);

        return $locked;
    }

    /**
     * Check that the applicant's BSN still belongs to the same identity.
     *
     * @param Collection<int|string, Identity|null> $identitiesByBsn
     * @param array<string, string> $bsns
     * @param int $id
     * @throws ValidationException
     * @return Identity
     */
    private function resolveApplicant(Collection $identitiesByBsn, array $bsns, int $id): Identity
    {
        /** @var Identity|null $identity */
        $identity = $identitiesByBsn->get($bsns['applicant']);

        if (
            $identity?->id !== $id ||
            !$identity->bsn ||
            $this->bsnService->normalizeBsn($identity->bsn) !== $bsns['applicant']
        ) {
            $this->throwHouseholdChanged();
        }

        return $identity;
    }

    /**
     * Lock the applicant's unused attachments before assigning them to the application.
     *
     * @param array $records
     * @param Identity $identity
     * @throws ValidationException
     * @return void
     */
    private function lockAttachments(array $records, Identity $identity): void
    {
        $uids = Arr::flatten(Arr::pluck($records, 'files'), 1);

        if (!$uids) {
            return;
        }

        $files = File::query()
            ->whereIn('uid', $uids)
            ->where('identity_address', $identity->address)
            ->where('type', 'fund_request_record_proof')
            ->whereNull('fileable_id')
            ->whereNull('fileable_type')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        if ($files->count() !== count($uids)) {
            $this->throwHouseholdChanged();
        }
    }

    /**
     * Run the operation with BSN locks and report identity conflicts as validation errors.
     *
     * @template T
     * @param string[] $bsns
     * @param Closure(Collection): T $action
     * @throws Throwable
     * @return T
     */
    private function withBsnLocks(array $bsns, Closure $action): mixed
    {
        try {
            return $this->bsnService->transactionWithBsnLocks($bsns, $action);
        } catch (IdentityBsnException) {
            $this->throwHouseholdConflict();
        }
    }

    /**
     * Reject the operation when the application or its configuration has changed.
     *
     * @throws ValidationException
     * @return never
     */
    private function throwHouseholdChanged(): never
    {
        throw ValidationException::withMessages(['records' => trans('validation.fund_request.household_changed')]);
    }

    /**
     * Reject the operation when household membership conflicts with existing data.
     *
     * @throws ValidationException
     * @return never
     */
    private function throwHouseholdConflict(): never
    {
        throw ValidationException::withMessages(['records' => trans('validation.fund_request.household_conflict')]);
    }
}
