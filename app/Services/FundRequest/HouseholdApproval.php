<?php

namespace App\Services\FundRequest;

use App\Models\Employee;
use App\Models\FundRequest;
use App\Models\FundRequestMember;
use App\Models\Identity;
use App\Models\Organization;
use App\Models\Profile;
use App\Models\Record;
use App\Models\RecordType;
use App\Modules\RequesterImport\Models\RequesterImportRow;
use App\Modules\VoucherPass\Models\VoucherPass;
use App\Modules\VoucherPass\Services\VoucherPassService;
use App\Services\IdentityBsnService\IdentityBsnService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

readonly class HouseholdApproval
{
    /**
     * @param HouseholdMembership $membership
     * @param IdentityBsnService $bsnService
     * @param HouseholdAwards $awards
     * @param VoucherPassService $passes
     */
    public function __construct(
        private HouseholdMembership $membership,
        private IdentityBsnService $bsnService,
        private HouseholdAwards $awards,
        private VoucherPassService $passes,
    ) {
    }

    /**
     * Show the profile changes, vouchers, passes and delivery address the validator will approve.
     *
     * @param FundRequest $request
     * @throws Throwable
     * @return array
     */
    public function preview(FundRequest $request): array
    {
        $review = $this->prepareReview($request);

        return [
            'preview_version' => $review['version'],
            'profiles' => $review['profiles'],
            'fields' => $review['fields'],
            'outcomes' => $review['awards']['outcomes'],
            'passes' => $review['passes'],
            'delivery' => $review['delivery'],
        ];
    }

    /**
     * Verify the reviewed changes, update profiles and issue vouchers and passes.
     *
     * @param FundRequest $locked
     * @param Collection<int|string, Identity|null> $identitiesByBsn
     * @param array<string, string> $bsns
     * @param string $previewVersion
     * @param bool $printRequested
     * @throws Throwable
     * @return void
     */
    public function apply(
        FundRequest $locked,
        Collection $identitiesByBsn,
        array $bsns,
        string $previewVersion,
        bool $printRequested,
    ): void {
        $sponsor = $locked->fund->organization;
        $review = $this->prepareReview($locked, $identitiesByBsn, $bsns);

        HouseholdReviewVersion::verify($review['version'], $previewVersion);

        $members = $locked->members->keyBy('slot');
        $resolvedIdentities = [];

        foreach ($bsns as $slot => $bsn) {
            $identity = $slot === 'applicant'
                ? $locked->identity
                : $this->bsnService->resolveProfileIdentity(
                    $bsn,
                    $locked->employee,
                    Record::SOURCE_HOUSEHOLD,
                    $identitiesByBsn,
                );

            $profile = $review['profiles']->get($slot) ?? $identity->profiles()->create([
                'organization_id' => $locked->fund->organization_id,
            ]);

            if (!$profile->exists) {
                $this->throwHouseholdConflict();
            }

            $fields = $review['fields'][$slot];
            $members->get($slot)->profile()->associate($profile);
            $this->saveProfileChanges($profile, $locked->employee, $fields);

            foreach ($review['proposed'][$slot] as $key => $answer) {
                $type = $fields[$key]['type'] ?? $review['definition']->criteria->get($key)->record_type;

                if (!$answer->makeValidationFor($identity, $type)) {
                    $this->throwHouseholdConflict();
                }
            }

            $resolvedIdentities[$slot] = $identity;
        }

        $outcomes = $this->awards->issue(
            $locked,
            $review['definition'],
            $resolvedIdentities,
            $review['awards']['funds'],
            $review['awards']['version'],
        );

        foreach ($review['passes'] as $slot => $passes) {
            $member = $members->get($slot);

            foreach (array_keys($passes) as $typeId) {
                $this->passes->create($sponsor, [
                    'owner_identity_id' => $resolvedIdentities[$slot]->id,
                    'target_identity_id' => $locked->identity_id,
                    'voucher_pass_type_id' => $typeId,
                    'employee_id' => $locked->employee_id,
                    'state' => VoucherPass::STATE_ACTIVE,
                    'print_label' => '',
                    'print_requested' => $printRequested,
                ], $member);
            }

            $member->saveOutcomes($outcomes[$slot], $passes, $locked->identity_id, $printRequested);
        }
    }

    /**
     * Validate the application and calculate profile changes, vouchers and passes for preview and approval.
     *
     * @param FundRequest $request
     * @param Collection<int|string, Identity|null>|null $lockedIdentities
     * @param array<string, string>|null $lockedBsns
     * @throws Throwable
     * @return array{
     *     definition: HouseholdFormDefinition, profiles: ModelCollection, fields: array, proposed: array,
     *     awards: array, passes: array, delivery: array, version: string
     * }
     */
    private function prepareReview(
        FundRequest $request,
        ?Collection $lockedIdentities = null,
        ?array $lockedBsns = null,
    ): array {
        $fund = $request->fund;
        $lock = $lockedIdentities !== null;
        $definition = HouseholdFormDefinition::forReview($fund, $request);
        $applicantBsn = $request->identity?->bsn;

        if (!$applicantBsn || !$fund->isConfigured() || !$fund->isActive() || $fund->start_date->isAfter(today())) {
            throw ValidationException::withMessages(['records' => trans('validation.fund_request.household_changed')]);
        }

        $answers = new HouseholdAnswers($definition, $request->records, $fund->effectiveReferenceDate(), $applicantBsn);
        $validated = $answers->validateForApproval($request, $lock);
        $bsns = $answers->memberBsns();

        if (($lock && $bsns !== $lockedBsns) || $request->members->whereNotNull('outcomes')->isNotEmpty()) {
            $this->throwHouseholdConflict();
        }

        $identitiesByBsn = $lockedIdentities ?? $this->membership->previewIdentities($request, $bsns);

        $this->membership->validateClaims($fund, $bsns, $identitiesByBsn, $request, approval: true, lock: $lock);

        $passTypes = $this->passes->allocationTypes($fund->organization, $lock);
        $profiles = $this->resolveProfiles($fund->organization, $identitiesByBsn, $bsns, $lock);
        $fields = FundRequestProfileRecords::forHousehold($request, $answers, $profiles);
        $proposed = $answers->answersForTrustedRecords($fields);
        $identitiesBySlot = array_map(static fn (string $bsn) => $identitiesByBsn->get($bsn), $bsns);
        $awards = $this->awards->preview($request, $definition, $identitiesBySlot, $proposed);
        $passes = [];

        foreach ($awards['outcomes'] as $slot => $outcomes) {
            $eligible = collect($outcomes)->where('status', FundRequestMember::STATUS_ELIGIBLE);
            $passes[$slot] = $this->passes->matchingTypes($passTypes, $eligible->pluck('fund_id')->all());
        }

        if (!$fund->organization->allow_voucher_passes && array_filter($passes)) {
            throw ValidationException::withMessages([
                'fund' => trans('validation.fund_request.household_passes_disabled'),
            ]);
        }

        $delivery = $validated['delivery'];

        $version = HouseholdReviewVersion::forRequest(
            $request,
            $validated,
            $identitiesBySlot,
            $profiles,
            $fields,
            $awards['version'],
            $passes,
        );

        return compact('definition', 'profiles', 'fields', 'proposed', 'awards', 'passes', 'delivery', 'version');
    }

    /**
     * Find existing sponsor profiles and check their BSNs against previous imports.
     *
     * @param Organization $sponsor
     * @param Collection<int|string, Identity|null> $identitiesByBsn
     * @param array<string, string> $bsns
     * @param bool $lock
     * @throws ValidationException
     * @return ModelCollection<string, Profile>
     */
    private function resolveProfiles(
        Organization $sponsor,
        Collection $identitiesByBsn,
        array $bsns,
        bool $lock,
    ): ModelCollection {
        $known = $identitiesByBsn->filter();

        $otherBsn = Record::query()
            ->whereIn('identity_address', $known->pluck('address'))
            ->whereRelation('record_type', 'key', RecordType::KEY_BSN)
            ->whereNotIn('value', array_values($bsns))
            ->exists();

        if ($otherBsn) {
            $this->throwHouseholdConflict();
        }

        $query = $sponsor->profiles()->whereIn('identity_id', $known->pluck('id'))->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        /** @var ModelCollection<int, Profile> $profilesByIdentityId */
        $profilesByIdentityId = $query->get()->keyBy('identity_id');

        if ($lock) {
            $profilesByIdentityId->load(['active_profile_records' => static function (HasMany $records) {
                $records->lockForUpdate();
            }]);
        }

        $profiles = new ModelCollection();
        $bsnsByProfileId = [];

        foreach ($bsns as $slot => $bsn) {
            /** @var Identity|null $identity */
            $identity = $identitiesByBsn->get($bsn);

            /** @var Profile|null $profile */
            $profile = $profilesByIdentityId->get($identity?->id);

            if ($profile) {
                $profiles->put($slot, $profile);
                $bsnsByProfileId[$profile->id] = $bsn;
            }
        }

        // The import locks the row before the BSN. Locking the row here would reverse that order.
        $importRows = RequesterImportRow::query()
            ->where('organization_id', $sponsor->id)
            ->whereNotNull('profile_id')
            ->where(function (Builder $query) use ($bsns, $bsnsByProfileId) {
                $query->whereIn('bsn', array_values($bsns))->orWhereIn('profile_id', array_keys($bsnsByProfileId));
            })
            ->get(['bsn', 'profile_id']);

        foreach ($importRows as $link) {
            if (($bsnsByProfileId[$link->profile_id] ?? null) !== $link->bsn) {
                $this->throwHouseholdConflict();
            }
        }

        return $profiles;
    }

    /**
     * Link each profile change to the answer that supplied it.
     *
     * @param Profile $profile
     * @param Employee $employee
     * @param array $fields
     * @throws Throwable
     * @return void
     */
    private function saveProfileChanges(Profile $profile, Employee $employee, array $fields): void
    {
        $changes = array_filter($fields, static fn (array $field) => $field['changed']);
        $values = array_map(static fn (array $field) => $field['value'], $changes);
        $created = $values ? $profile->updateRecords($values, $employee, excludeDeleted: true) : new Collection();

        if ($created->count() !== count($changes)) {
            $this->throwHouseholdConflict();
        }

        foreach ($created as $key => $record) {
            if (
                !$record->exists ||
                $record->record_type_id !== $fields[$key]['type']->id ||
                !$record->origin()->associate($fields[$key]['record'])->save()
            ) {
                $this->throwHouseholdConflict();
            }
        }
    }

    /**
     * Stop approval when the household data cannot be applied safely.
     *
     * @throws ValidationException
     * @return never
     */
    private function throwHouseholdConflict(): never
    {
        throw ValidationException::withMessages(['records' => trans('validation.fund_request.household_conflict')]);
    }
}
