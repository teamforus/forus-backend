<?php

namespace App\Services\FundRequest;

use App\Helpers\RecordDate;
use App\Models\Fund;
use App\Models\FundRequest;
use App\Models\FundRequestRecord;
use App\Models\RecordType;
use App\Modules\DCP\Data\DCPDeliveryAddress;
use App\Modules\VoucherPass\Services\VoucherPassDCPService;
use App\Rules\FundRequests\FundRequestRecordRules;
use App\Rules\FundRequests\FundRequestRecords\FundRequestRecordFilesRule;
use App\Services\IdentityBsnService\IdentityBsnService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class HouseholdAnswers
{
    private array $values = [];
    private array $sources = [];
    private array $missingRecordKeys;
    private readonly array $members;

    /**
     * Match answers to the configured questions and exclude those that no longer apply.
     *
     * @param HouseholdFormDefinition $definition
     * @param iterable<int, array|FundRequestRecord> $records
     * @param CarbonImmutable $referenceDate
     * @param string $applicantBsn
     * @throws ValidationException
     */
    public function __construct(
        public readonly HouseholdFormDefinition $definition,
        iterable $records,
        private readonly CarbonImmutable $referenceDate,
        string $applicantBsn,
    ) {
        $byId = $definition->criteria->keyBy('id');

        foreach ($records as $index => $record) {
            if ($record instanceof FundRequestRecord && $record->source === FundRequestRecord::SOURCE_SPONSOR) {
                $this->sources['municipality_code'] = compact('record', 'index');

                continue;
            }

            $criterion = $byId->get($record['fund_criterion_id']);

            if (
                !$criterion ||
                isset($this->sources[$criterion->record_type_key]) ||
                ($record instanceof FundRequestRecord && $record->record_type_key !== $criterion->record_type_key)
            ) {
                throw ValidationException::withMessages([
                    'records' => trans('validation.fund_request.household_changed'),
                ]);
            }

            $key = $criterion->record_type_key;
            $value = $record['value'];

            $this->values[$key] = $criterion->record_type->isTypeDate() && filled($value)
                ? RecordDate::parse($value)?->format('Y-m-d')
                : $value;

            $this->sources[$key] = [
                'record' => $record instanceof FundRequestRecord ? $record : null,
                'index' => $index,
            ];
        }

        // Removing an answer can hide a question checked earlier in the same pass.
        do {
            $count = count($this->sources);
            $this->missingRecordKeys = [];

            foreach ($definition->criteria as $key => $criterion) {
                if ($criterion->isExcludedByRules($this->values, referenceDate: $referenceDate)) {
                    unset($this->values[$key], $this->sources[$key]);
                } elseif (!isset($this->sources[$key])) {
                    $this->missingRecordKeys[] = $key;
                }
            }
        } while (count($this->sources) < $count);

        if ($definition->municipalityCode !== null) {
            $this->values['municipality_code'] = $definition->municipalityCode;
        }

        $this->members = $this->prepareMembers($applicantBsn);
    }

    /**
     * Only include available BSNs when acquiring locks and checking household claims.
     *
     * @return array<string, string>
     */
    public function memberBsns(): array
    {
        return array_filter(array_map(static fn (array $member) => $member['bsn'], $this->members), 'filled');
    }

    /**
     * Include empty values to clear profile fields without creating empty trusted records.
     *
     * @param FundRequest $request
     * @throws ValidationException
     * @return array<string, list<array{key: string, value: string|bool|int, record: FundRequestRecord|FundRequest}>>
     */
    public function profileAnswers(FundRequest $request): array
    {
        $answers = [];
        $homeDelivery = !$this->isChecked(HouseholdFormDefinition::HAS_DIFFERENT_MAILING_ADDRESS);
        $fields = array_combine(HouseholdFormDefinition::MEMBER_FIELDS, HouseholdFormDefinition::MEMBER_FIELDS);
        $applicantFields = $fields;

        foreach (HouseholdFormDefinition::ADDRESS_FIELDS as $field) {
            $applicantFields["mailing_$field"] = $field;
        }

        foreach ($this->members as $slot => $member) {
            $applicant = $slot === 'applicant';
            $values = $applicant ? $this->values : $member['values'];
            $sources = $applicant ? $this->sources : $member['sources'];

            foreach ($applicant ? $applicantFields : $fields as $key => $field) {
                $value = $values[$key] ?? null;
                $record = $sources[$key]['record'] ?? null;

                if (blank($value)) {
                    $mailing = $key !== $field;
                    $optional = in_array($field, HouseholdFormDefinition::OPTIONAL_FIELDS, true);

                    if (!$optional && !($mailing && $homeDelivery)) {
                        throw ValidationException::withMessages([
                            "records.$slot.$key" => trans('validation.required', ['attribute' => $key]),
                        ]);
                    }

                    $address = in_array($field, HouseholdFormDefinition::ADDRESS_FIELDS, true);

                    if (!$address && $field !== 'family_name_prefix') {
                        continue;
                    }

                    if ($address && ($mailing || !$applicant)) {
                        $control = $mailing
                            ? HouseholdFormDefinition::HAS_DIFFERENT_MAILING_ADDRESS
                            : "household_{$slot}_" . HouseholdFormDefinition::HAS_DIFFERENT_ADDRESS;

                        $record ??= $this->sources[$control]['record'] ?? null;
                    }

                    $value = '';
                }

                $answers[$slot][] = ['key' => $key, 'value' => $value, 'record' => $record ?? $request];
            }
        }

        return $answers;
    }

    /**
     * Use the same answers for preview and approval. Only the applicant gets the additional records.
     *
     * @param array $profileFields
     * @return array<string, array<string, FundRequestRecord>>
     */
    public function answersForTrustedRecords(array $profileFields): array
    {
        $records = [];

        foreach ($profileFields as $slot => $fields) {
            foreach (HouseholdFormDefinition::MEMBER_FIELDS as $key) {
                if (($fields[$key]['value'] ?? '') !== '') {
                    $records[$slot][$key] = $fields[$key]['record'];
                }
            }
        }

        foreach ($this->definition->additionalQuestionKeys as $key) {
            $answer = $this->sources[$key]['record'] ?? null;

            if (filled($answer?->value)) {
                $records['applicant'][$key] = $answer;
            }
        }

        return $records;
    }

    /**
     * Validators can edit existing answers but cannot supply missing answers or attachments.
     *
     * @param self $current
     * @throws ValidationException
     * @return void
     */
    public function validateCorrection(self $current): void
    {
        if (array_diff($this->missingRecordKeys, $current->missingRecordKeys)) {
            throw ValidationException::withMessages([
                'value' => trans('validation.fund_request.household_missing_answers'),
            ]);
        }

        foreach (array_diff_assoc($this->values, $current->values) as $key => $value) {
            $criterion = $this->definition->criteria->get($key);

            if (
                FundRequestRecordFilesRule::requiresAttachment($criterion, $value, household: true) &&
                $this->sources[$key]['record']->files()->doesntExist()
            ) {
                throw ValidationException::withMessages([
                    'value' => trans('validation.required', ['attribute' => trans('validation.attributes.file')]),
                ]);
            }
        }

        $this->validateMembersAndDelivery();
    }

    /**
     * Check for missing or duplicate BSNs and validate field lengths for pass printing and delivery.
     *
     * @throws ValidationException
     * @return DCPDeliveryAddress
     */
    public function validateMembersAndDelivery(): DCPDeliveryAddress
    {
        $seen = [];

        foreach ($this->members as $member) {
            $bsn = $member['bsn'];

            if (blank($bsn)) {
                throw ValidationException::withMessages([
                    'records' => trans('validation.fund_request.household_bsn_required'),
                ]);
            }

            if (isset($seen[$bsn])) {
                $index = $member['bsn_source']['index'];

                throw ValidationException::withMessages([
                    "records.$index.value" => trans('validation.fund_request.household_duplicate_bsn'),
                ]);
            }

            $seen[$bsn] = true;

            try {
                VoucherPassDCPService::holderFields($member['values']);
            } catch (ValidationException $exception) {
                $this->throwPrintValidationError($exception, $member['sources']);
            }
        }

        $prefix = $this->isChecked(HouseholdFormDefinition::HAS_DIFFERENT_MAILING_ADDRESS) ? 'mailing_' : '';

        try {
            return VoucherPassDCPService::deliveryAddress($this->values, $prefix);
        } catch (ValidationException $exception) {
            $this->throwPrintValidationError($exception, $this->sources);
        }
    }

    /**
     * Recheck the applicable answers and attachments before approval.
     *
     * @param FundRequest $request
     * @param bool $lock
     * @throws ValidationException
     * @return array{records: array<int, array>, delivery: array<string, string>}
     */
    public function validateForApproval(FundRequest $request, bool $lock): array
    {
        $fund = $request->fund;
        $active = new Collection(array_column($this->sources, 'record'));

        $active->load(['files' => static function (MorphMany $files) use ($lock) {
            $files->reorder('id');

            if ($lock) {
                $files->lockForUpdate();
            }
        }]);

        $records = [];
        $reviewed = [];

        foreach ($active as $record) {
            $record->setRelation('fund_request', $request);

            if ($record->source === FundRequestRecord::SOURCE_SPONSOR) {
                continue;
            }

            $criterion = $this->definition->criteria->get($record->record_type_key);
            $value = blank($record->value) ? null : $record->value;
            $requiresAttachment = FundRequestRecordFilesRule::requiresAttachment($criterion, $value, household: true);

            if (
                ($requiresAttachment && $record->files->isEmpty()) ||
                $record->files->contains('identity_address', '!=', $request->identity->address) ||
                $record->files->contains('type', '!=', 'fund_request_record_proof')
            ) {
                throw ValidationException::withMessages([
                    "records.$record->id.files" => trans('validation.fund_request.household_changed'),
                ]);
            }

            $records[$record->id] = ['fund_criterion_id' => $criterion->id, 'value' => $value];
            $reviewed[$record->id] = [$criterion->id, $record->value, $record->files->modelKeys()];
        }

        $this->validateCriteria($fund, $records);
        ksort($reviewed);

        return ['records' => $reviewed, 'delivery' => $this->validateMembersAndDelivery()->toArray()];
    }

    /**
     * Validate household answers against the fund criteria and required groups.
     *
     * @param Fund $fund
     * @param array $records
     * @throws ValidationException
     * @return void
     */
    public function validateCriteria(Fund $fund, array $records): void
    {
        $rules = new FundRequestRecordRules($fund, $records, $this->referenceDate);
        $groups = $fund->criteria_groups->where('required', true)->pluck('id', 'id')->all();

        Validator::make([
            'records' => $records,
            'criteria_groups' => $groups,
        ], $rules->forHouseholdReview())->validate();
    }

    /**
     * Collect each member's personal details and use the applicant's address unless specified otherwise.
     *
     * @param string $applicantBsn
     * @return array<string, array{bsn: string|null, values: array, sources: array, bsn_source: array|null}>
     */
    private function prepareMembers(string $applicantBsn): array
    {
        $members = [];
        $applicantBsn = resolve(IdentityBsnService::class)->normalizeBsn($applicantBsn);
        $children = (int) ($this->values[HouseholdFormDefinition::CHILDREN_COUNT] ?? 0);

        foreach ($this->definition->memberSlots as $slot) {
            if ($slot === 'partner' && !$this->isChecked(HouseholdFormDefinition::HAS_PARTNER)) {
                continue;
            }

            if (str_starts_with($slot, 'child_') && (int) substr($slot, 6) > $children) {
                continue;
            }

            $prefix = $slot === 'applicant' ? '' : "household_{$slot}_";
            $residence = $this->isChecked($prefix . HouseholdFormDefinition::HAS_DIFFERENT_ADDRESS) ? $prefix : '';
            $values = [];
            $sources = [];

            foreach (HouseholdFormDefinition::MEMBER_FIELDS as $field) {
                $personal = in_array($field, HouseholdFormDefinition::PERSONAL_FIELDS, true);
                $shared = $field === 'municipality_code' && $this->definition->municipalityCode !== null;
                $key = $shared ? $field : ($personal ? $prefix : $residence) . $field;
                $values[$field] = $this->values[$key] ?? null;
                $sources[$field] = $this->sources[$key] ?? null;
            }

            $members[$slot] = [
                'bsn' => $prefix === '' ? $applicantBsn : ($this->values[$prefix . 'bsn'] ?? null),
                'values' => $values,
                'sources' => $sources,
                'bsn_source' => $this->sources[$prefix . 'bsn'] ?? null,
            ];
        }

        return $members;
    }

    /**
     * Check whether the answer to a checkbox question is affirmative.
     *
     * @param string $key
     * @return bool
     */
    private function isChecked(string $key): bool
    {
        return ($this->values[$key] ?? null) === RecordType::TYPE_BOOL_OPTION_YES;
    }

    /**
     * Report the printing error against the original application field.
     *
     * @param ValidationException $exception
     * @param array $sources
     * @throws ValidationException
     * @return never
     */
    private function throwPrintValidationError(ValidationException $exception, array $sources): never
    {
        $errors = $exception->errors();
        $key = array_key_first($errors);
        $index = $sources[$key]['index'];

        throw ValidationException::withMessages(["records.$index.value" => $errors[$key]]);
    }
}
